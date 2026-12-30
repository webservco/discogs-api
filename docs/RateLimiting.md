# Rate Limiting

https://www.discogs.com/developers/#page:home,header:home-rate-limiting

## Implementation
`WebServCo\DiscogsApi\RateLimiter`

## How it works.

After a request is completed, the number of remaining requests (`X-Discogs-Ratelimit-Remaining`) is set globally.
```php
$this->throttleInterface->set($rateLimitRemaining);
```

Before executing new requests, the rate limiter checks the number of remaining requests.
If the number is `1`, execution is delayed for 60 seconds.

```php
$this->throttleInterface->throttle();
```

## Background downloads

Call `$client->enableGetRetries()` on a client dedicated to background downloads. A GET that receives HTTP 429 can make two more attempts, each with a fresh authorization header. The client waits 60 seconds or the numeric `Retry-After` delay in seconds, whichever is longer. If the delay exceeds 120 seconds or sleep is interrupted, the client stops retrying. Only the final response goes through normal response handling.

This option is independent of the file-based rate limiter. By default the client makes one attempt. POST requests always make one attempt.

## Notes

> The value `1` is used because `0` can also signify that no value has been set yet.

> This functionality can be turned off in the settings, since it may provide an unnecessary overhead for small applications (a file is being read / written on each request).
