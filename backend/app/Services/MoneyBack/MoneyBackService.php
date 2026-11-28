<?php

namespace App\Services\MoneyBack;

use App\Models\Client;
use App\Models\User;
use App\Services\DataFeeder\AuditLogger;
use App\Support\Import\UploadInspector;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money Back claims (Sellerboard Returns and Lost & Damaged reports).
 *
 * An import upserts one item per claim: report figures are refreshed on every import, the team's
 * case tracking (status, case id, amount reimbursed, comments) is never overwritten. Items missing
 * from the newest report are flagged (in_latest_report = false) instead of deleted.
 */
final class MoneyBackService
{
    /**
     * Case statuses ("Reimbursement Status" in the team's sheet). new = still to file.
     * Returns-only outcomes: wait_60_days, returnless_resolution, partial_refund.
     */
    public const CASE_STATUSES = [
        'new', 'case_opened', 'wait_60_days',
        'reimbursed', 'partially_reimbursed', 'quantity_reimbursed',
        'inventory_found', 'returnless_resolution', 'partial_refund',
        'denied', 'resolved', 'excluded',
    ];

    /** Statuses where Amazon paid (cash or units) */
    public const RECOVERED = ['reimbursed', 'partially_reimbursed', 'quantity_reimbursed'];

    /** Statuses that end a claim without anything left to file */
    public const CLOSED = ['reimbursed', 'partially_reimbursed', 'quantity_reimbursed', 'inventory_found',
        'returnless_resolution', 'partial_refund', 'denied', 'resolved', 'excluded'];

    /** "Status" column of the sheet: what happened to the unit */
    public const DISPOSITIONS = ['sellable', 'unsellable', 'customer_damaged', 'defective', 'carrier_damaged'];

    private static function sqlList(array $v): string
    {
        return "'".implode("','", $v)."'";
    }

    /** Amazon order id prefix → marketplace */
    private const ORDER_PREFIX = [
        '111' => 'US', '112' => 'US', '113' => 'US', '114' => 'US',
        '701' => 'CA', '702' => 'CA',
        '202' => 'UK', '203' => 'UK', '204' => 'UK', '205' => 'UK', '206' => 'UK',
        '249' => 'AU', '250' => 'AU', '503' => 'AU',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /* ───────────────────────────── Import ───────────────────────────── */

    public function import(Client $client, string $type, UploadedFile $file, string $fallbackMarket, bool $dryRun, ?User $user): array
    {
        $format = UploadInspector::inspect($file);
        $parsed = ReportParser::parse($file->getRealPath(), $format, $type);
        if (! $parsed['items']) {
            throw ValidationException::withMessages(['file' => 'The report has no rows.']);
        }

        $matcher = new ProductMatcher($client->id);
        $clientMarkets = $client->marketplaceCodes();

        $records = [];
        $methods = ['asin' => 0, 'sku' => 0, 'title' => 0, 'none' => 0];
        $unmatched = [];
        foreach ($parsed['items'] as $it) {
            $m = $matcher->match($it['product'], $it['asinHint'] ?? null);
            $methods[$m['method']]++;
            if ($m['method'] === 'none') {
                $k = $m['asin'] ?? $m['title'];
                $unmatched[$k] ??= ['asin' => $m['asin'], 'sku' => $m['sku'], 'name' => $m['title'], 'rows' => 0,
                    'reason' => $m['asin'] ? 'ASIN not in the catalog' : 'No ASIN in the file and the title matches no single product'];
                $unmatched[$k]['rows']++;
            }

            if ($type === ReportParser::RETURNS) {
                $market = self::ORDER_PREFIX[substr($it['orderId'], 0, 3)] ?? $fallbackMarket;
                $key = implode('|', [$it['orderId'], $m['asin'] ?? ProductMatcher::normalize($m['title']), $it['refundDate'] ?? '']);
            } else {
                $market = $fallbackMarket;
                $key = $m['asin'] ?? mb_substr(ProductMatcher::normalize($m['title']), 0, 110);
            }
            if (! in_array($market, $clientMarkets, true) && $clientMarkets) {
                $market = in_array($fallbackMarket, $clientMarkets, true) ? $fallbackMarket : $clientMarkets[0];
            }
            // Same claim twice in one file (rare): keep both
            $base = mb_substr($key, 0, 112);
            $key = $base;
            for ($i = 2; isset($records[$key]); $i++) {
                $key = "$base#$i";
            }

            $records[$key] = [
                'item_key' => $key,
                'marketplace' => $market,
                // Sellerboard reports Money Back amounts in the account currency, not per marketplace
                'currency' => 'USD',
                'product_id' => $m['productId'],
                'asin' => $m['asin'],
                'sku' => $m['sku'] ? mb_substr($m['sku'], 0, 80) : null,
                'product_name' => mb_substr($m['title'], 0, 500),
                'match_method' => $m['method'],
                'estimated_amount' => $it['estimatedAmount'],
                'report_status' => $it['status'],
            ] + ($type === ReportParser::RETURNS ? [
                'order_id' => mb_substr($it['orderId'], 0, 30),
                'refund_date' => $it['refundDate'],
                'order_date' => $it['orderDate'],
                'units_sold' => $it['unitsSold'],
                'sale_amount' => $it['saleAmount'],
                'units_to_return' => $it['unitsToReturn'],
                'refunded_amount' => $it['refundedAmount'],
                'units_received' => $it['unitsReceived'],
                'days_since_claim' => $it['daysSinceClaim'],
                'reimbursed_cash' => $it['reimbursedCash'],
                'reimbursed_inventory' => $it['reimbursedInventory'],
            ] : [
                'units_lost' => $it['unitsLost'],
                'units_damaged' => $it['unitsDamaged'],
                'units_found' => $it['unitsFound'],
                'units_reimbursed' => $it['unitsReimbursed'],
                'units_missing' => $it['unitsMissing'],
                'last_event_date' => $it['lastEventDate'],
                'events' => json_encode($it['events']),
            ]);
        }

        $existing = DB::table('money_back_items')->where('client_id', $client->id)->where('report_type', $type)
            ->get(['id', 'item_key', 'in_latest_report', 'case_status', 'reimbursed_amount', 'match_method'])->keyBy('item_key');
        $new = array_diff_key($records, $existing->all());
        $updated = count($records) - count($new);
        $dropped = $existing->filter(fn ($e) => $e->in_latest_report && ! isset($records[$e->item_key]))->count();
        $sha = hash_file('sha256', $file->getRealPath());
        $sameFile = DB::table('money_back_imports')->where('client_id', $client->id)->where('report_type', $type)->where('sha256', $sha)->value('id');

        $summary = [
            'dryRun' => $dryRun,
            'reportType' => $type,
            'fileName' => UploadInspector::safeName($file->getClientOriginalName()),
            'rows' => $parsed['rows'],
            'items' => count($records),
            'new' => count($new),
            'updated' => $updated,
            'dropped' => $dropped,
            'reportTotal' => $parsed['reportTotal'],
            'matched' => ['asin' => $methods['asin'], 'sku' => $methods['sku'], 'title' => $methods['title']],
            'unmatched' => array_values($unmatched),
            'unmatchedRows' => $methods['none'],
            'sameFileAsImport' => $sameFile ? (int) $sameFile : null,
            'importId' => null,
        ];
        if ($dryRun) {
            return $summary;
        }

        $importId = null;
        DB::transaction(function () use ($client, $type, $records, $existing, $sha, $summary, $user, &$importId) {
            $now = now();
            $importId = DB::table('money_back_imports')->insertGetId([
                'client_id' => $client->id,
                'report_type' => $type,
                'file_name' => $summary['fileName'],
                'sha256' => $sha,
                'rows_total' => $summary['rows'],
                'items_new' => $summary['new'],
                'items_updated' => $summary['updated'],
                'items_dropped' => $summary['dropped'],
                'matched' => array_sum($summary['matched']),
                'unmatched' => $summary['unmatchedRows'],
                'report_total' => $summary['reportTotal'],
                'uploaded_by' => $user?->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('money_back_items')->where('client_id', $client->id)->where('report_type', $type)
                ->update(['in_latest_report' => false]);

            foreach ($records as $key => $rec) {
                $rec += ['in_latest_report' => true, 'last_import_id' => $importId, 'updated_at' => $now];
                $old = $existing[$key] ?? null;
                // The report itself shows the claim was settled: move untouched cases along
                $settled = ($type === ReportParser::RETURNS && (($rec['reimbursed_cash'] ?? 0) > 0 || ($rec['reimbursed_inventory'] ?? 0) > 0))
                    || ($type === ReportParser::LOST_DAMAGED && ($rec['units_missing'] ?? 1) === 0);
                if ($old) {
                    // A manual product mapping is kept
                    $manual = $old->match_method === 'manual';
                    if ($manual) {
                        unset($rec['product_id'], $rec['match_method'], $rec['asin']);
                    }
                    if ($settled && in_array($old->case_status, ['new', 'case_opened'], true)) {
                        $rec += $this->autoSettle($type, $rec, $old->reimbursed_amount);
                    }
                    DB::table('money_back_items')->where('id', $old->id)->update($rec);
                } else {
                    $rec += ['client_id' => $client->id, 'report_type' => $type, 'first_import_id' => $importId, 'created_at' => $now];
                    if ($settled) {
                        $rec += $this->autoSettle($type, $rec, null);
                    }
                    DB::table('money_back_items')->insert($rec);
                }
            }
            $this->audit->log($client->id, $user, 'money_back.import', 'money_back_import', $importId, null, null, [
                'type' => $type, 'items' => $summary['items'], 'new' => $summary['new'], 'dropped' => $summary['dropped'],
            ]);
        });
        $summary['importId'] = $importId;

        return $summary;
    }

    private function autoSettle(string $type, array $rec, mixed $current): array
    {
        if ($type === ReportParser::RETURNS) {
            $amount = $current ?? (($rec['reimbursed_cash'] ?? 0) + ($rec['reimbursed_inventory'] ?? 0));

            return ['case_status' => 'reimbursed', 'reimbursed_amount' => $amount];
        }

        return ['case_status' => ($rec['units_reimbursed'] ?? 0) > 0 ? 'reimbursed' : 'inventory_found'];
    }

    /* ───────────────────────────── Reading ───────────────────────────── */

    /**
     * SQL factor to the reporting currency. Sellerboard already states Money Back amounts in the
     * account currency (USD), so no FX is applied; kept as one place to change if that differs.
     */
    private static function fx(string $market): string
    {
        return '1';
    }

    private function base(Client $client, string $type, string $market)
    {
        return DB::table('money_back_items as i')
            ->leftJoin('marketplaces as m', 'm.code', '=', 'i.marketplace')
            ->where('i.client_id', $client->id)->where('i.report_type', $type)
            ->when($market !== 'ALL', fn ($q) => $q->where('i.marketplace', $market));
    }

    public function summary(Client $client, string $type, string $market): array
    {
        $fx = self::fx($market);
        $waiting = "i.report_status = 'Waiting'";
        $claimable = "i.case_status = 'new' AND i.in_latest_report = 1 AND COALESCE(i.estimated_amount,0) > 0 AND NOT ($waiting)";
        $recoveredIn = self::sqlList(self::RECOVERED);
        // Recovery rate base: claims Amazon decided on (paid or denied)
        $closed = 'i.case_status IN ('.self::sqlList([...self::RECOVERED, 'denied']).')';
        $value = $type === ReportParser::RETURNS ? 'COALESCE(i.estimated_amount, i.refunded_amount, 0)' : 'COALESCE(i.estimated_amount, 0)';

        $t = $this->base($client, $type, $market)->selectRaw("
            SUM(CASE WHEN $claimable THEN i.estimated_amount * $fx ELSE 0 END) AS claimable,
            SUM(CASE WHEN $claimable THEN 1 ELSE 0 END) AS claimable_n,
            SUM(CASE WHEN i.case_status = 'new' AND i.in_latest_report = 1 AND $waiting THEN COALESCE(i.refunded_amount,0) * $fx ELSE 0 END) AS watching,
            SUM(CASE WHEN i.case_status = 'new' AND i.in_latest_report = 1 AND $waiting THEN 1 ELSE 0 END) AS watching_n,
            SUM(CASE WHEN i.case_status IN ('case_opened','wait_60_days') THEN $value * $fx ELSE 0 END) AS in_case,
            SUM(CASE WHEN i.case_status IN ('case_opened','wait_60_days') THEN 1 ELSE 0 END) AS in_case_n,
            SUM(CASE WHEN i.case_status IN ($recoveredIn) THEN COALESCE(i.reimbursed_amount,0) * $fx ELSE 0 END) AS recovered,
            SUM(CASE WHEN i.case_status IN ($recoveredIn) THEN 1 ELSE 0 END) AS recovered_n,
            SUM(CASE WHEN i.in_latest_report = 1 OR i.case_status != 'new' THEN COALESCE(i.units_to_return, COALESCE(i.units_lost,0) + COALESCE(i.units_damaged,0), 0) ELSE 0 END) AS total_units,
            SUM(CASE WHEN $closed THEN $value * $fx ELSE 0 END) AS closed_value,
            SUM(CASE WHEN i.case_status = 'denied' THEN 1 ELSE 0 END) AS denied_n,
            SUM(CASE WHEN i.case_status = 'new' AND i.in_latest_report = 0 AND COALESCE(i.estimated_amount,0) > 0 THEN i.estimated_amount * $fx ELSE 0 END) AS lapsed,
            SUM(CASE WHEN i.case_status = 'new' AND i.in_latest_report = 0 AND COALESCE(i.estimated_amount,0) > 0 THEN 1 ELSE 0 END) AS lapsed_n,
            SUM(CASE WHEN i.in_latest_report = 1 THEN COALESCE(i.estimated_amount,0) * $fx ELSE 0 END) AS report_total,
            SUM(CASE WHEN i.in_latest_report = 1 AND i.product_id IS NULL THEN 1 ELSE 0 END) AS unmatched_n,
            SUM(CASE WHEN i.in_latest_report = 1 THEN 1 ELSE 0 END) AS latest_n,
            SUM(CASE WHEN i.in_latest_report = 1 THEN COALESCE(i.units_lost,0) ELSE 0 END) AS u_lost,
            SUM(CASE WHEN i.in_latest_report = 1 THEN COALESCE(i.units_damaged,0) ELSE 0 END) AS u_damaged,
            SUM(CASE WHEN i.in_latest_report = 1 THEN COALESCE(i.units_found,0) ELSE 0 END) AS u_found,
            SUM(CASE WHEN i.in_latest_report = 1 THEN COALESCE(i.units_reimbursed,0) ELSE 0 END) AS u_reimbursed,
            SUM(CASE WHEN i.in_latest_report = 1 THEN COALESCE(i.units_missing,0) ELSE 0 END) AS u_missing,
            SUM(CASE WHEN $claimable THEN COALESCE(i.units_to_return, i.units_missing, 0) ELSE 0 END) AS claimable_units
        ")->first();

        $f = fn ($v) => round((float) $v, 2);
        $n = fn ($v) => (int) $v;

        $pipeline = $this->base($client, $type, $market)
            ->selectRaw("i.case_status AS s, COUNT(*) AS n, SUM($value * $fx) AS v")
            ->where(fn ($q) => $q->where('i.in_latest_report', true)->orWhere('i.case_status', '!=', 'new'))
            ->groupBy('i.case_status')->get()
            ->map(fn ($r) => ['status' => $r->s, 'count' => (int) $r->n, 'value' => $f($r->v)])->values();

        // Sheet header row: units per disposition ("Customer-Damaged 58 · Unsellable 62 · Sellable 32")
        $units = 'COALESCE(i.units_to_return, COALESCE(i.units_lost,0) + COALESCE(i.units_damaged,0), 1)';
        $dispositions = $this->base($client, $type, $market)
            ->whereNotNull('i.disposition')
            ->selectRaw("i.disposition AS d, COUNT(*) AS n, SUM($units) AS u")
            ->groupBy('i.disposition')->get()
            ->map(fn ($r) => ['disposition' => $r->d, 'count' => (int) $r->n, 'units' => (int) $r->u])->values();

        $byProduct = $this->base($client, $type, $market)
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->whereRaw($claimable)
            ->selectRaw("COALESCE(i.asin, i.product_name) AS k, MAX(i.asin) AS asin, MAX(COALESCE(p.short_title, p.title, i.product_name)) AS title,
                MAX(p.image_url) AS image, COUNT(*) AS n, SUM(i.estimated_amount * $fx) AS v,
                SUM(COALESCE(i.units_to_return, i.units_missing, 0)) AS u")
            ->groupBy('k')->orderByDesc('v')->limit(10)->get()
            ->map(fn ($r) => ['asin' => $r->asin, 'title' => $r->title, 'image' => $r->image, 'items' => (int) $r->n, 'units' => (int) $r->u, 'value' => $f($r->v)])->values();

        // Claimable value by refund month (returns) or last event month (L&D): shows the deadline pressure
        $dateCol = $type === ReportParser::RETURNS ? 'i.refund_date' : 'i.last_event_date';
        $byMonth = $this->base($client, $type, $market)->whereRaw($claimable)->whereNotNull(DB::raw($dateCol))
            ->selectRaw("DATE_FORMAT($dateCol, '%Y-%m') AS ym, COUNT(*) AS n, SUM(i.estimated_amount * $fx) AS v")
            ->groupBy('ym')->orderBy('ym')->get()
            ->map(fn ($r) => ['month' => $r->ym, 'items' => (int) $r->n, 'value' => $f($r->v)])->values();

        $last = DB::table('money_back_imports as x')->leftJoin('users as u', 'u.id', '=', 'x.uploaded_by')
            ->where('x.client_id', $client->id)->where('x.report_type', $type)->orderByDesc('x.id')
            ->first(['x.id', 'x.file_name', 'x.created_at', 'x.rows_total', 'x.report_total', 'u.name as by']);

        $closedValue = (float) $t->closed_value;

        return [
            'currency' => 'USD',
            'claimable' => ['value' => $f($t->claimable), 'count' => $n($t->claimable_n), 'units' => $n($t->claimable_units)],
            'watching' => ['value' => $f($t->watching), 'count' => $n($t->watching_n)],
            'inCase' => ['value' => $f($t->in_case), 'count' => $n($t->in_case_n)],
            'recovered' => ['value' => $f($t->recovered), 'count' => $n($t->recovered_n)],
            'denied' => ['count' => $n($t->denied_n)],
            'lapsed' => ['value' => $f($t->lapsed), 'count' => $n($t->lapsed_n)],
            'recoveryRate' => $closedValue > 0 ? round((float) $t->recovered / $closedValue, 4) : null,
            'reportTotal' => $f($t->report_total),
            'latestItems' => $n($t->latest_n),
            'unmatched' => $n($t->unmatched_n),
            'units' => $type === ReportParser::LOST_DAMAGED ? [
                'lost' => $n($t->u_lost), 'damaged' => $n($t->u_damaged), 'found' => $n($t->u_found),
                'reimbursed' => $n($t->u_reimbursed), 'missing' => $n($t->u_missing),
            ] : null,
            'pipeline' => $pipeline,
            'dispositions' => $dispositions,
            'totalUnits' => $n($t->total_units),
            'byProduct' => $byProduct,
            'byMonth' => $byMonth,
            'lastImport' => $last ? [
                'id' => (int) $last->id,
                'fileName' => $last->file_name,
                'at' => date('c', strtotime((string) $last->created_at.' UTC')),
                'by' => $last->by,
                'rows' => (int) $last->rows_total,
            ] : null,
        ];
    }

    public function items(Client $client, string $type, string $market, array $f): array
    {
        $q = $this->base($client, $type, $market)
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'i.case_updated_by');

        $view = $f['view'] ?? 'open';
        if ($view === 'open') {
            $q->where(fn ($w) => $w->where(fn ($x) => $x->where('i.case_status', 'new')->where('i.in_latest_report', true))
                ->orWhereIn('i.case_status', ['case_opened', 'wait_60_days']));
        } elseif ($view === 'claimable') {
            $q->where('i.case_status', 'new')->where('i.in_latest_report', true)->where('i.estimated_amount', '>', 0)
                ->where(fn ($w) => $w->whereNull('i.report_status')->orWhere('i.report_status', '!=', 'Waiting'));
        } elseif ($view === 'waiting') {
            $q->where('i.case_status', 'new')->where('i.in_latest_report', true)->where('i.report_status', 'Waiting');
        } elseif ($view === 'closed') {
            $q->whereIn('i.case_status', self::CLOSED);
        } elseif ($view === 'lapsed') {
            $q->where('i.case_status', 'new')->where('i.in_latest_report', false);
        }
        if (! empty($f['caseStatus'])) {
            $q->where('i.case_status', $f['caseStatus']);
        }
        if (! empty($f['disposition'])) {
            $f['disposition'] === 'none' ? $q->whereNull('i.disposition') : $q->where('i.disposition', $f['disposition']);
        }
        if (! empty($f['unmatched'])) {
            $q->whereNull('i.product_id');
        }
        if (! empty($f['asin'])) {
            $q->where('i.asin', $f['asin']);
        }
        if (! empty($f['search'])) {
            $s = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['search']).'%';
            $q->where(fn ($w) => $w->where('i.product_name', 'like', $s)->orWhere('i.asin', 'like', $s)->orWhere('i.sku', 'like', $s)
                ->orWhere('i.order_id', 'like', $s)->orWhere('i.case_id', 'like', $s)->orWhere('p.title', 'like', $s));
        }

        $total = (clone $q)->count();
        $sort = $f['sort'] ?? 'order';
        // "order": the sheet's layout. Sorted by order ID (L&D: ASIN), and rows sharing a Seller
        // Support case ID stay together, placed where the case's first order ID sorts.
        $key = $type === ReportParser::RETURNS ? 'i.order_id' : 'i.asin';
        match ($sort) {
            'order' => $q->orderByRaw("CASE WHEN i.case_id IS NULL THEN $key ELSE MIN($key) OVER (PARTITION BY i.case_id) END")
                ->orderBy('i.case_id')->orderBy($key),
            'order_date' => $q->orderBy($type === ReportParser::RETURNS ? 'i.order_date' : 'i.last_event_date')->orderBy($key),
            'date' => $q->orderByDesc($type === ReportParser::RETURNS ? 'i.refund_date' : 'i.last_event_date'),
            'oldest' => $q->orderBy($type === ReportParser::RETURNS ? 'i.refund_date' : 'i.last_event_date'),
            'updated' => $q->orderByDesc('i.case_updated_at'),
            default => $q->orderByRaw('COALESCE(i.estimated_amount, i.refunded_amount, 0) DESC'),
        };
        $page = max(1, (int) ($f['page'] ?? 1));
        $size = 50;
        $rows = $q->orderBy('i.id')->offset(($page - 1) * $size)->limit($size)
            ->get(['i.*', 'p.title as catalog_title', 'p.short_title', 'p.image_url', 'u.name as case_updated_by_name']);

        return ['total' => $total, 'page' => $page, 'pageSize' => $size, 'items' => $rows->map(fn ($r) => $this->present($r))->values()];
    }

    public function present(object $r): array
    {
        $num = fn ($v) => $v === null ? null : round((float) $v, 2);
        $int = fn ($v) => $v === null ? null : (int) $v;

        return [
            'id' => (int) $r->id,
            'marketplace' => $r->marketplace,
            'currency' => $r->currency,
            'product' => [
                'id' => $r->product_id ? (int) $r->product_id : null,
                'asin' => $r->asin,
                'sku' => $r->sku,
                'name' => $r->product_name,
                'catalogTitle' => $r->short_title ?? $r->catalog_title ?? null,
                'image' => $r->image_url ?? null,
                'match' => $r->match_method,
            ],
            'orderId' => $r->order_id,
            'refundDate' => $r->refund_date,
            'orderDate' => $r->order_date,
            'unitsSold' => $int($r->units_sold),
            'saleAmount' => $num($r->sale_amount),
            'unitsToReturn' => $int($r->units_to_return),
            'refundedAmount' => $num($r->refunded_amount),
            'unitsReceived' => $int($r->units_received),
            'daysSinceClaim' => $int($r->days_since_claim),
            'reimbursedCash' => $num($r->reimbursed_cash),
            'reimbursedInventory' => $num($r->reimbursed_inventory),
            'units' => $r->report_type === ReportParser::LOST_DAMAGED ? [
                'lost' => $int($r->units_lost), 'damaged' => $int($r->units_damaged), 'found' => $int($r->units_found),
                'reimbursed' => $int($r->units_reimbursed), 'missing' => $int($r->units_missing),
            ] : null,
            'lastEventDate' => $r->last_event_date,
            'events' => $r->events ? json_decode($r->events, true) : [],
            'estimatedAmount' => $num($r->estimated_amount),
            'reportStatus' => $r->report_status,
            'caseStatus' => $r->case_status,
            'caseId' => $r->case_id,
            'disposition' => $r->disposition ?? null,
            'reimbursedAmount' => $num($r->reimbursed_amount),
            'comments' => $r->comments,
            'caseUpdatedBy' => $r->case_updated_by_name ?? null,
            'caseUpdatedAt' => $r->case_updated_at ? date('c', strtotime((string) $r->case_updated_at.' UTC')) : null,
            'inLatestReport' => (bool) $r->in_latest_report,
            'firstSeenAt' => $r->created_at ? date('c', strtotime((string) $r->created_at.' UTC')) : null,
        ];
    }

    /* ───────────────────────────── Case tracking ───────────────────────────── */

    public function update(Client $client, int $id, array $data, User $user): array
    {
        $item = DB::table('money_back_items')->where('client_id', $client->id)->where('id', $id)->first();
        abort_if(! $item, 404, 'Item not found.');

        $patch = [];
        foreach (['caseStatus' => 'case_status', 'caseId' => 'case_id', 'disposition' => 'disposition', 'reimbursedAmount' => 'reimbursed_amount', 'comments' => 'comments'] as $k => $col) {
            if (array_key_exists($k, $data)) {
                $v = $data[$k];
                $patch[$col] = is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v);
            }
        }
        if (array_key_exists('productAsin', $data)) {
            if ($data['productAsin']) {
                $p = DB::table('products')->where('client_id', $client->id)->where('asin', strtoupper($data['productAsin']))->first(['id', 'asin', 'sku']);
                if (! $p) {
                    throw ValidationException::withMessages(['productAsin' => 'This ASIN is not in the catalog of this client.']);
                }
                $patch += ['product_id' => $p->id, 'asin' => $p->asin, 'match_method' => 'manual'];
            } else {
                $patch += ['product_id' => null, 'match_method' => 'none'];
            }
        }
        $patch += ['case_updated_by' => $user->id, 'case_updated_at' => now(), 'updated_at' => now()];
        DB::table('money_back_items')->where('id', $id)->update($patch);

        $before = array_intersect_key((array) $item, $patch);
        $this->audit->log($client->id, $user, 'money_back.case_updated', 'money_back_item', $id, $before, array_diff_key($patch, ['updated_at' => 1, 'case_updated_at' => 1]));

        $row = DB::table('money_back_items as i')->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'i.case_updated_by')->where('i.id', $id)
            ->first(['i.*', 'p.title as catalog_title', 'p.short_title', 'p.image_url', 'u.name as case_updated_by_name']);

        return $this->present($row);
    }

    /**
     * One case status (and optionally one shared case ID / comment) for many claims. Ids of
     * another client are ignored, never changed. Returns how many claims were updated.
     */
    public function bulkUpdate(Client $client, array $ids, array $data, User $user): int
    {
        $rows = DB::table('money_back_items')->where('client_id', $client->id)->whereIn('id', $ids)
            ->get(['id', 'case_status', 'case_id', 'comments']);
        if ($rows->isEmpty()) {
            return 0;
        }
        $patch = ['case_status' => $data['caseStatus'], 'case_updated_by' => $user->id, 'case_updated_at' => now(), 'updated_at' => now()];
        if (! empty($data['caseId'])) {
            $patch['case_id'] = trim($data['caseId']);
        }
        if (! empty($data['comments'])) {
            $patch['comments'] = trim($data['comments']);
        }
        if (! empty($data['disposition'])) {
            $patch['disposition'] = $data['disposition'];
        }

        DB::transaction(function () use ($client, $rows, $patch, $user) {
            DB::table('money_back_items')->whereIn('id', $rows->pluck('id'))->update($patch);
            foreach ($rows as $r) {
                $this->audit->log($client->id, $user, 'money_back.case_updated', 'money_back_item', (int) $r->id,
                    ['case_status' => $r->case_status, 'case_id' => $r->case_id],
                    array_intersect_key($patch, ['case_status' => 1, 'case_id' => 1, 'comments' => 1, 'disposition' => 1]),
                    ['bulk' => true]);
            }
        });

        return $rows->count();
    }

    public function imports(Client $client, string $type): array
    {
        return DB::table('money_back_imports as x')->leftJoin('users as u', 'u.id', '=', 'x.uploaded_by')
            ->where('x.client_id', $client->id)->where('x.report_type', $type)->orderByDesc('x.id')->limit(25)
            ->get(['x.*', 'u.name as by'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'fileName' => $r->file_name,
                'at' => date('c', strtotime((string) $r->created_at.' UTC')),
                'by' => $r->by,
                'rows' => (int) $r->rows_total,
                'new' => (int) $r->items_new,
                'updated' => (int) $r->items_updated,
                'dropped' => (int) $r->items_dropped,
                'matched' => (int) $r->matched,
                'unmatched' => (int) $r->unmatched,
                'reportTotal' => round((float) $r->report_total, 2),
            ])->values()->all();
    }
}
