<?php

namespace App\Http\Controllers\Api\DataFeeder;

use App\Enums\Marketplace;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Http\Requests\SaveCostRequest;
use App\Models\Product;
use App\Models\ProductCost;
use App\Services\DataFeeder\AuditLogger;
use App\Services\DataFeeder\CostService;
use App\Support\Reporting\Calc;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class CostController extends Controller
{
    public function __construct(private readonly CostService $costs, private readonly AuditLogger $audit) {}

    private function product(ClientScopedRequest $request, string $asin): Product
    {
        $product = Product::query()->where('client_id', $request->client()->id)->where('is_parent', false)->where('asin', strtoupper($asin))->first();
        abort_if(! $product, 404, 'Product not found');

        return $product;
    }

    /** GET /data-feeder/cogs: products with the cost that applies on `date` (default today) */
    public function index(ClientScopedRequest $request): JsonResponse
    {
        $client = $request->client();
        $data = $request->validate([
            'marketplace' => ['nullable', Rule::in([...Marketplace::codes(), 'ALL'])],
            'search' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', Rule::in(['all', 'configured', 'partial', 'unconfigured'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'pageSize' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $date = $data['date'] ?? Carbon::now($client->timezone)->toDateString();
        $mpFilter = ($data['marketplace'] ?? 'ALL') === 'ALL' ? null : $data['marketplace'];
        $search = mb_strtolower(trim($data['search'] ?? ''));

        $products = Product::query()->where('client_id', $client->id)->where('is_parent', false)->with('marketplaces')->orderBy('title')->get();
        $costs = ProductCost::query()->with('creator')->where('client_id', $client->id)->whereNull('superseded_at')
            ->orderByDesc('effective_from')->get()->groupBy('product_id');

        $rows = [];
        foreach ($products as $p) {
            $listed = $p->marketplaces->where('active', true)->pluck('marketplace')
                ->sortBy(fn ($m) => array_search($m, Marketplace::codes(), true))->values()->all();
            if ($mpFilter && ! in_array($mpFilter, $listed, true)) {
                continue;
            }
            if ($search !== '' && ! collect([$p->title, $p->asin, $p->sku, (string) $p->id])->contains(fn ($v) => $v !== null && str_contains(mb_strtolower($v), $search))) {
                continue;
            }
            $own = $costs[$p->id] ?? collect();
            $applied = [];
            foreach ($mpFilter ? [$mpFilter] : $listed as $mp) {
                $c = $own->first(fn ($c) => $c->marketplace === $mp && $c->effective_from->toDateString() <= $date)
                    ?? $own->first(fn ($c) => $c->marketplace === null && $c->effective_from->toDateString() <= $date);
                $applied[] = [
                    'marketplace' => $mp,
                    'unitCost' => $c ? (float) $c->unit_cost : null,
                    'currency' => $c?->currency,
                    'effectiveFrom' => $c?->effective_from->toDateString(),
                    'appliesFrom' => $c ? ($c->marketplace ? 'marketplace' : 'default') : null,
                    'entryId' => $c ? (string) $c->id : null,
                ];
            }
            $configured = count(array_filter($applied, fn ($a) => $a['unitCost'] !== null));
            $status = $configured === 0 ? 'unconfigured' : ($configured < count($applied) ? 'partial' : 'configured');
            if (($data['status'] ?? 'all') !== 'all' && $data['status'] !== $status) {
                continue;
            }
            $latest = $own->sortByDesc('created_at')->first();
            $rows[] = [
                'asin' => $p->asin,
                'parentAsin' => $p->parent_asin,
                'sku' => $p->sku,
                'title' => $p->title,
                'productId' => (string) $p->id,
                'marketplaces' => $listed,
                'status' => $status,
                'costs' => $applied,
                'scheduled' => $own->filter(fn ($c) => $c->effective_from->toDateString() > $date)->count(),
                'lastUpdatedAt' => $latest?->created_at->toIso8601ZuluString(),
                'lastUpdatedBy' => $latest ? ($latest->creator?->name ?: ($latest->creator?->email ?? 'System')) : null,
            ];
        }

        return response()->json(Calc::paginate($rows, (int) ($data['page'] ?? 1), (int) ($data['pageSize'] ?? 50)) + ['date' => $date]);
    }

    /** GET /data-feeder/cogs/:asin: every cost version (incl. superseded) and the audit trail */
    public function show(ClientScopedRequest $request, string $asin): JsonResponse
    {
        $product = $this->product($request, $asin);
        $entries = ProductCost::query()->with('creator')->where('product_id', $product->id)
            ->orderByDesc('effective_from')->orderByDesc('id')->get();

        return response()->json([
            'asin' => $product->asin,
            'sku' => $product->sku,
            'title' => $product->title,
            'entries' => $entries->map(fn ($c) => CostService::entry($c))->all(),
            'audit' => $this->audit->trail($request->client()->id, 'product', [$product->id]),
        ]);
    }

    /** POST /data-feeder/cogs → ProductCostEntry (201) */
    public function store(SaveCostRequest $request): JsonResponse
    {
        $data = $request->validated();
        $cost = $this->costs->save($request->client(), $this->product($request, $data['asin']), [
            'marketplace' => $data['marketplace'],
            'unitCost' => (string) $data['unitCost'],
            'currency' => strtoupper($data['currency']),
            'effectiveFrom' => $data['effectiveFrom'],
            'supplierCost' => isset($data['supplierCost']) ? (string) $data['supplierCost'] : null,
            'notes' => $data['notes'] ?? null,
            'reference' => $data['reference'] ?? null,
            'reason' => $data['reason'] ?? null,
        ], $request->user());

        return response()->json(CostService::entry($cost->load('creator')), 201);
    }
}
