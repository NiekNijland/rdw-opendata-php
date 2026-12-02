<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Http;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use JsonException;
use NiekNijland\RDW\Exceptions\RdwException;

class SocrataClient
{
    private readonly HttpTransport $transport;

    public function __construct(
        private readonly Configuration $configuration = new Configuration(),
        ?ClientInterface $httpClient = null,
    ) {
        $this->transport = new HttpTransport($httpClient ?? new Client([
            'base_uri' => rtrim($this->configuration->baseUrl, '/') . '/',
            'timeout' => $this->configuration->timeoutSeconds,
        ]), $this->configuration);
    }

    /**
     * @return array{requests: int, successes: int, failures: int, content_failures: int, retries: int, session_resets: int, last_request_at: ?float, total_sleep_ms: float}
     */
    public function getStats(): array
    {
        return $this->transport->getStats();
    }

    public function resetStats(): void
    {
        $this->transport->resetStats();
    }

    public function resetSession(): void
    {
        $this->transport->resetSession();
    }

    public function configuration(): Configuration
    {
        return $this->configuration;
    }

    /**
     * Fetch rows from a Socrata dataset.
     *
     * @param array<string, scalar|null> $query
     * @return list<array<string, mixed>>
     */
    public function getRows(string $datasetId, array $query = []): array
    {
        $payload = $this->request('GET', "resource/{$datasetId}.json", $query);

        if (! array_is_list($payload)) {
            throw new RdwException('Expected a list of rows from Socrata, got an object.');
        }

        /** @var list<array<string, mixed>> $payload */
        return $payload;
    }

    /**
     * Fetch a dataset's metadata document.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(string $datasetId): array
    {
        $payload = $this->request('GET', "api/views/{$datasetId}.json");

        if (array_is_list($payload)) {
            throw new RdwException('Expected a metadata object from Socrata, got a list.');
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<int|string, mixed>
     */
    private function request(string $method, string $path, array $query = []): array
    {
        $body = $this->transport->get($path, $query, $this->headers());

        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RdwException('Failed to decode RDW JSON response.', previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new RdwException('Expected a JSON object or list from RDW, got a scalar.');
        }

        /** @var array<int|string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->configuration->userAgent,
        ];

        if ($this->configuration->appToken !== null) {
            $headers['X-App-Token'] = $this->configuration->appToken;
        }

        return $headers;
    }
}
