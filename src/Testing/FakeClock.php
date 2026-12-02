<?php

declare(strict_types=1);

namespace NiekNijland\RDW\Testing;

use NiekNijland\RDW\Http\ClockInterface;

/**
 * Clock for tests: records sleeps instead of performing them and advances its
 * own notion of time by the slept amount.
 */
final class FakeClock implements ClockInterface
{
    /** @var list<int> */
    private array $sleepCalls = [];

    public function __construct(private float $now = 1_700_000_000.0)
    {
    }

    public function sleepMilliseconds(int $milliseconds): void
    {
        $this->sleepCalls[] = $milliseconds;
        $this->now += $milliseconds / 1000;
    }

    public function now(): float
    {
        return $this->now;
    }

    public function setNow(float $now): void
    {
        $this->now = $now;
    }

    /**
     * @return list<int>
     */
    public function getSleepCalls(): array
    {
        return $this->sleepCalls;
    }
}
