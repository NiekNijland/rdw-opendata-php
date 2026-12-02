<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Http;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use NiekNijland\RDW\Exceptions\ClientException;
use NiekNijland\RDW\Exceptions\GoneException;
use NiekNijland\RDW\Exceptions\NotFoundException;
use NiekNijland\RDW\Exceptions\RateLimitException;
use Psr\Http\Message\ResponseInterface;

/**
 * Shared transport: inter-operation delay, retry with exponential backoff,
 * Retry-After handling, redirects, session cookies, request window and stats.
 */
class HttpTransport
{
    private const int MAX_REDIRECTS = 5;

    private const int MAX_RETRY_AFTER_SECONDS = 60;

    /** @var array<string, string> */
    private array $sessionCookies = [];

    private int $operationCount = 0;

    private int $requestCount = 0;

    private int $successCount = 0;

    private int $failureCount = 0;

    private int $contentFailureCount = 0;

    private int $retryCount = 0;

    private int $sessionResetCount = 0;

    private ?float $lastRequestAt = null;

    private float $totalSleepMs = 0.0;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly Configuration $configuration,
    ) {
        $this->clock = $configuration->clock ?? new SystemClock();
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, string> $headers
     */
    public function get(string $path, array $query = [], array $headers = []): string
    {
        $this->applyRequestDelay();
        $this->operationCount++;

        $attempt = 0;
        $redirectCount = 0;
        $currentUrl = $path;
        $currentQuery = $query;

        while (true) {
            $attempt++;

            try {
                $this->trackRequestAttempt();
                $response = $this->httpClient->request('GET', $currentUrl, $this->requestOptions($currentQuery, $headers));
            } catch (GuzzleException $exception) {
                if ($this->shouldRetryAttempt($attempt)) {
                    $this->retryCount++;
                    $this->applyRetryDelay($attempt);

                    continue;
                }

                $this->failureCount++;

                throw new ClientException(
                    sprintf('RDW request failed: %s', $exception->getMessage()),
                    0,
                    null,
                    $exception,
                );
            }

            $this->captureSessionCookies($response->getHeader('Set-Cookie'));

            $statusCode = $response->getStatusCode();

            if (in_array($statusCode, [301, 302, 303, 307, 308], true)) {
                $redirectUrl = $this->resolveRedirectUrl($currentUrl, $response);

                if ($redirectUrl === null) {
                    $this->failureCount++;

                    throw new ClientException('RDW redirect response missing Location header', $statusCode);
                }

                if ($redirectCount >= self::MAX_REDIRECTS) {
                    $this->failureCount++;

                    throw new ClientException('RDW redirect limit exceeded', $statusCode);
                }

                $currentUrl = $redirectUrl;
                $currentQuery = [];
                $redirectCount++;
                $attempt = 0;

                continue;
            }

            if ($this->shouldRetryStatusCode($statusCode) && $this->shouldRetryAttempt($attempt)) {
                if ($statusCode === 403) {
                    $this->resetSession();
                }

                $this->retryCount++;
                $this->applyRetryDelay($attempt, $this->retryAfterMilliseconds($statusCode, $response));

                continue;
            }

            if ($statusCode === 204) {
                $this->successCount++;

                return '{}';
            }

            if ($statusCode === 200) {
                $this->successCount++;

                return (string) $response->getBody();
            }

            if ($statusCode >= 500) {
                $this->failureCount++;
            } else {
                $this->contentFailureCount++;
            }

            $body = (string) $response->getBody();

            if ($statusCode === 429) {
                throw new RateLimitException(responseBody: $body, retryAfterSeconds: $this->readRetryAfterSeconds($response));
            }

            if ($statusCode === 410) {
                throw new GoneException($this->statusMessage($statusCode), $statusCode, $body);
            }

            if ($statusCode === 404) {
                throw new NotFoundException($this->statusMessage($statusCode), $statusCode, $body);
            }

            throw new ClientException($this->statusMessage($statusCode), $statusCode, $body);
        }
    }

    /**
     * @return array{
     *     requests: int,
     *     successes: int,
     *     failures: int,
     *     content_failures: int,
     *     retries: int,
     *     session_resets: int,
     *     last_request_at: ?float,
     *     total_sleep_ms: float,
     * }
     */
    public function getStats(): array
    {
        return [
            'requests' => $this->requestCount,
            'successes' => $this->successCount,
            'failures' => $this->failureCount,
            'content_failures' => $this->contentFailureCount,
            'retries' => $this->retryCount,
            'session_resets' => $this->sessionResetCount,
            'last_request_at' => $this->lastRequestAt,
            'total_sleep_ms' => $this->totalSleepMs,
        ];
    }

    public function resetStats(): void
    {
        $this->operationCount = 0;
        $this->requestCount = 0;
        $this->successCount = 0;
        $this->failureCount = 0;
        $this->contentFailureCount = 0;
        $this->retryCount = 0;
        $this->sessionResetCount = 0;
        $this->lastRequestAt = null;
        $this->totalSleepMs = 0.0;
    }

    public function resetSession(): void
    {
        $this->sessionCookies = [];
        $this->sessionResetCount++;
    }

    private function statusMessage(int $statusCode): string
    {
        return sprintf('RDW returned HTTP %d.', $statusCode);
    }

    private function shouldRetryStatusCode(int $statusCode): bool
    {
        return $statusCode === 403 || $statusCode === 429 || $statusCode >= 500;
    }

    private function shouldRetryAttempt(int $attempt): bool
    {
        return $attempt <= $this->configuration->maxRetries;
    }

    private function applyRetryDelay(int $attempt, int $retryAfterMilliseconds = 0): void
    {
        $retryDelay = $this->configuration->retryDelayMilliseconds;
        $delayMilliseconds = 0;

        if ($retryDelay > 0) {
            $baseDelay = (int) ($retryDelay * (2 ** ($attempt - 1)));
            $jitter = (int) ($baseDelay * 0.25);
            $delayMilliseconds = max(0, $baseDelay + random_int(-$jitter, $jitter));
        }

        $delayMilliseconds = max($delayMilliseconds, $retryAfterMilliseconds);

        if ($delayMilliseconds > 0) {
            $this->sleepMilliseconds($delayMilliseconds);
        }
    }

    private function retryAfterMilliseconds(int $statusCode, ResponseInterface $response): int
    {
        if ($statusCode !== 429 && $statusCode !== 503) {
            return 0;
        }

        $seconds = $this->readRetryAfterSeconds($response);

        if ($seconds === null) {
            return 0;
        }

        return min($seconds, self::MAX_RETRY_AFTER_SECONDS) * 1000;
    }

    private function readRetryAfterSeconds(ResponseInterface $response): ?int
    {
        $header = trim($response->getHeaderLine('Retry-After'));

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $timestamp = strtotime($header);

        if ($timestamp === false) {
            return null;
        }

        return max(0, (int) ceil($timestamp - $this->clock->now()));
    }

    private function applyRequestDelay(): void
    {
        if ($this->operationCount === 0 || $this->configuration->requestDelayMilliseconds === 0) {
            return;
        }

        $this->sleepMilliseconds(
            $this->configuration->requestDelayMilliseconds
            + random_int(0, $this->configuration->requestDelayJitterMilliseconds),
        );
    }

    private function trackRequestAttempt(): void
    {
        $this->requestCount++;
        $this->lastRequestAt = $this->clock->now();

        $window = $this->configuration->maxRequestsPerWindow;

        if ($window > 0 && $this->requestCount > $window) {
            $this->failureCount++;

            throw new ClientException(
                'RDW request window limit exceeded; call resetStats() before sending more requests.',
            );
        }
    }

    private function sleepMilliseconds(int $milliseconds): void
    {
        $this->clock->sleepMilliseconds($milliseconds);
        $this->totalSleepMs += $milliseconds;
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function requestOptions(array $query, array $headers): array
    {
        $headers = [...$headers, ...$this->configuration->defaultHeaders];

        if ($this->sessionCookies !== []) {
            $pairs = [];

            foreach ($this->sessionCookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }

            $headers['Cookie'] = implode('; ', $pairs);
        }

        $options = [
            'headers' => $headers,
            'http_errors' => false,
            'allow_redirects' => false,
        ];

        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($this->configuration->proxyUrl !== null) {
            $options['proxy'] = $this->configuration->proxyUrl;
        }

        return $options;
    }

    private function resolveRedirectUrl(string $url, ResponseInterface $response): ?string
    {
        $location = trim($response->getHeaderLine('Location'));

        if ($location === '') {
            return null;
        }

        $absolute = preg_match('#^https?://#i', $url) === 1
            ? $url
            : rtrim($this->configuration->baseUrl, '/') . '/' . ltrim($url, '/');

        return (string) UriResolver::resolve(new Uri($absolute), new Uri($location));
    }

    /**
     * @param array<string> $setCookieHeaders
     */
    private function captureSessionCookies(array $setCookieHeaders): void
    {
        foreach ($setCookieHeaders as $header) {
            $cookiePair = explode(';', $header, 2)[0];
            $nameValue = explode('=', $cookiePair, 2);

            $name = trim($nameValue[0]);
            $value = trim($nameValue[1] ?? '');

            if ($name === '') {
                continue;
            }

            if ($value === '') {
                unset($this->sessionCookies[$name]);

                continue;
            }

            $this->sessionCookies[$name] = $value;
        }
    }
}
