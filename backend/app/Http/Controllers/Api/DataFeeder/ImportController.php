<?php

namespace App\Http\Controllers\Api\DataFeeder;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Http\Requests\PreviewImportRequest;
use App\Http\Requests\UploadImportRequest;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Services\DataFeeder\ImportService;
use App\Support\CsvWriter;
use App\Support\Import\ValueParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class ImportController extends Controller
{
    public function __construct(private readonly ImportService $imports) {}

    /** The batch, looked up inside the requested client only (another tenant's id is "not found") */
    private function batch(ClientScopedRequest $request, string $id): ImportBatch
    {
        $batch = ImportBatch::query()->with(['client', 'uploader', 'committer'])
            ->where('client_id', $request->client()->id)->whereKey($id)->first();
        abort_if(! $batch, 404, 'Import not found');

        return $batch;
    }

    /** GET /data-feeder/imports: import history */
    public function index(ClientScopedRequest $request): JsonResponse
    {
        $data = $request->validate([
            'importType' => ['nullable', Rule::in(array_keys(config('data_feeder.types')))],
            'status' => ['nullable', Rule::in(['uploaded', 'preview_ready', 'committed', 'failed'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'pageSize' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['pageSize'] ?? 25);
        $q = ImportBatch::query()->with(['client', 'uploader', 'committer'])->where('client_id', $request->client()->id)
            ->when($data['importType'] ?? null, fn ($q, $t) => $q->where('import_type', $t))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s));
        $total = (clone $q)->count();

        return response()->json([
            'items' => $q->orderByDesc('id')->forPage($page, $size)->get()->map(fn ($b) => $this->imports->summary($b))->all(),
            'total' => $total,
            'page' => $page,
            'pageSize' => $size,
        ]);
    }

    /** POST /data-feeder/imports (multipart) → ImportBatchDetail (201) */
    public function store(UploadImportRequest $request): JsonResponse
    {
        $batch = $this->imports->upload($request->client(), $request->user(), $request->validated('importType'), $request->validated('source'), $request->file('file'), $request->options());

        return response()->json($this->imports->detail($batch->load(['client', 'uploader', 'committer'])), 201);
    }

    public function show(ClientScopedRequest $request, string $id): JsonResponse
    {
        return response()->json($this->imports->detail($this->batch($request, $id)));
    }

    /** POST /data-feeder/imports/:id/preview: apply mapping and options, validate every row */
    public function preview(PreviewImportRequest $request, string $id): JsonResponse
    {
        $batch = $this->imports->preview($this->batch($request, $id), $request->user(), $request->options());

        return response()->json($this->imports->detail($batch->load(['client', 'uploader', 'committer'])));
    }

    /** POST /data-feeder/imports/:id/confirm { previewHash } */
    public function confirm(ClientScopedRequest $request, string $id): JsonResponse
    {
        $hash = $request->validate(['previewHash' => ['required', 'string', 'size:64']])['previewHash'];
        $batch = $this->imports->confirm($this->batch($request, $id), $request->user(), $hash);
        abort_if($batch->status === 'failed', 500, $batch->error_summary ?? 'The import failed.');

        return response()->json($this->imports->detail($batch->load(['client', 'uploader', 'committer'])));
    }

    /** POST /data-feeder/imports/:id/retry */
    public function retry(ClientScopedRequest $request, string $id): JsonResponse
    {
        $batch = $this->imports->retry($this->batch($request, $id), $request->user());

        return response()->json($this->imports->detail($batch->load(['client', 'uploader', 'committer'])));
    }

    /** GET /data-feeder/imports/:id/rows?status=… : row outcomes, paginated */
    public function rows(ClientScopedRequest $request, string $id): JsonResponse
    {
        $batch = $this->batch($request, $id);
        $data = $request->validate([
            'status' => ['nullable', 'string', 'regex:/^(valid|invalid|duplicate|identical|conflict|imported|replaced)(,(valid|invalid|duplicate|identical|conflict|imported|replaced))*$/'],
            'page' => ['nullable', 'integer', 'min:1'],
            'pageSize' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['pageSize'] ?? 50);
        $q = ImportRow::query()->where('import_batch_id', $batch->id)
            ->when($data['status'] ?? null, fn ($q, $s) => $q->whereIn('status', explode(',', $s)));
        $total = (clone $q)->count();

        return response()->json([
            'items' => $q->orderBy('row_number')->forPage($page, $size)->get()->map(fn (ImportRow $r) => [
                'rowNumber' => $r->row_number,
                'status' => $r->status,
                'values' => $r->values,
                'sourceValues' => $r->source_values ?? (object) [],
                'errors' => $r->errors ?? [],
                'warnings' => $r->warnings ?? [],
            ])->all(),
            'total' => $total,
            'page' => $page,
            'pageSize' => $size,
        ]);
    }

    /** GET /data-feeder/imports/:id/errors.csv: rejected and conflicting rows with reasons */
    public function errors(ClientScopedRequest $request, string $id): Response
    {
        $batch = $this->batch($request, $id);
        $columns = array_values(array_unique(array_map(fn ($i) => $batch->columns[$i] ?? '', array_values($batch->mapping ?? []))));
        $rows = ImportRow::query()->where('import_batch_id', $batch->id)->whereIn('status', ['invalid', 'duplicate', 'conflict'])->orderBy('row_number')->cursor()
            ->map(fn (ImportRow $r) => [$r->row_number, $r->status, implode('; ', $r->errors ?? []), ...array_map(fn ($c) => $r->source_values[$c] ?? '', $columns)]);

        return response(CsvWriter::build(['Row', 'Status', 'Problems', ...$columns], $rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="import-'.$batch->id.'-errors.csv"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** GET /data-feeder/imports/:id/file: the original upload (private storage) */
    public function file(ClientScopedRequest $request, string $id): Response
    {
        $batch = $this->batch($request, $id);
        abort_if(! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path), 410, 'The original file is no longer kept.');
        $name = preg_replace('/[^A-Za-z0-9._ -]+/', '_', $batch->original_filename) ?: 'import.'.$batch->file_format;

        return Storage::disk('local')->download($batch->stored_path, $name, [
            'Content-Type' => $batch->file_format === 'csv' ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** GET /data-feeder/meta: types, sources, fields, markets, fee categories, limits */
    public function meta(): JsonResponse
    {
        $types = config('data_feeder.types');

        return response()->json([
            'types' => array_map(fn ($key, $t) => [
                'key' => $key,
                'label' => $t['label'],
                'fields' => array_map(fn ($f, $d) => ['key' => $f, 'label' => $d['label'], 'type' => $d['type'], 'required' => $d['required']], array_keys($t['fields']), $t['fields']),
            ], array_keys($types), $types),
            'sources' => array_map(fn ($key, $s) => ['key' => $key, 'label' => $s['label'], 'types' => $s['types'], 'note' => $s['note']], array_keys(config('data_feeder.sources')), config('data_feeder.sources')),
            'markets' => array_map(fn ($code, $cur) => ['code' => $code, 'currency' => $cur], array_keys(config('data_feeder.markets')), config('data_feeder.markets')),
            'currencies' => ValueParser::CURRENCIES,
            'feeCategories' => array_map(fn ($key, $c) => ['key' => $key, 'label' => $c['label'], 'markets' => $c['markets'], 'coveredByAsinFacts' => $c['fact_column'] !== null], array_keys(config('data_feeder.fee_categories')), config('data_feeder.fee_categories')),
            'limits' => ['maxFileBytes' => config('data_feeder.limits.max_file_bytes'), 'maxRows' => config('data_feeder.limits.max_rows')],
        ]);
    }
}
