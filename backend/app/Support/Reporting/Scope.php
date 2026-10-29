<?php

namespace App\Support\Reporting;

/**
 * What a metrics query covers: one client (always), some marketplaces, optionally some
 * products, and whether money is rolled up to USD.
 */
final class Scope
{
    /**
     * @param  list<string>  $marketplaces
     * @param  list<int>|null  $productIds  null = every product of the client
     */
    public function __construct(
        public readonly int $clientId,
        public readonly array $marketplaces,
        public readonly ?array $productIds,
        public readonly bool $toUsd,
    ) {}

    /** @param list<string> $marketplaces */
    public function withMarketplaces(array $marketplaces, ?bool $toUsd = null): self
    {
        return new self($this->clientId, $marketplaces, $this->productIds, $toUsd ?? $this->toUsd);
    }

    /** @param list<int>|null $productIds */
    public function withProducts(?array $productIds): self
    {
        return new self($this->clientId, $this->marketplaces, $productIds, $this->toUsd);
    }

    public function local(): self
    {
        return new self($this->clientId, $this->marketplaces, $this->productIds, false);
    }
}
