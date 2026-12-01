<?php

namespace App\Services\Sellerboard;

use App\Models\Client;
use App\Models\User;
use App\Services\DataFeeder\AuditLogger;
use App\Support\Import\UploadInspector;
use App\Support\Reporting\DateRange;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sellerboard parent-level performance for the 10-day report: imports of the Dashboard export
 * "Products, group by parent" (one marketplace and period per file; a newer file of the same
 * marketplace and period replaces the older one) and the client's active parent list.
 */
class ParentReportService
{
    /** Parent figures summed by totals() (all amounts in the marketplace's currency) */
    public const FIELDS = [
        'units' => 'units', 'refundUnits' => 'refund_units', 'sales' => 'sales', 'promo' => 'promo',
        'adSpend' => 'ad_spend', 'refundCost' => 'refund_cost', 'amazonFees' => 'amazon_fees',
        'cogs' => 'cogs', 'sessions' => 'sessions', 'netProfit' => 'net_profit',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{0: string, 1: string}|null  $period  [from, to]; null = read it from the file name
     */
    public function import(Client $client, UploadedFile $file, string $market, ?array $period, bool $dryRun, ?User $user): array
    {
        $format = UploadInspector::inspect($file);
        $name = UploadInspector::safeName($file->getClientOriginalName());
        $parsed = ParentReportParser::parse($file->getRealPath(), $format, $name);
        $period ??= $parsed['period'];
        if (! $period) {
            throw ValidationException::withMessages(['periodStart' => 'The file name has no period (…_DD_MM_YYYY-DD_MM_YYYY_…). Enter the period start and end.']);
        }
        if (! $parsed['parents']) {
            throw ValidationException::withMessages(['file' => 'The report has no product rows.']);
        }
        [$from, $to] = $period;
        $active = $this->activeAsins($client);
        $parents = array_values($parsed['parents']);
        $salesTotal = array_sum(array_map(fn ($p) => (float) $p['sales'], $parents));
        $replaces = DB::table('sellerboard_parent_metrics')->where('client_id', $client->id)->where('marketplace', $market)
            ->where('period_start', $from)->where('period_end', $to)->count();

        $summary = [
            'dryRun' => $dryRun,
            'marketplace' => $market,
            'periodStart' => $from,
            'periodEnd' => $to,
            'fileName' => $name,
            'rows' => $parsed['rows'],
            'parents' => count($parents),
            'salesTotal' => round($salesTotal, 2),
            'replaces' => $replaces,
            'activeMatched' => $active ? count(array_filter($parents, fn ($p) => isset($active[$p['asin']]))) : null,
            'activeMissing' => $active ? array_values(array_diff(array_keys($active), array_column($parents, 'asin'))) : [],
            'items' => array_map(fn ($p) => [
                'asin' => $p['asin'], 'title' => $p['title'], 'standalone' => $p['standalone'],
                'units' => (int) ($p['units'] ?? 0), 'sales' => round((float) $p['sales'], 2),
                'active' => $active ? isset($active[$p['asin']]) : null,
            ], $parents),
        ];
        if ($dryRun) {
            return $summary;
        }

        $id = DB::transaction(function () use ($client, $file, $market, $from, $to, $name, $parsed, $parents, $salesTotal, $user) {
            $id = DB::table('sellerboard_parent_imports')->insertGetId([
                'client_id' => $client->id, 'marketplace' => $market, 'period_start' => $from, 'period_end' => $to,
                'file_name' => $name, 'file_hash' => hash_file('sha256', $file->getRealPath()),
                'rows_total' => $parsed['rows'], 'parents' => count($parents), 'sales_total' => round($salesTotal, 4),
                'uploaded_by' => $user?->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Newest file wins for this marketplace and period
            DB::table('sellerboard_parent_metrics')->where('client_id', $client->id)->where('marketplace', $market)
                ->where('period_start', $from)->where('period_end', $to)->delete();
            foreach (array_chunk($parents, 200) as $chunk) {
                DB::table('sellerboard_parent_metrics')->insert(array_map(fn ($p) => [
                    'client_id' => $client->id, 'import_id' => $id, 'marketplace' => $market,
                    'period_start' => $from, 'period_end' => $to,
                    'parent_asin' => $p['asin'], 'title' => $p['title'], 'standalone' => $p['standalone'],
                    'units' => (int) ($p['units'] ?? 0), 'refund_units' => (int) ($p['refundUnits'] ?? 0),
                    'sales' => $p['sales'] ?? 0, 'promo' => $p['promo'] ?? 0, 'ad_spend' => $p['ads'] ?? 0,
                    'sp_spend' => $p['sp'] ?? 0, 'sd_spend' => $p['sd'] ?? 0, 'sb_spend' => $p['sb'] ?? 0, 'sbv_spend' => $p['sbv'] ?? 0,
                    'refund_cost' => $p['refundCost'] ?? 0, 'amazon_fees' => $p['amazonFees'] ?? 0, 'cogs' => $p['cogs'] ?? 0,
                    'gross_profit' => $p['grossProfit'], 'net_profit' => $p['netProfit'],
                    'sessions' => (int) ($p['sessions'] ?? 0),
                    'created_at' => now(), 'updated_at' => now(),
                ], $chunk));
            }

            return $id;
        });
        $this->audit->log($client->id, $user, 'sellerboard_parents.imported', 'sellerboard_parent_import', $id, null,
            ['marketplace' => $market, 'periodStart' => $from, 'periodEnd' => $to, 'parents' => count($parents), 'sales' => round($salesTotal, 2)]);

        return ['id' => $id] + $summary;
    }

    public function imports(Client $client, int $limit = 25): array
    {
        return DB::table('sellerboard_parent_imports as x')->leftJoin('users as u', 'u.id', '=', 'x.uploaded_by')
            ->where('x.client_id', $client->id)->orderByDesc('x.id')->limit($limit)
            ->get(['x.*', 'u.name as by'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'marketplace' => $r->marketplace,
                'periodStart' => substr((string) $r->period_start, 0, 10),
                'periodEnd' => substr((string) $r->period_end, 0, 10),
                'fileName' => $r->file_name,
                'parents' => (int) $r->parents,
                'salesTotal' => round((float) $r->sales_total, 2),
                'by' => $r->by,
                'at' => date('c', strtotime((string) $r->created_at.' UTC')),
            ])->values()->all();
    }

    /** @return array<string, string|null> active parent ASIN => title (empty: no list, every parent counts) */
    public function activeAsins(Client $client): array
    {
        return DB::table('report_parents')->where('client_id', $client->id)->orderBy('parent_asin')
            ->pluck('title', 'parent_asin')->all();
    }

    /**
     * The active parent list. `title` is the parent's real product name: the newest Sellerboard
     * import, else the catalog's parent title (not the "Parent <ASIN>" placeholder), else its first
     * child's title; the short name typed into the list (`label`) only when none is known.
     */
    public function activeParents(Client $client): array
    {
        $titles = DB::table('sellerboard_parent_metrics')->where('client_id', $client->id)
            ->whereNotNull('title')->where('title', '!=', '')
            ->orderBy('period_start')->orderBy('id')->pluck('title', 'parent_asin')->all();
        $catalog = DB::table('products')->where('client_id', $client->id)
            ->whereRaw("title <> CONCAT('Parent ', asin)")->pluck('title', 'asin')->all();
        $childTitles = DB::table('products')->where('client_id', $client->id)->where('is_parent', false)
            ->whereNotNull('parent_asin')->orderByDesc('id')->pluck('title', 'parent_asin')->all();
        $children = DB::table('products')->where('client_id', $client->id)->where('is_parent', false)
            ->whereNotNull('parent_asin')->selectRaw('parent_asin, COUNT(*) AS n')->groupBy('parent_asin')->pluck('n', 'parent_asin')->all();

        $out = [];
        foreach ($this->activeAsins($client) as $asin => $label) {
            $out[] = [
                'asin' => $asin,
                'title' => $titles[$asin] ?? $catalog[$asin] ?? $childTitles[$asin] ?? $label,
                'label' => $label,
                'children' => (int) ($children[$asin] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Replace the active parent list. Accepts ASINs and optional titles.
     *
     * @param  list<array{asin: string, title?: string|null}>  $items
     */
    public function saveActiveParents(Client $client, array $items, ?User $user): array
    {
        $before = array_keys($this->activeAsins($client));
        $rows = [];
        foreach ($items as $it) {
            $asin = strtoupper(trim($it['asin']));
            $rows[$asin] = ['client_id' => $client->id, 'parent_asin' => $asin,
                'title' => isset($it['title']) && trim((string) $it['title']) !== '' ? mb_substr(trim((string) $it['title']), 0, 500) : null,
                'created_by' => $user?->id, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::transaction(function () use ($client, $rows) {
            DB::table('report_parents')->where('client_id', $client->id)->delete();
            if ($rows) {
                DB::table('report_parents')->insert(array_values($rows));
            }
        });
        $this->audit->log($client->id, $user, 'report_parents.updated', 'client', $client->id,
            ['parents' => $before], ['parents' => array_keys($rows)]);

        return $this->activeParents($client);
    }

    /**
     * Product ids that belong to the active parents (children by parent ASIN, plus products whose
     * own ASIN is listed: standalone products and the parent rows). Null when there is no list.
     *
     * @return list<int>|null
     */
    public function activeProductIds(Client $client): ?array
    {
        $asins = array_keys($this->activeAsins($client));
        if (! $asins) {
            return null;
        }

        return DB::table('products')->where('client_id', $client->id)
            ->where(fn ($q) => $q->whereIn('parent_asin', $asins)->orWhereIn('asin', $asins))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Sellerboard parent totals for exactly this marketplace and window, active parents only.
     * Null when no import covers the window.
     *
     * @return array<string, float>|null
     */
    public function totals(Client $client, string $market, DateRange $range): ?array
    {
        $q = DB::table('sellerboard_parent_metrics')->where('client_id', $client->id)->where('marketplace', $market)
            ->where('period_start', $range->from)->where('period_end', $range->to);
        if (! (clone $q)->exists()) {
            return null;
        }
        $active = array_keys($this->activeAsins($client));
        if ($active) {
            $q->whereIn('parent_asin', $active);
        }
        $row = $q->selectRaw(implode(', ', array_map(fn ($col, $key) => "COALESCE(SUM($col), 0) AS `$key`", self::FIELDS, array_keys(self::FIELDS))))->first();

        return array_map(fn ($v) => (float) $v, (array) $row);
    }
}
