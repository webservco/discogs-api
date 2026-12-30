<?php

declare(strict_types=1);

namespace Tests\Unit\WebServCo\DiscogsApi;

use PHPUnit\Framework\TestCase;
use WebServCo\DiscogsApi\Client;
use WebServCo\DiscogsApi\Exceptions\ApiResponseException;
use WebServCo\DiscogsApi\Interfaces\ThrottleInterface;
use WebServCo\DiscogsApi\Settings;
use WebServCo\DiscogsAuth\Interfaces\AuthInterface;
use WebServCo\Framework\Http\Response;
use WebServCo\Framework\Interfaces\HttpClientInterface;
use WebServCo\Framework\Interfaces\LoggerInterface;

use function count;

/** Hand-written HTTP responses and waits. */
final class ClientTest extends TestCase
{
    /**
     * @var list<int>
     */
    private array $waits = [];

    public function testRetryWaitsAndSignsEachAttempt(): void
    {
        $client = $this->client([$this->limited(), $this->limited(80), new Response('', 204)]);
        $client->enableGetRetries($this->wait(...));

        self::assertSame(204, $client->get('example')->getStatus());
        self::assertSame([60, 80], $this->waits);
    }

    public function testExhaustedRetriesKeepTheNormalError(): void
    {
        $client = $this->client([$this->limited(), $this->limited(), $this->limited()]);
        $client->enableGetRetries($this->wait(...));
        $this->expectException(ApiResponseException::class);
        $client->get('example');
    }

    public function testDefaultGetDoesNotRetry(): void
    {
        $client = $this->client([$this->limited()]);
        $this->expectException(ApiResponseException::class);
        $client->get('example');
    }

    public function testPostNeverRetries(): void
    {
        $client = $this->client([$this->limited()]);
        $client->enableGetRetries($this->wait(...));
        $this->expectException(ApiResponseException::class);
        $client->post('example');
    }

    public function testInterruptedWaitStopsRetries(): void
    {
        $client = $this->client([$this->limited()]);
        $client->enableGetRetries(static function (int $seconds): int {
            return $seconds - 1;
        });
        $this->expectException(ApiResponseException::class);
        $client->get('example');
    }

    public function testDoesNotRetryEarlierThanALongDelay(): void
    {
        $client = $this->client([$this->limited(180)]);
        $client->enableGetRetries($this->wait(...));
        $this->expectException(ApiResponseException::class);
        $client->get('example');
    }

    /** @param non-empty-list<\WebServCo\Framework\Http\Response> $responses */
    private function client(array $responses): Client
    {
        $auth = self::createMock(AuthInterface::class);
        $auth->expects(self::exactly(count($responses)))->method('getAuthHeader')->willReturn('example');
        $http = self::createMock(HttpClientInterface::class);
        $http->expects(self::exactly(count($responses)))->method('retrieve')->willReturn(...$responses);

        return new Client(
            $auth,
            $http,
            self::createStub(LoggerInterface::class),
            self::createStub(ThrottleInterface::class),
            new Settings(false, true, 'example'),
        );
    }

    private function limited(int $delay = 0): Response
    {
        $headers = ['Content-Type' => ['application/json']];
        if ($delay > 0) {
            $headers['Retry-After'] = [(string) $delay];
        }

        return new Response('', 429, $headers);
    }

    private function wait(int $seconds): int
    {
        $this->waits[] = $seconds;

        return 0;
    }
}
