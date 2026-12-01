<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Services\MoneyBack\MoneyBackService;
use App\Services\MoneyBack\ReportParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

/**
 * Money Back › Returns and Money Back › Lost & Damaged (Sellerboard report imports and case
 * tracking). {type} is "returns" or "lost-damaged".
 */
class MoneyBackController extends Controller
{
    public function __construct(private readonly MoneyBackService $service) {}

    private static function type(string $type): string
    {
        return $type === 'returns' ? ReportParser::RETURNS : ReportParser::LOST_DAMAGED;
    }

    private static function market(ClientScopedRequest $request): string
    {
        $m = strtoupper((string) $request->query('marketplace', 'ALL'));

        return in_array($m, $request->marketplaceCodesOfClient(), true) ? $m : 'ALL';
    }

    /** GET /money-back/{type}/summary */
    public function summary(ClientScopedRequest $request, string $type): JsonResponse
    {
        return response()->json($this->service->summary($request->client(), self::type($type), self::market($request)));
    }

    /** GET /money-back/{type}/items */
    public function items(ClientScopedRequest $request, string $type): JsonResponse
    {
        $f = $request->validate([
            'view' => ['nullable', Rule::in(['open', 'claimable', 'waiting', 'closed', 'lapsed', 'all'])],
            'caseStatus' => ['nullable', Rule::in(MoneyBackService::CASE_STATUSES)],
            'unmatched' => ['nullable', 'boolean'],
            'asin' => ['nullable', 'string', 'size:10'],
            'search' => ['nullable', 'string', 'max:120'],
            'disposition' => ['nullable', Rule::in([...MoneyBackService::DISPOSITIONS, 'none'])],
            'sort' => ['nullable', Rule::in(['order', 'order_date', 'value', 'date', 'oldest', 'updated'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->service->items($request->client(), self::type($type), self::market($request), $f));
    }

    /** GET /money-back/{type}/imports */
    public function imports(ClientScopedRequest $request, string $type): JsonResponse
    {
        return response()->json(['items' => $this->service->imports($request->client(), self::type($type))]);
    }

    /** POST /money-back/{type}/imports (multipart: file, marketplace, dryRun) */
    public function import(ClientScopedRequest $request, string $type): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.intdiv(config('data_feeder.limits.max_file_bytes'), 1024)],
            'marketplace' => ['nullable', 'string', 'size:2'],
            'dryRun' => ['nullable', 'boolean'],
        ]);
        $client = $request->client();
        $codes = $client->marketplaceCodes();
        $market = strtoupper((string) ($data['marketplace'] ?? ''));
        if (! in_array($market, $codes, true)) {
            $market = in_array('US', $codes, true) ? 'US' : ($codes[0] ?? 'US');
        }
        $result = $this->service->import($client, self::type($type), $request->file('file'), $market, (bool) ($data['dryRun'] ?? false), $request->user());

        return response()->json($result, $result['dryRun'] ? 200 : 201);
    }

    /** POST /money-back/items/bulk { ids[], caseStatus, caseId?, comments? } → { updated } */
    public function bulk(ClientScopedRequest $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
            'caseStatus' => ['required', Rule::in(MoneyBackService::CASE_STATUSES)],
            'caseId' => ['nullable', 'string', 'max:60'],
            'disposition' => ['nullable', Rule::in(MoneyBackService::DISPOSITIONS)],
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json([
            'updated' => $this->service->bulkUpdate($request->client(), array_values(array_unique($data['ids'])), $data, $request->user()),
        ]);
    }

    /** PATCH /money-back/items/{id} */
    public function update(ClientScopedRequest $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'caseStatus' => ['sometimes', Rule::in(MoneyBackService::CASE_STATUSES)],
            'caseId' => ['sometimes', 'nullable', 'string', 'max:60'],
            'disposition' => ['sometimes', 'nullable', Rule::in(MoneyBackService::DISPOSITIONS)],
            'reimbursedAmount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'comments' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'productAsin' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{10}$/'],
        ]);

        return response()->json($this->service->update($request->client(), $id, $data, $request->user()));
    }
}
