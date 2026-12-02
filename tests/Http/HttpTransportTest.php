<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Tests\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use NiekNijland\RDW\Exceptions\ClientException;
use NiekNijland\RDW\Exceptions\GoneException;
use NiekNijland\RDW\Exceptions\HttpException;
use NiekNijland\RDW\Exceptions\NotFoundException;
use NiekNijland\RDW\Exceptions\RateLimitException;
use NiekNijland\RDW\Exceptions\RdwException;
use NiekNijland\RDW\Http\Configuration;
use NiekNijland\RDW\Http\HttpTransport;
use NiekNijland\RDW\Http\SocrataClient;
use NiekNijland\RDW\Testing\FakeClock;
use NiekNijland\RDW\Tests\Support\RequestSpy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HttpTransport::class)]
#[CoversClass(Configuration::class)]
#[CoversClass(SocrataClient::class)]
final class HttpTransportTest extends TestCase
{
    private RequestSpy $spy;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->spy = new RequestSpy();
        $this->clock = new FakeClock();
    }

    public function test_defaults_make_a_single_attempt(): void
    {
        $client = $this->makeClient([new Response(500, [], 'boom'), new Response(200, [], '[]')]);

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected ClientException.');
        } catch (ClientException $exception) {
            self::assertSame(500, $exception->statusCode);
            self::assertSame('boom', $exception->responseBody);
        }

        self::assertCount(1, $this->spy);
        self::assertSame([], $this->clock->getSleepCalls());
    }

    public function test_retries_on_5xx_then_succeeds(): void
    {
        $client = $this->makeClient(
            [new Response(503, [], ''), new Response(500, [], ''), new Response(200, [], '[]')],
            ['maxRetries' => 2],
        );

        self::assertSame([], $client->getRows('abcd-1234'));
        self::assertSame(3, $client->getStats()['requests']);
        self::assertSame(2, $client->getStats()['retries']);
        self::assertSame(1, $client->getStats()['successes']);
    }

    public function test_retries_429_first_and_succeeds(): void
    {
        $client = $this->makeClient(
            [new Response(429, [], ''), new Response(200, [], '[]')],
            ['maxRetries' => 1],
        );

        self::assertSame([], $client->getRows('abcd-1234'));
        self::assertSame(1, $client->getStats()['retries']);
    }

    public function test_rate_limit_exception_only_when_retries_exhausted(): void
    {
        $client = $this->makeClient(
            [new Response(429, ['Retry-After' => '5'], 'a'), new Response(429, ['Retry-After' => '9'], 'b')],
            ['maxRetries' => 1],
        );

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected RateLimitException.');
        } catch (RateLimitException $exception) {
            self::assertSame(9, $exception->retryAfterSeconds);
            self::assertSame('b', $exception->responseBody);
        }

        self::assertCount(2, $this->spy);
        self::assertSame(1, $client->getStats()['content_failures']);
    }

    public function test_retries_on_transport_error(): void
    {
        $client = $this->makeClient(
            [new ConnectException('boom', new Request('GET', 'x')), new Response(200, [], '[]')],
            ['maxRetries' => 1],
        );

        self::assertSame([], $client->getRows('abcd-1234'));
        self::assertSame(1, $client->getStats()['retries']);
    }

    public function test_transport_error_after_retries_is_a_client_exception_with_status_zero(): void
    {
        $client = $this->makeClient([new ConnectException('boom', new Request('GET', 'x'))]);

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected ClientException.');
        } catch (HttpException $exception) {
            self::assertInstanceOf(ClientException::class, $exception);
            self::assertSame(0, $exception->statusCode);
            self::assertStringContainsString('boom', $exception->getMessage());
        }

        self::assertSame(1, $client->getStats()['failures']);
    }

    public function test_backoff_doubles_with_jitter_bounds(): void
    {
        $client = $this->makeClient(
            [new Response(500), new Response(500), new Response(500), new Response(200, [], '[]')],
            ['maxRetries' => 3, 'retryDelayMilliseconds' => 1000],
        );

        $client->getRows('abcd-1234');

        $sleeps = $this->clock->getSleepCalls();
        self::assertCount(3, $sleeps);
        foreach ([1000, 2000, 4000] as $index => $base) {
            self::assertGreaterThanOrEqual((int) ($base * 0.75), $sleeps[$index]);
            self::assertLessThanOrEqual((int) ($base * 1.25), $sleeps[$index]);
        }
        self::assertSame((float) array_sum($sleeps), $client->getStats()['total_sleep_ms']);
    }

    public function test_zero_retry_delay_skips_backoff(): void
    {
        $client = $this->makeClient(
            [new Response(500), new Response(200, [], '[]')],
            ['maxRetries' => 1, 'retryDelayMilliseconds' => 0],
        );

        $client->getRows('abcd-1234');

        self::assertSame([], $this->clock->getSleepCalls());
    }

    public function test_retry_after_larger_than_backoff_is_honoured_and_capped(): void
    {
        $client = $this->makeClient(
            [new Response(429, ['Retry-After' => '10']), new Response(503, ['Retry-After' => '600']), new Response(200, [], '[]')],
            ['maxRetries' => 2, 'retryDelayMilliseconds' => 100],
        );

        $client->getRows('abcd-1234');

        self::assertSame([10_000, 60_000], $this->clock->getSleepCalls());
    }

    public function test_retry_after_smaller_than_backoff_is_ignored(): void
    {
        $client = $this->makeClient(
            [new Response(429, ['Retry-After' => '1']), new Response(200, [], '[]')],
            ['maxRetries' => 1, 'retryDelayMilliseconds' => 10_000],
        );

        $client->getRows('abcd-1234');

        self::assertGreaterThanOrEqual(7500, $this->clock->getSleepCalls()[0]);
    }

    public function test_retry_after_http_date_is_honoured(): void
    {
        $date = gmdate('D, d M Y H:i:s', (int) $this->clock->now() + 20) . ' GMT';
        $client = $this->makeClient(
            [new Response(429, ['Retry-After' => $date]), new Response(200, [], '[]')],
            ['maxRetries' => 1, 'retryDelayMilliseconds' => 100],
        );

        $client->getRows('abcd-1234');

        self::assertGreaterThanOrEqual(19_000, $this->clock->getSleepCalls()[0]);
        self::assertLessThanOrEqual(20_000, $this->clock->getSleepCalls()[0]);
    }

    public function test_retry_after_is_ignored_for_500(): void
    {
        $client = $this->makeClient(
            [new Response(500, ['Retry-After' => '30']), new Response(200, [], '[]')],
            ['maxRetries' => 1, 'retryDelayMilliseconds' => 100],
        );

        $client->getRows('abcd-1234');

        self::assertLessThan(1000, $this->clock->getSleepCalls()[0]);
    }

    public function test_request_delay_and_jitter_skip_the_first_operation(): void
    {
        $client = $this->makeClient(
            [new Response(200, [], '[]'), new Response(200, [], '[]'), new Response(200, [], '[]')],
            ['requestDelayMilliseconds' => 500, 'requestDelayJitterMilliseconds' => 100],
        );

        $client->getRows('abcd-1234');
        self::assertSame(0, $client->getStats()['retries'] + count($this->clock->getSleepCalls()));

        $client->getRows('abcd-1234');
        $client->getRows('abcd-1234');

        $sleeps = $this->clock->getSleepCalls();
        self::assertCount(2, $sleeps);
        foreach ($sleeps as $sleep) {
            self::assertGreaterThanOrEqual(500, $sleep);
            self::assertLessThanOrEqual(600, $sleep);
        }
    }

    public function test_window_limit_throws_until_stats_are_reset(): void
    {
        $client = $this->makeClient(
            [new Response(200, [], '[]'), new Response(200, [], '[]'), new Response(200, [], '[]')],
            ['maxRequestsPerWindow' => 2],
        );

        $client->getRows('abcd-1234');
        $client->getRows('abcd-1234');

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected ClientException.');
        } catch (ClientException $exception) {
            self::assertStringContainsString('resetStats()', $exception->getMessage());
        }

        self::assertCount(2, $this->spy);

        $client->resetStats();
        self::assertSame([], $client->getRows('abcd-1234'));
    }

    public function test_follows_redirects_resetting_attempts(): void
    {
        $client = $this->makeClient(
            [
                new Response(500),
                new Response(302, ['Location' => '/moved/one.json']),
                new Response(500),
                new Response(200, [], '[{"a":1}]'),
            ],
            ['maxRetries' => 1],
        );

        self::assertSame([['a' => 1]], $client->getRows('abcd-1234'));
        self::assertSame('https://opendata.rdw.nl/moved/one.json', (string) $this->spy->last()->getUri());
    }

    public function test_redirect_without_location_fails(): void
    {
        $client = $this->makeClient([new Response(302)]);

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected ClientException.');
        } catch (ClientException $exception) {
            self::assertStringContainsString('Location', $exception->getMessage());
            self::assertSame(302, $exception->statusCode);
        }
    }

    public function test_redirect_limit_is_enforced(): void
    {
        $responses = [];
        for ($i = 0; $i < 7; $i++) {
            $responses[] = new Response(301, ['Location' => '/next' . $i]);
        }
        $client = $this->makeClient($responses);

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected ClientException.');
        } catch (ClientException $exception) {
            self::assertStringContainsString('redirect limit', $exception->getMessage());
        }

        self::assertCount(6, $this->spy);
    }

    public function test_cookies_are_captured_replayed_deleted_and_reset_on_403(): void
    {
        $client = $this->makeClient(
            [
                new Response(200, ['Set-Cookie' => ['a=1; Path=/', 'b=2']], '[]'),
                new Response(200, ['Set-Cookie' => ['b=']], '[]'),
                new Response(403),
                new Response(200, [], '[]'),
            ],
            ['maxRetries' => 1],
        );

        $client->getRows('abcd-1234');
        self::assertSame('', $this->spy->at(0)->getHeaderLine('Cookie'));

        $client->getRows('abcd-1234');
        self::assertSame('a=1; b=2', $this->spy->at(1)->getHeaderLine('Cookie'));

        $client->getRows('abcd-1234');
        self::assertSame('a=1', $this->spy->at(2)->getHeaderLine('Cookie'));
        self::assertSame('', $this->spy->at(3)->getHeaderLine('Cookie'));
        self::assertSame(1, $client->getStats()['session_resets']);
    }

    public function test_reset_session_clears_cookies_and_counts(): void
    {
        $client = $this->makeClient([new Response(200, ['Set-Cookie' => 'a=1'], '[]'), new Response(200, [], '[]')]);

        $client->getRows('abcd-1234');
        $client->resetSession();
        $client->getRows('abcd-1234');

        self::assertSame('', $this->spy->at(1)->getHeaderLine('Cookie'));
        self::assertSame(1, $client->getStats()['session_resets']);
    }

    public function test_204_maps_to_empty_body(): void
    {
        $client = $this->makeClient([new Response(204)]);

        self::assertSame([], $client->getRows('abcd-1234'));
        self::assertSame(1, $client->getStats()['successes']);
    }

    public function test_410_and_404_map_to_typed_exceptions(): void
    {
        $client = $this->makeClient([new Response(410), new Response(404)]);

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected GoneException.');
        } catch (GoneException $exception) {
            self::assertSame(410, $exception->statusCode);
        }

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected NotFoundException.');
        } catch (NotFoundException $exception) {
            self::assertSame(404, $exception->statusCode);
        }

        self::assertSame(2, $client->getStats()['content_failures']);
        self::assertSame(0, $client->getStats()['failures']);
    }

    public function test_other_4xx_is_a_content_failure_and_5xx_a_failure(): void
    {
        $client = $this->makeClient([new Response(400, [], 'bad'), new Response(502)]);

        foreach ([400, 502] as $status) {
            try {
                $client->getRows('abcd-1234');
                self::fail('Expected ClientException.');
            } catch (ClientException $exception) {
                self::assertSame($status, $exception->statusCode);
            }
        }

        $stats = $client->getStats();
        self::assertSame(1, $stats['content_failures']);
        self::assertSame(1, $stats['failures']);
        self::assertSame(2, $stats['requests']);
        self::assertSame(0, $stats['successes']);
        self::assertNotNull($stats['last_request_at']);
    }

    public function test_json_decoding_errors_stay_typed(): void
    {
        $client = $this->makeClient([new Response(200, [], '{nope')]);

        try {
            $client->getRows('abcd-1234');
            self::fail('Expected RdwException.');
        } catch (RdwException $exception) {
            self::assertNotInstanceOf(HttpException::class, $exception);
            self::assertStringContainsString('decode', $exception->getMessage());
        }
    }

    public function test_reset_stats_zeroes_counters(): void
    {
        $client = $this->makeClient([new Response(200, [], '[]')]);
        $client->getRows('abcd-1234');

        $client->resetStats();

        self::assertSame([
            'requests' => 0,
            'successes' => 0,
            'failures' => 0,
            'content_failures' => 0,
            'retries' => 0,
            'session_resets' => 0,
            'last_request_at' => null,
            'total_sleep_ms' => 0.0,
        ], $client->getStats());
    }

    public function test_default_headers_override_and_app_token_is_kept(): void
    {
        $client = $this->makeClient(
            [new Response(200, [], '[]')],
            ['appToken' => 'tok', 'defaultHeaders' => ['X-Extra' => 'yes', 'Accept' => 'text/json']],
        );

        $client->getRows('abcd-1234');

        $request = $this->spy->last();
        self::assertSame('yes', $request->getHeaderLine('X-Extra'));
        self::assertSame('text/json', $request->getHeaderLine('Accept'));
        self::assertSame('tok', $request->getHeaderLine('X-App-Token'));
    }

    public function test_option_validation(): void
    {
        $invalid = [
            'timeoutSeconds' => static fn (): Configuration => new Configuration(timeoutSeconds: 0.0),
            'maxRetries' => static fn (): Configuration => new Configuration(maxRetries: -1),
            'retryDelayMilliseconds' => static fn (): Configuration => new Configuration(retryDelayMilliseconds: -1),
            'requestDelayMilliseconds' => static fn (): Configuration => new Configuration(requestDelayMilliseconds: -1),
            'requestDelayJitterMilliseconds' => static fn (): Configuration => new Configuration(requestDelayJitterMilliseconds: -1),
            'maxRequestsPerWindow' => static fn (): Configuration => new Configuration(maxRequestsPerWindow: -1),
            'proxyUrl' => static fn (): Configuration => new Configuration(proxyUrl: 'not a url'),
        ];

        foreach ($invalid as $name => $build) {
            try {
                $build();
                self::fail('Expected ClientException for ' . $name);
            } catch (ClientException $exception) {
                self::assertStringContainsString($name, $exception->getMessage());
            }
        }

        self::assertSame('http://proxy.test:8080', (new Configuration(proxyUrl: 'http://proxy.test:8080'))->proxyUrl);
    }

    public function test_backward_compatible_defaults(): void
    {
        $config = new Configuration();

        self::assertSame(0, $config->maxRetries);
        self::assertSame(200, $config->retryDelayMilliseconds);
        self::assertSame([], $config->defaultHeaders);
        self::assertNull($config->clock);
        self::assertSame(0, $config->requestDelayMilliseconds);
        self::assertSame(0, $config->requestDelayJitterMilliseconds);
        self::assertSame(0, $config->maxRequestsPerWindow);
        self::assertNull($config->proxyUrl);
    }

    /**
     * @param list<Response|ConnectException> $responses
     * @param array<string, mixed> $options
     */
    private function makeClient(array $responses, array $options = []): SocrataClient
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $this->spy->attach($handler);

        $guzzle = new Client(['handler' => $handler, 'base_uri' => 'https://opendata.rdw.nl/']);

        return new SocrataClient($this->configuration($options), $guzzle);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function configuration(array $options): Configuration
    {
        $headers = $options['defaultHeaders'] ?? [];
        $token = $options['appToken'] ?? null;

        return new Configuration(
            appToken: is_string($token) ? $token : null,
            maxRetries: is_int($options['maxRetries'] ?? null) ? $options['maxRetries'] : 0,
            retryDelayMilliseconds: is_int($options['retryDelayMilliseconds'] ?? null) ? $options['retryDelayMilliseconds'] : 200,
            defaultHeaders: is_array($headers) ? array_map(strval(...), $headers) : [],
            clock: $this->clock,
            requestDelayMilliseconds: is_int($options['requestDelayMilliseconds'] ?? null) ? $options['requestDelayMilliseconds'] : 0,
            requestDelayJitterMilliseconds: is_int($options['requestDelayJitterMilliseconds'] ?? null) ? $options['requestDelayJitterMilliseconds'] : 0,
            maxRequestsPerWindow: is_int($options['maxRequestsPerWindow'] ?? null) ? $options['maxRequestsPerWindow'] : 0,
        );
    }
}
