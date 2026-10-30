<?php

namespace App\Http\Controllers\Api\DataFeeder;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Http\Requests\SaveFeeRequest;
use App\Models\AmazonFeeEntry;
use App\Services\DataFeeder\AuditLogger;
use App\Services\DataFeeder\FeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class FeeController extends Controller
{
    public function __construct(private readonly FeeService $fees, private readonly AuditLogger $audit) {}

    /** Current version of an entry (by its stable entry id) inside the requested client */
    private function current(ClientScopedRequest $request, string $entryId): AmazonFeeEntry
    {
        $entry = AmazonFeeEntry::query()->where('client_id', $request->client()->id)->where('root_id', $entryId)
            ->orderByDesc('version')->first();
        abort_if(! $entry, 404, 'Fee entry not found');

        return $entry;
    }

    /** GET /data-feeder/fees: entries overlapping the period, current versions only */
    public function index(ClientScopedRequest $request): JsonResponse
    {
        $data = $request->validate([
            'market' => ['nullable', Rule::in([...array_keys(config('data_feeder.markets')), 'ALL'])],
            'category' => ['nullable', Rule::in(array_keys(config('data_feeder.fee_categories')))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['active', 'void', 'all'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'pageSize' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $status = $data['status'] ?? 'active';
        $q = AmazonFeeEntry::query()->with('creator')->where('client_id', $request->client()->id)
            ->when($status === 'all', fn ($q) => $q->whereIn('status', ['active', 'void']), fn ($q) => $q->where('status', $status))
            ->when(($data['market'] ?? 'ALL') !== 'ALL', fn ($q) => $q->where('market', $data['market']))
            ->when($data['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('period_end', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('period_start', '<=', $d));

        $totals = (clone $q)->toBase()->where('status', 'active')->groupBy('currency')->selectRaw('currency, SUM(amount) AS total, COUNT(*) AS n')->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'total' => round((float) $r->total, 2), 'count' => (int) $r->n])->values()->all();
        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['pageSize'] ?? 50);
        $total = (clone $q)->count();

        return response()->json([
            'items' => $q->orderByDesc('period_start')->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($e) => FeeService::entry($e))->all(),
            'total' => $total,
            'page' => $page,
            'pageSize' => $size,
            'totals' => $totals,
        ]);
    }

    /** POST /data-feeder/fees → AmazonFeeEntry (201); 409 on an unconfirmed duplicate */
    public function store(SaveFeeRequest $request): JsonResponse
    {
        $entry = $this->fees->create($request->client(), $request->user(), $request->fee());

        return response()->json(FeeService::entry($entry->load('creator')), 201);
    }

    /** PUT /data-feeder/fees/:entryId → new version (reason required) */
    public function update(SaveFeeRequest $request, string $entryId): JsonResponse
    {
        $next = $this->fees->correct($request->client(), $request->user(), $this->current($request, $entryId), $request->fee());

        return response()->json(FeeService::entry($next->load('creator')));
    }

    /** POST /data-feeder/fees/:entryId/void { reason } */
    public function void(ClientScopedRequest $request, string $entryId): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
        $entry = $this->fees->void($request->client(), $request->user(), $this->current($request, $entryId), $reason);

        return response()->json(FeeService::entry($entry->load('creator')));
    }

    /** GET /data-feeder/fees/:entryId: all versions and the audit trail */
    public function show(ClientScopedRequest $request, string $entryId): JsonResponse
    {
        $current = $this->current($request, $entryId);
        $versions = AmazonFeeEntry::query()->with('creator')->where('root_id', $current->root_id)->orderByDesc('version')->get();

        return response()->json([
            'entryId' => (string) $current->root_id,
            'versions' => $versions->map(fn ($e) => FeeService::entry($e))->all(),
            'audit' => $this->audit->trail($request->client()->id, 'fee', [$current->root_id]),
        ]);
    }
}
