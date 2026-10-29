<?php

namespace App\Services\Reporting;

use App\Models\Client;
use App\Support\Reporting\Calc;
use App\Support\Reporting\Catalog;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;
use App\Support\Reporting\Scope;
use Illuminate\Support\Facades\DB;

/**
 * Inventory & operations. Stock levels come from the latest inventory snapshot; velocity,
 * days of cover, stockout date, restock suggestion and health are derived here.
 */
class InventoryService
{
    public const HEALTH_ORDER = ['out_of_stock', 'critical', 'low', 'overstock', 'healthy'];

    /** @var array<int, array{asOf: string, rows: list<array<string, mixed>>}> */
    private array $cache = [];

    public function __construct(private readonly MetricsRepository $metrics) {}

    public static function statusFor(int $available, ?float $cover): string
    {
        if ($available <= 0) {
            return 'out_of_stock';
        }
        if ($cover === null) {
            return 'overstock';
        }

        return match (true) {
            $cover < 14 => 'critical',
            $cover < 30 => 'low',
            $cover > 120 => 'overstock',
            default => 'healthy',
        };
    }

    public function asOf(Client $client): ?string
    {
        $d = DB::table('inventory_snapshots')->where('client_id', $client->id)->max('snapshot_date');

        return $d ? substr((string) $d, 0, 10) : null;
    }

    /**
     * Every product × marketplace row of the latest snapshot (InventoryRow).
     *
     * @return array{asOf: string|null, rows: list<array<string, mixed>>}
     */
    public function snapshot(Catalog $catalog): array
    {
        $client = $catalog->client;
        if (isset($this->cache[$client->id])) {
            return $this->cache[$client->id];
        }

        $asOf = $this->asOf($client);
        if (! $asOf) {
            return $this->cache[$client->id] = ['asOf' => null, 'rows' => []];
        }

        $cfg = config('zonalytics.reporting');
        $velocityDays = $cfg['velocity_days'];
        $recent = $this->metrics->byAsinAndMarketplace(
            new Scope($client->id, $client->marketplaceCodes(), null, false),
            new DateRange(Period::addDays($asOf, -($velocityDays - 1)), $asOf),
        );

        $byId = $catalog->products->keyBy('id');
        $rows = [];
        $snapshots = DB::table('inventory_snapshots')
            ->where('client_id', $client->id)
            ->where('snapshot_date', $asOf)
            ->orderBy('product_id')
            ->orderByRaw("FIELD(marketplace, 'US', 'UK', 'CA', 'AU')")
            ->get();

        foreach ($snapshots as $s) {
            $p = $byId[$s->product_id] ?? null;
            if (! $p) {
                continue;
            }
            $velocity = ($recent[$p->asin.'|'.$s->marketplace]['units'] ?? 0) / $velocityDays;
            $available = (int) $s->available;
            $inbound = (int) $s->inbound;
            $cover = $velocity > 0.05 ? round($available / $velocity, 1) : null;
            $suggested = max(0, $velocity * ($cfg['target_cover_days'] + $cfg['lead_time_days']) - $available - $inbound);
            $pack = $cfg['restock_case_pack'];

            $rows[] = [
                'asin' => $p->asin,
                'parentAsin' => $p->parent_asin,
                'title' => $p->title,
                'sku' => $p->sku,
                'marketplace' => $s->marketplace,
                'available' => $available,
                'inbound' => $inbound,
                'reserved' => (int) $s->reserved,
                'velocity' => round($velocity, 1),
                'daysOfCover' => $cover,
                'projectedStockout' => $cover !== null ? Period::addDays($asOf, (int) floor($cover)) : null,
                'suggestedRestock' => (int) (ceil($suggested / $pack) * $pack),
                'status' => self::statusFor($available, $cover),
            ];
        }

        return $this->cache[$client->id] = ['asOf' => $asOf, 'rows' => $rows];
    }

    /** @return list<array<string, mixed>> rows for the query's marketplaces / ASINs */
    public function rowsFor(ReportQuery $q, ?array $productIds = null): array
    {
        $ids = $productIds ?? $q->productIds;
        $asins = $ids === null ? null : $q->catalog->products->whereIn('id', $ids)->pluck('asin')->all();

        return array_values(array_filter(
            $this->snapshot($q->catalog)['rows'],
            fn ($r) => in_array($r['marketplace'], $q->mps, true) && ($asins === null || in_array($r['asin'], $asins, true)),
        ));
    }

    /** GET /inventory → InventoryResponse */
    public function inventory(ReportQuery $q): array
    {
        $status = $q->csv('status');
        $inScope = $this->rowsFor($q);
        $summary = array_fill_keys(['healthy', 'low', 'critical', 'overstock', 'out_of_stock'], 0);
        foreach ($inScope as $r) {
            $summary[$r['status']]++;
        }
        $rows = array_values(array_filter($inScope, fn ($r) => ! $status || in_array($r['status'], $status, true)));

        if ($q->sort) {
            $rows = Calc::sortRows($rows, $q->sort, 'daysOfCover');
        } else {
            usort($rows, fn ($a, $b) => ($a['daysOfCover'] ?? 1e9) <=> ($b['daysOfCover'] ?? 1e9));
        }

        return [
            'asOf' => $this->snapshot($q->catalog)['asOf'] ?? $q->anchor,
            'rows' => $rows,
            'summary' => $summary,
            'capacity' => $this->capacity($q),
            'shipments' => $this->shipments($q),
            'accountHealth' => $this->accountHealth($q),
        ];
    }

    private function capacity(ReportQuery $q): array
    {
        $rows = DB::table('fba_capacity')
            ->where('client_id', $q->client->id)
            ->whereIn('marketplace', $q->mps)
            ->orderBy('month')
            ->get()
            ->groupBy('marketplace');

        $out = [];
        foreach ($q->mps as $mp) {
            $list = $rows[$mp] ?? collect();
            $current = $list->whereNotNull('used_cubic_feet')->last();
            if (! $current) {
                continue;
            }
            $out[] = [
                'marketplace' => $mp,
                'unit' => 'cubic_feet',
                'limit' => (float) $current->limit_cubic_feet,
                'used' => (float) $current->used_cubic_feet,
                'months' => $list->where('month', '>', $current->month)->map(fn ($m) => [
                    'month' => substr((string) $m->month, 0, 7),
                    'limit' => (float) $m->limit_cubic_feet,
                    'projectedUse' => (float) $m->projected_cubic_feet,
                ])->values()->all(),
            ];
        }

        return $out;
    }

    private function shipments(ReportQuery $q): array
    {
        return DB::table('inbound_shipments')
            ->where('client_id', $q->client->id)
            ->whereIn('marketplace', $q->mps)
            ->where('status', '!=', 'closed')
            ->orderBy('eta')
            ->get()
            ->map(fn ($s) => [
                'id' => $s->external_id,
                'name' => $s->name,
                'marketplace' => $s->marketplace,
                'status' => $s->status,
                'units' => (int) $s->units,
                'skus' => (int) $s->skus,
                'createdAt' => substr((string) $s->created_on, 0, 10),
                'eta' => substr((string) $s->eta, 0, 10),
                'destination' => $s->destination,
            ])->all();
    }

    private function accountHealth(ReportQuery $q): array
    {
        $latest = DB::table('account_health_snapshots')
            ->where('client_id', $q->client->id)
            ->whereIn('marketplace', $q->mps)
            ->orderByDesc('snapshot_date')
            ->get()
            ->unique('marketplace')
            ->keyBy('marketplace');

        $out = [];
        foreach ($q->mps as $mp) {
            if (! $h = $latest[$mp] ?? null) {
                continue;
            }
            $row = [
                'marketplace' => $mp,
                'onTimeDeliveryRate' => (float) $h->on_time_delivery_rate,
                'onTimeDeliveryTarget' => (float) $h->on_time_delivery_target,
                'lateShipmentRate' => (float) $h->late_shipment_rate,
                'lateShipmentTarget' => (float) $h->late_shipment_target,
                'orderDefectRate' => (float) $h->order_defect_rate,
                'complianceIssues' => (int) $h->compliance_issues,
            ];
            $bad = $row['onTimeDeliveryRate'] < $row['onTimeDeliveryTarget'] || $row['lateShipmentRate'] > $row['lateShipmentTarget'];
            $row['status'] = $bad ? 'critical' : ($row['complianceIssues'] ? 'at_risk' : 'good');
            $out[] = $row;
        }

        return $out;
    }

    /** Worst stock health of a product across the query's marketplaces */
    public function worstStock(ReportQuery $q, int $productId): array
    {
        $rows = $this->rowsFor($q, [$productId]);
        if (! $rows) {
            return ['health' => 'healthy', 'cover' => null];
        }
        usort($rows, fn ($a, $b) => array_search($a['status'], self::HEALTH_ORDER) <=> array_search($b['status'], self::HEALTH_ORDER));

        return ['health' => $rows[0]['status'], 'cover' => $rows[0]['daysOfCover']];
    }
}
