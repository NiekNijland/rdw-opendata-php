<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Exceptions;

use Throwable;

class ClientException extends HttpException
{
    public function __construct(
        string $message,
        int $statusCode = 0,
        ?string $responseBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $responseBody, $previous);
    }
}
