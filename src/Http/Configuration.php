<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Http;

use NiekNijland\RDW\Exceptions\ClientException;

final readonly class Configuration
{
    public const string DEFAULT_BASE_URL = 'https://opendata.rdw.nl';

    public const string DEFAULT_USER_AGENT = 'nieknijland/rdw-opendata-php';

    public const float DEFAULT_TIMEOUT_SECONDS = 10.0;

    /**
     * @param float $timeoutSeconds Request timeout in seconds (the shared requestTimeoutSeconds option).
     * @param array<string, string> $defaultHeaders Extra headers, merged over Accept, User-Agent and X-App-Token.
     */
    public function __construct(
        public ?string $appToken = null,
        public string $baseUrl = self::DEFAULT_BASE_URL,
        public string $userAgent = self::DEFAULT_USER_AGENT,
        public float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        public int $maxRetries = 0,
        public int $retryDelayMilliseconds = 200,
        public array $defaultHeaders = [],
        public ?ClockInterface $clock = null,
        public int $requestDelayMilliseconds = 0,
        public int $requestDelayJitterMilliseconds = 0,
        public int $maxRequestsPerWindow = 0,
        public ?string $proxyUrl = null,
    ) {
        if ($this->timeoutSeconds <= 0) {
            throw new ClientException('timeoutSeconds must be greater than 0');
        }

        if ($this->maxRetries < 0) {
            throw new ClientException('maxRetries must be 0 or greater');
        }

        if ($this->retryDelayMilliseconds < 0) {
            throw new ClientException('retryDelayMilliseconds must be 0 or greater');
        }

        if ($this->requestDelayMilliseconds < 0) {
            throw new ClientException('requestDelayMilliseconds must be 0 or greater');
        }

        if ($this->requestDelayJitterMilliseconds < 0) {
            throw new ClientException('requestDelayJitterMilliseconds must be 0 or greater');
        }

        if ($this->maxRequestsPerWindow < 0) {
            throw new ClientException('maxRequestsPerWindow must be 0 or greater');
        }

        if ($this->proxyUrl !== null) {
            $parts = parse_url($this->proxyUrl);

            if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
                throw new ClientException('proxyUrl must be a valid URL with a scheme and host');
            }
        }
    }
}
