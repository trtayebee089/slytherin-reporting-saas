<?php

namespace App\Http\Controllers\Api\DataFeeder;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Services\DataFeeder\AuditLogger;
use App\Support\Import\ShopifyCostsTemplate;
use App\Support\Reporting\ShopifyReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Shopify period financials (the bi-weekly sheet's "SHOPIFY PROFIT" tab): Shopify Sales and the
 * store costs per period, typed in on the Data Feeder page (source "manual") or imported.
 * Saving a period again replaces the manual figures for it; every change is audited.
 * Manual figures win over imported ones for the same period and field.
 */
class ShopifyFinancialsController extends Controller
{
    /** API field => column */
    public const FIELDS = [
        'shopifySales' => 'shopify_sales',
        'shippingCosts' => 'shipping_costs',
        'paymentFees' => 'payment_fees',
        'costOfGoods' => 'cost_of_goods',
        'taxes' => 'taxes',
        'metaAdSpend' => 'meta_ad_spend',
        'googleAdSpend' => 'google_ad_spend',
        'mcfFees' => 'mcf_fees',
        'metaAdSales' => 'meta_ad_sales',
        'metaAdOrders' => 'meta_ad_orders',
        'metaClicks' => 'meta_clicks',
        'metaImpressions' => 'meta_impressions',
        'metaAddsToCart' => 'meta_adds_to_cart',
        'metaContentViews' => 'meta_content_views',
    ];

    private const COUNTS = ['metaAdOrders', 'metaClicks', 'metaImpressions', 'metaAddsToCart', 'metaContentViews'];

    public function __construct(private readonly AuditLogger $audit) {}

    private static function row(object $r): array
    {
        $out = [
            'id' => (int) $r->id,
            'source' => $r->source,
            'periodStart' => substr((string) $r->period_start, 0, 10),
            'periodEnd' => substr((string) $r->period_end, 0, 10),
            'currency' => $r->currency,
            'notes' => $r->notes,
            'importBatchId' => $r->import_batch_id ? (int) $r->import_batch_id : null,
            'updatedBy' => $r->updated_by_name ?? null,
            'updatedAt' => $r->updated_at ? date('c', strtotime((string) $r->updated_at.' UTC')) : null,
        ];
        foreach (self::FIELDS as $key => $col) {
            $out[$key] = $r->{$col} === null ? null : (in_array($key, self::COUNTS, true) ? (int) $r->{$col} : round((float) $r->{$col}, 2));
            // Costs are amounts spent whatever sign they were stored with (ShopifyReport::COST_COLUMNS)
            if ($out[$key] !== null && in_array($col, ShopifyReport::COST_COLUMNS, true)) {
                $out[$key] = abs($out[$key]);
            }
        }
        // The sheet's formula, when every input is present
        $inputs = ['shopifySales', 'shippingCosts', 'paymentFees', 'costOfGoods', 'taxes', 'metaAdSpend', 'googleAdSpend', 'mcfFees'];
        $complete = ! in_array(null, array_map(fn ($k) => $out[$k], $inputs), true);
        $out['contributionProfit'] = $complete
            ? round($out['shopifySales'] - $out['shippingCosts'] - $out['paymentFees'] - $out['costOfGoods'] - $out['taxes'] - $out['metaAdSpend'] - $out['googleAdSpend'] - $out['mcfFees'], 2)
            : null;

        return $out;
    }

    /** GET /data-feeder/shopify-financials: every source, newest period first */
    public function index(ClientScopedRequest $request): JsonResponse
    {
        $rows = DB::table('shopify_period_costs as s')
            ->leftJoin('users as u', 'u.id', '=', 's.updated_by')
            ->where('s.client_id', $request->client()->id)
            ->orderByDesc('s.period_start')->orderBy('s.period_end')->orderBy('s.source')
            ->limit(500)
            ->get(['s.*', 'u.name as updated_by_name']);

        return response()->json(['items' => $rows->map(fn ($r) => self::row($r))->values()->all()]);
    }

    /**
     * GET /data-feeder/shopify-financials/template?periods=6: the fill-in workbook (XLSX), with the
     * last N complete dashboard bi-weeks already dated (1–26, default 6).
     */
    public function template(ClientScopedRequest $request): BinaryFileResponse
    {
        $d = $request->validate(['periods' => ['nullable', 'integer', 'min:1', 'max:26']]);
        $client = $request->client();
        $periods = ShopifyCostsTemplate::periods(now()->subDay()->toDateString(), (int) ($d['periods'] ?? 6));
        $path = tempnam(sys_get_temp_dir(), 'shopify-template-');
        ShopifyCostsTemplate::write($path, $client->name, $periods);
        $name = 'shopify-costs-template-'.$client->slug.'-'.end($periods)->to.'.xlsx';

        return response()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }

    /** PUT /data-feeder/shopify-financials: save the manual figures for one period */
    public function save(ClientScopedRequest $request): JsonResponse
    {
        $rules = [
            'periodStart' => ['required', 'date_format:Y-m-d'],
            'periodEnd' => ['required', 'date_format:Y-m-d', 'after_or_equal:periodStart'],
            'currency' => ['nullable', 'in:USD'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
        foreach (array_keys(self::FIELDS) as $k) {
            $rules[$k] = in_array($k, self::COUNTS, true)
                ? ['nullable', 'integer', 'min:0', 'max:4000000000']
                : ['nullable', 'numeric', 'min:-100000000', 'max:100000000', 'decimal:0,2'];
        }
        $d = $request->validate($rules);
        if (! array_filter(array_map(fn ($k) => $d[$k] ?? null, array_keys(self::FIELDS)), fn ($v) => $v !== null)) {
            throw ValidationException::withMessages(['shopifySales' => 'Enter at least one amount.']);
        }
        if ((strtotime($d['periodEnd']) - strtotime($d['periodStart'])) / 86400 > 366) {
            throw ValidationException::withMessages(['periodEnd' => 'A period can be at most a year long.']);
        }

        $client = $request->client();
        $user = $request->user();
        $values = ['currency' => 'USD', 'notes' => $d['notes'] ?? null, 'updated_by' => $user->id, 'updated_at' => now()];
        foreach (self::FIELDS as $k => $col) {
            $v = $d[$k] ?? null;
            // A cost typed as a negative number (Sellerboard style) is still a cost
            $values[$col] = $v !== null && in_array($col, ShopifyReport::COST_COLUMNS, true) ? abs((float) $v) : $v;
        }

        $id = DB::transaction(function () use ($client, $user, $d, $values) {
            $key = ['client_id' => $client->id, 'source' => 'manual', 'period_start' => $d['periodStart'], 'period_end' => $d['periodEnd']];
            $before = DB::table('shopify_period_costs')->where($key)->lockForUpdate()->first();
            if ($before) {
                DB::table('shopify_period_costs')->where('id', $before->id)->update($values);
                $id = (int) $before->id;
            } else {
                $id = (int) DB::table('shopify_period_costs')->insertGetId($key + $values + ['created_at' => now()]);
            }
            $after = DB::table('shopify_period_costs')->find($id);
            $this->audit->log($client->id, $user, $before ? 'shopify_financials.updated' : 'shopify_financials.created', 'shopify_period_costs', $id,
                $before ? self::row($before) : null, self::row($after));

            return $id;
        });

        $row = DB::table('shopify_period_costs as s')->leftJoin('users as u', 'u.id', '=', 's.updated_by')->where('s.id', $id)->first(['s.*', 'u.name as updated_by_name']);

        return response()->json(self::row($row));
    }

    /** DELETE /data-feeder/shopify-financials/:id: manual entries only (imports are corrected by re-importing) */
    public function destroy(ClientScopedRequest $request, string $id): JsonResponse
    {
        $client = $request->client();
        $row = DB::table('shopify_period_costs')->where('client_id', $client->id)->where('id', $id)->first();
        abort_if(! $row, 404, 'Entry not found');
        abort_if($row->source !== 'manual', 409, 'Imported figures are corrected by importing a new file, not deleted here.');
        DB::table('shopify_period_costs')->where('id', $row->id)->delete();
        $this->audit->log($client->id, $request->user(), 'shopify_financials.deleted', 'shopify_period_costs', (int) $row->id, self::row($row), null);

        return response()->json(['ok' => true]);
    }
}
