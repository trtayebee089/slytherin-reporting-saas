<?php

namespace App\Support\Reporting;

use App\Enums\Marketplace;
use App\Models\Client;

/**
 * The resolved filters of an analytics request (the PHP twin of the mock's ParsedQuery):
 * client, marketplace scope, current / comparison / last-year ranges, ASIN filter, paging, sort.
 */
final class ReportQuery
{
    public readonly Catalog $catalog;

    public readonly string $marketplace;

    /** @var list<string> */
    public readonly array $mps;

    public readonly string $currency;

    public DateRange $current;

    public ?DateRange $comparison;

    public DateRange $lastYear;

    public string $preset;

    public readonly string $compare;

    /** @var list<int>|null */
    public readonly ?array $productIds;

    public readonly Scope $scope;

    /** True when a comparison was asked for but its window starts before the first loaded data day */
    public bool $comparisonUnavailable = false;

    /** @var array{key: string, dir: 'asc'|'desc'}|null */
    public readonly ?array $sort;

    /**
     * @param  array<string, mixed>  $raw  validated request parameters
     */
    public function __construct(
        public readonly Client $client,
        public readonly array $raw,
        public readonly string $anchor,
        public readonly int $page = 1,
        public readonly int $pageSize = 25,
        public readonly ?string $dataStart = null,
    ) {
        $this->catalog = new Catalog($client);
        $clientMps = $client->marketplaceCodes();
        $mp = strtoupper((string) ($raw['marketplace'] ?? 'ALL'));
        // Like the mock: a marketplace the client does not sell in falls back to ALL
        $this->marketplace = in_array($mp, $clientMps, true) ? $mp : 'ALL';
        $this->mps = $this->marketplace === 'ALL' ? $clientMps : [$this->marketplace];
        $this->currency = $this->marketplace === 'ALL' ? 'USD' : Marketplace::from($this->marketplace)->currency();

        $this->current = isset($raw['from'], $raw['to'])
            ? new DateRange($raw['from'], $raw['to'])
            : Period::resolve('biweek', $anchor);
        $this->preset = Period::inferPreset($this->current);
        $this->compare = $raw['compare'] ?? 'previous';
        $this->comparison = $this->completeComparison(Period::comparison($this->current, $this->compare, $this->preset));
        $this->lastYear = Period::lastYear($this->current, $this->preset);

        $this->productIds = $this->catalog->resolveAsins($raw['asin'] ?? null);
        $this->scope = new Scope($client->id, $this->mps, $this->productIds, count($this->mps) > 1);

        $sort = (string) ($raw['sort'] ?? '');
        if ($sort !== '') {
            [$key, $dir] = array_pad(explode(':', $sort, 2), 2, 'desc');
            $this->sort = ['key' => $key, 'dir' => $dir === 'asc' ? 'asc' : 'desc'];
        } else {
            $this->sort = null;
        }
    }

    /** Monthly reviews always cover a whole calendar month, whatever period the filter shows. */
    public function forceWholeMonth(): void
    {
        if ($this->preset !== 'month') {
            $this->current = Period::resolve('month', $this->anchor);
            $this->preset = 'month';
            $this->comparison = $this->completeComparison(Period::comparison($this->current, $this->compare, 'month'));
            $this->lastYear = Period::lastYear($this->current, 'month');
        }
    }

    /**
     * A comparison window that starts before the client's first loaded day would compare against
     * a partial baseline, so it is treated as unavailable (previous/change come back null).
     */
    private function completeComparison(?DateRange $range): ?DateRange
    {
        $this->comparisonUnavailable = false;
        if ($range && $this->dataStart !== null && $range->from < $this->dataStart) {
            $this->comparisonUnavailable = true;

            return null;
        }

        return $range;
    }

    /** Previous period of the same length; used when compare=none still needs a baseline. */
    public function previousOrDefault(): DateRange
    {
        if ($this->comparison) {
            return $this->comparison;
        }
        $len = Period::length($this->current);

        return new DateRange(Period::addDays($this->current->from, -$len), Period::addDays($this->current->from, -1));
    }

    /** @return array<string, mixed> PeriodContext */
    public function periodContext(): array
    {
        return [
            'current' => $this->current->toArray(),
            'comparison' => $this->comparison?->toArray(),
            'compare' => $this->compare,
            'currency' => $this->currency,
            'marketplace' => $this->marketplace,
        ];
    }

    public function param(string $key): ?string
    {
        $v = $this->raw[$key] ?? null;

        return $v === null || $v === '' ? null : (string) $v;
    }

    /** @return list<string>|null comma list parameter; null when absent or "all" */
    public function csv(string $key): ?array
    {
        $v = $this->param($key);
        if ($v === null || $v === 'all') {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode(',', $v)), fn ($s) => $s !== ''));
    }

    public function usdRate(string $mp): float
    {
        return Rates::usd($mp);
    }
}
