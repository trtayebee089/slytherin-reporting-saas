<?php

namespace App\Support\Reporting;

final class DateRange
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
    ) {}

    /** @return array{from: string, to: string} */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}
