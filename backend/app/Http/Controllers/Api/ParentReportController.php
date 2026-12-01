<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Services\Sellerboard\ParentReportService;
use Illuminate\Http\JsonResponse;

/**
 * The 10-day report's inputs: Sellerboard "Products, group by parent" imports and the client's
 * active parent list (client-scoped: ?client=…).
 */
class ParentReportController extends Controller
{
    public function __construct(private readonly ParentReportService $service) {}

    /** GET /data-feeder/sellerboard-parents → { items: SellerboardParentImport[] } */
    public function imports(ClientScopedRequest $request): JsonResponse
    {
        return response()->json(['items' => $this->service->imports($request->client())]);
    }

    /** POST /data-feeder/sellerboard-parents (multipart: file, marketplace, periodStart?, periodEnd?, dryRun?) */
    public function import(ClientScopedRequest $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.intdiv(config('data_feeder.limits.max_file_bytes'), 1024)],
            'marketplace' => ['required', 'string', 'size:2'],
            'periodStart' => ['nullable', 'date_format:Y-m-d', 'required_with:periodEnd'],
            'periodEnd' => ['nullable', 'date_format:Y-m-d', 'required_with:periodStart', 'after_or_equal:periodStart'],
            'dryRun' => ['nullable', 'boolean'],
        ]);
        $client = $request->client();
        $market = strtoupper($data['marketplace']);
        abort_unless(in_array($market, $client->marketplaceCodes(), true), 422, 'This client does not sell in that marketplace.');
        $period = isset($data['periodStart'], $data['periodEnd']) ? [$data['periodStart'], $data['periodEnd']] : null;
        $dryRun = filter_var($data['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $result = $this->service->import($client, $request->file('file'), $market, $period, $dryRun, $request->user());

        return response()->json($result, $dryRun ? 200 : 201);
    }

    /** GET /report-parents → { items: { asin, title, children }[] } */
    public function parents(ClientScopedRequest $request): JsonResponse
    {
        return response()->json(['items' => $this->service->activeParents($request->client())]);
    }

    /** PUT /report-parents { items: { asin, title? }[] } replaces the active parent list */
    public function saveParents(ClientScopedRequest $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:500'],
            'items.*.asin' => ['required', 'string', 'regex:/^[A-Za-z0-9]{10}$/'],
            'items.*.title' => ['nullable', 'string', 'max:500'],
        ], ['items.*.asin.regex' => 'An ASIN is 10 letters or digits.']);

        return response()->json(['items' => $this->service->saveActiveParents($request->client(), $data['items'], $request->user())]);
    }
}
