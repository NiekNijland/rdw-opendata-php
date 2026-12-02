<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Http;

interface ClockInterface
{
    public function sleepMilliseconds(int $milliseconds): void;

    /**
     * Current unix time in seconds, with fractions.
     */
    public function now(): float;
}
