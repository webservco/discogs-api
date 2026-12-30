<?php

declare(strict_types=1);

namespace WebServCo\DiscogsApi;

use Closure;
use WebServCo\DiscogsApi\Exceptions\ApiException;
use WebServCo\DiscogsApi\Interfaces\ApiInterface;
use WebServCo\DiscogsApi\Interfaces\ThrottleInterface;
use WebServCo\DiscogsApi\Versioning\V2\Accept;
use WebServCo\DiscogsAuth\Interfaces\AuthInterface;
use WebServCo\Framework\Http\Method;
use WebServCo\Framework\Http\Response;
use WebServCo\Framework\Interfaces\HttpClientInterface;
use WebServCo\Framework\Interfaces\LoggerInterface;

use function is_array;
use function json_encode;
use function max;
use function sleep;
use function sprintf;

final class Client implements ApiInterface
{
    private const int MAX_GET_RETRIES = 2;

    protected AuthInterface $authInterface;

    /**
     * @var (\Closure(int):int)|null
     */
    private ?Closure $waitAfterRateLimit = null;

    public function __construct(
        AuthInterface $authInterface,
        protected HttpClientInterface $httpClientInterface,
        protected LoggerInterface $loggerInterface,
        protected ThrottleInterface $throttleInterface,
        protected Settings $settings,
    ) {


        /* code below requires settings, browser */

        $this->httpClientInterface->setDebug((bool) $this->setting('debug'));
        $this->setUserAgentHeader();
        $this->setAcceptHeader();

        $this->setAuthInterface($authInterface);
    }

    /**
     * Only for background downloads. A new client never waits for a retry by default.
     *
     * @param (\Closure(int):int)|null $wait
     */
    public function enableGetRetries(?Closure $wait = null): void
    {
        $this->waitAfterRateLimit = $wait ?? sleep(...);
    }

    public function get(string $endpoint): ApiResponse
    {
        return $this->call($endpoint, Method::GET);
    }

    public function post(string $endpoint, mixed $data = null): ApiResponse
    {
        return $this->call($endpoint, Method::POST, $data);
    }

    public function setAuthInterface(AuthInterface $authInterface): void
    {
        $this->authInterface = $authInterface;
    }

    public function setting(string $setting): bool|string
    {
        return $this->settings->get($setting);
    }

    protected function call(string $endpoint, string $method, mixed $data = null): ApiResponse
    {
        $url = sprintf('%s%s', Url::API, $endpoint);
        if ($this->setting('rateLimiting')) {
            $this->throttleInterface->throttle();
        }
        switch ($method) {
            case Method::GET:
                break;
            case Method::POST:
                if (!empty($data)) {
                    if (is_array($data)) {
                        $data = json_encode($data);
                    }
                    $this->httpClientInterface->setRequestContentType('application/json');
                    $this->httpClientInterface->setRequestData($data);
                }

                break;
            default:
                throw new ApiException('Method not implemented.');
        }
        $this->httpClientInterface->setMethod($method);
        $response = $this->retrieve($url, $method);

        return $this->processResponse($endpoint, $method, $response);
    }

    protected function processResponse(string $endpoint, string $method, Response $response): ApiResponse
    {
        // \WebServCo\DiscogsApi\ApiResponse
        $apiResponse = new ApiResponse($endpoint, $method, $response);
        if ($this->setting('rateLimiting')) {
            $rateLimitRemaining = $apiResponse->getRateLimitRemaining();
            $this->throttleInterface->set($rateLimitRemaining);
        }

        $apiResponseHandler = new ApiResponseHandler($apiResponse);

        return $apiResponseHandler->handle();
    }

    /*
    * Set Authorization header.
    * Called if the endpoint requires authorization.
    * All Discogs authorization types are supported.
    * Please see webservco/discogs-auth for options.
    * @link https://www.discogs.com/developers/#page:authentication
    * @return void
    */
    protected function setAuthorizationHeader(): void
    {
        $this->httpClientInterface->setRequestHeader('Authorization', $this->authInterface->getAuthHeader());
    }

    /*
    * Set Accept header.
    * @link https://www.discogs.com/developers/#page:home,header:home-versioning-and-media-types
    * @return void
    */
    protected function setAcceptHeader(): void
    {
        $this->httpClientInterface->setRequestHeader('Accept', Accept::DISCOGS);
    }

    /*
    * Set User-Agent header.
    * @link https://www.discogs.com/developers/#page:home,header:home-general-information
    * @return void
    */
    protected function setUserAgentHeader(): void
    {
        $this->httpClientInterface->setRequestHeader('User-Agent', (string) $this->setting('userAgent'));
    }

    private function retrieve(string $url, string $method): Response
    {
        $wait = $this->waitAfterRateLimit;
        $retries = $method === Method::GET
            ? self::MAX_GET_RETRIES
            : 0;
        while (true) {
            $this->setAuthorizationHeader();
            $response = $this->httpClientInterface->retrieve($url);
            if ($response->getStatus() !== 429 || $wait === null || $retries === 0) {
                return $response;
            }

            // Discogs can send an empty body and no Retry-After. Wait a full rate window.
            $seconds = (int) $response->getHeaderLine('Retry-After');
            if ($seconds > 120 || $wait(max(60, $seconds)) !== 0) {
                return $response;
            }
            $retries -= 1;
        }
    }
}
