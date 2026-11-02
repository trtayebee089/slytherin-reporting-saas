<?php

namespace App\Services\DataFeeder;

use App\Models\Client;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\User;
use App\Support\Import\FormulaValue;
use App\Support\Import\SheetReader;
use App\Support\Import\UploadInspector;
use App\Support\Import\ValueParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Two-stage import: upload + preview (nothing reportable changes), then explicit confirmation.
 *
 * Row outcomes: valid (will import), invalid (rejected with reasons), duplicate (same natural key
 * earlier in the file), identical (already stored with the same values: skipped, so replays are
 * idempotent), conflict (already stored with different values: never overwritten), imported.
 */
class ImportService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CostService $costs,
        private readonly CatalogService $catalog,
    ) {}

    /* ───────────── Upload & inspection ───────────── */

    public function upload(Client $client, User $user, string $type, string $source, UploadedFile $file, array $options): ImportBatch
    {
        $format = UploadInspector::inspect($file);
        $hash = hash_file('sha256', $file->getRealPath());

        $replay = ImportBatch::query()
            ->where('client_id', $client->id)->where('import_type', $type)
            ->where('file_hash', $hash)->where('status', 'committed')->first();
        if ($replay) {
            throw new HttpException(409, "This file was already imported (import #{$replay->id}). Nothing new to import.");
        }

        $path = Storage::disk('local')->putFileAs("imports/{$client->id}", $file, Str::uuid()->toString().'.'.$format);

        $batch = ImportBatch::create([
            'client_id' => $client->id,
            'uploaded_by' => $user->id,
            'import_type' => $type,
            'source' => $source,
            'status' => 'uploaded',
            'original_filename' => UploadInspector::safeName($file->getClientOriginalName()),
            'stored_path' => $path,
            'file_hash' => $hash,
            'file_size' => $file->getSize(),
            'file_format' => $format,
            'market' => $options['market'] ?? null,
            'currency' => $options['currency'] ?? null,
            'period_start' => $options['periodStart'] ?? null,
            'period_end' => $options['periodEnd'] ?? null,
            'date_format' => $options['dateFormat'] ?? 'auto',
        ]);

        try {
            $this->inspect($batch, $options['sheet'] ?? null, null);
        } catch (InvalidArgumentException $e) {
            $batch->forceFill(['status' => 'failed', 'error_summary' => $e->getMessage()])->save();
        }
        $this->audit->log($client->id, $user, 'import.uploaded', 'import_batch', $batch->id, null, null, ['filename' => $batch->original_filename, 'type' => $type, 'source' => $source]);

        return $batch->refresh();
    }

    private function reader(ImportBatch $batch): SheetReader
    {
        if (! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path)) {
            throw new InvalidArgumentException('The uploaded file is no longer available. Upload it again.');
        }

        return new SheetReader(Storage::disk('local')->path($batch->stored_path), $batch->file_format);
    }

    /** Detect sheet, header row and columns, and propose a mapping */
    public function inspect(ImportBatch $batch, ?string $sheet, ?int $headerRow): void
    {
        $limits = config('data_feeder.limits');
        $reader = $this->reader($batch);
        $sheets = $reader->sheets();
        if ($sheet !== null && $batch->file_format === 'xlsx' && ! in_array($sheet, $sheets, true)) {
            throw new InvalidArgumentException("The workbook has no sheet named \"$sheet\".");
        }
        $sheet ??= $sheets[0] ?? null;

        $scan = [];
        foreach ($reader->rows($sheet, $limits['max_columns']) as $n => $cells) {
            $scan[$n] = $cells;
            if ($n >= $limits['header_scan_rows'] + $limits['sample_rows']) {
                break;
            }
        }
        if (! $scan) {
            throw new InvalidArgumentException('The sheet is empty.');
        }

        $headerRow ??= $this->detectHeader($batch, $scan);
        $header = $scan[$headerRow] ?? null;
        if ($header === null) {
            throw new InvalidArgumentException("Row $headerRow does not exist.");
        }
        $columns = array_map(fn ($v) => SheetReader::display($v), $header);
        $samples = [];
        foreach ($scan as $n => $cells) {
            if ($n > $headerRow && ! $this->isBlank($cells) && ! $this->isHeaderRepeat($cells, $columns) && count($samples) < $limits['sample_rows']) {
                $samples[] = ['row' => $n, 'cells' => array_map(fn ($v) => SheetReader::display($v), $cells)];
            }
        }

        $batch->forceFill([
            'sheets' => $sheets,
            'sheet_name' => $sheet,
            'header_row' => $headerRow,
            'columns' => $columns,
            'mapping' => $this->autoMap($batch->import_type, $columns),
            'mapping_version' => $batch->mapping_version + 1,
            'sample_rows' => $samples,
            'status' => 'uploaded',
            'preview_hash' => null,
            'error_summary' => null,
        ])->save();
    }

    private function isBlank(array $cells): bool
    {
        foreach ($cells as $c) {
            if (! ValueParser::isEmpty($c)) {
                return false;
            }
        }

        return true;
    }

    private function isHeaderRepeat(array $cells, array $columns): bool
    {
        $a = array_map(fn ($v) => ValueParser::headerKey(SheetReader::display($v)), $cells);
        $b = array_map(fn ($v) => ValueParser::headerKey($v), $columns);

        return array_filter($a) && $a === array_slice($b, 0, count($a));
    }

    /** First row (within the scan window) that contains the source's markers and the most known headers */
    private function detectHeader(ImportBatch $batch, array $scan): int
    {
        $aliases = $this->aliasIndex($batch->import_type);
        $markers = array_map(fn ($m) => ValueParser::headerKey($m), config("data_feeder.sources.{$batch->source}.header_markers", []));
        $best = null;
        $bestScore = 0;
        foreach ($scan as $n => $cells) {
            if ($n > config('data_feeder.limits.header_scan_rows')) {
                break;
            }
            $keys = array_map(fn ($v) => ValueParser::headerKey(SheetReader::display($v)), $cells);
            if ($markers && array_diff($markers, $keys)) {
                continue;
            }
            $score = count(array_filter($keys, fn ($k) => $k !== '' && isset($aliases[$k])));
            if ($score > $bestScore) {
                [$best, $bestScore] = [$n, $score];
            }
        }
        if ($best !== null && $bestScore >= 2) {
            return $best;
        }
        foreach ($scan as $n => $cells) {
            if (! $this->isBlank($cells)) {
                return $n;
            }
        }

        return array_key_first($scan);
    }

    /** @return array<string, list<string>> normalized alias => fields */
    private function aliasIndex(string $type): array
    {
        $index = [];
        foreach (config("data_feeder.types.$type.fields") as $field => $def) {
            foreach ([...$def['aliases'], $field, $def['label']] as $alias) {
                $index[ValueParser::headerKey($alias)][] = $field;
            }
        }

        return array_map(fn ($f) => array_values(array_unique($f)), $index);
    }

    /** @return array<string, int> field => column index; ambiguous fields are left unmapped */
    private function autoMap(string $type, array $columns): array
    {
        $aliases = $this->aliasIndex($type);
        $candidates = [];
        foreach ($columns as $i => $header) {
            foreach ($aliases[ValueParser::headerKey($header)] ?? [] as $field) {
                $candidates[$field][] = $i;
            }
        }
        $mapping = [];
        $used = [];
        foreach ($candidates as $field => $indexes) {
            $indexes = array_values(array_unique($indexes));
            if (count($indexes) === 1 && ! isset($used[$indexes[0]])) {
                $mapping[$field] = $indexes[0];
                $used[$indexes[0]] = true;
            }
        }

        return $mapping;
    }

    /* ───────────── Preview (validation) ───────────── */

    /** Apply user choices, validate every row and store the outcomes. Nothing reportable changes. */
    public function preview(ImportBatch $batch, User $user, array $input): ImportBatch
    {
        if (! in_array($batch->status, ['uploaded', 'preview_ready'], true)) {
            throw new HttpException(409, "Import #{$batch->id} is {$batch->status} and cannot be previewed.");
        }

        foreach (['market' => 'market', 'currency' => 'currency', 'periodStart' => 'period_start', 'periodEnd' => 'period_end', 'dateFormat' => 'date_format'] as $in => $col) {
            if (array_key_exists($in, $input)) {
                $batch->{$col} = $input[$in];
            }
        }
        if (array_key_exists('sheet', $input) || array_key_exists('headerRow', $input)) {
            $sheet = $input['sheet'] ?? $batch->sheet_name;
            $header = $input['headerRow'] ?? (($sheet !== $batch->sheet_name) ? null : $batch->header_row);
            if ($sheet !== $batch->sheet_name || $header !== $batch->header_row) {
                $batch->save();
                $this->inspect($batch, $sheet, $header);
            }
        }
        if (array_key_exists('mapping', $input)) {
            // A partial patch: field => column index, or null to unmap that field
            $mapping = $batch->mapping ?? [];
            foreach ($input['mapping'] as $field => $index) {
                if ($index === null || $index === '') {
                    unset($mapping[$field]);
                } else {
                    $mapping[$field] = (int) $index;
                }
            }
            if ($mapping !== $batch->mapping) {
                $batch->mapping = $mapping;
                $batch->mapping_version++;
            }
        }
        $this->assertMappingUsable($batch);
        $batch->save();

        $result = $this->validateRows($batch);

        DB::transaction(function () use ($batch, $result) {
            ImportRow::query()->where('import_batch_id', $batch->id)->delete();
            foreach (array_chunk($result['rows'], 500) as $chunk) {
                ImportRow::query()->insert(array_map(fn ($r) => [
                    'import_batch_id' => $batch->id,
                    'row_number' => $r['row'],
                    'status' => $r['status'],
                    'natural_key' => $r['key'],
                    'values' => $r['values'] ? json_encode($r['values']) : null,
                    'source_values' => json_encode($r['source']),
                    'errors' => $r['errors'] ? json_encode($r['errors']) : null,
                    'warnings' => $r['warnings'] ? json_encode($r['warnings']) : null,
                ], $chunk));
            }
            $counts = array_count_values(array_column($result['rows'], 'status'));
            $batch->forceFill([
                'status' => 'preview_ready',
                'rows_total' => count($result['rows']),
                'rows_valid' => $counts['valid'] ?? 0,
                'rows_rejected' => ($counts['invalid'] ?? 0) + ($counts['duplicate'] ?? 0),
                'rows_identical' => $counts['identical'] ?? 0,
                'rows_conflict' => $counts['conflict'] ?? 0,
                'rows_imported' => 0,
                'error_summary' => $result['summary'],
                'previewed_at' => now(),
                'preview_hash' => $this->previewHash($batch),
            ])->save();
        });
        $this->audit->log($batch->client_id, $user, 'import.previewed', 'import_batch', $batch->id, null, $this->counts($batch), ['mappingVersion' => $batch->mapping_version]);

        return $batch->refresh();
    }

    public function previewHash(ImportBatch $batch): string
    {
        return hash('sha256', json_encode([
            $batch->file_hash, $batch->sheet_name, $batch->header_row, $batch->mapping, $batch->mapping_version,
            $batch->market, $batch->currency, $batch->period_start?->toDateString(), $batch->period_end?->toDateString(), $batch->date_format,
        ]));
    }

    private function assertMappingUsable(ImportBatch $batch): void
    {
        $fields = config("data_feeder.types.{$batch->import_type}.fields");
        $columns = $batch->columns ?? [];
        $errors = [];
        $seen = [];
        foreach ($batch->mapping ?? [] as $field => $index) {
            if (! isset($fields[$field])) {
                $errors["mapping.$field"] = "Unknown field \"$field\".";
            } elseif (! array_key_exists($index, $columns)) {
                $errors["mapping.$field"] = 'Column '.($index + 1).' does not exist.';
            } elseif (isset($seen[$index])) {
                $errors["mapping.$field"] = "Column \"{$columns[$index]}\" is already mapped to {$seen[$index]}.";
            }
            $seen[$index] = $field;
        }
        foreach ($fields as $field => $def) {
            if ($def['required'] && ! isset($batch->mapping[$field])) {
                $errors["mapping.$field"] = "Map a column to the required field \"{$def['label']}\".";
            }
        }
        $markets = config('data_feeder.markets');
        switch ($batch->import_type) {
            case 'marketplace_daily_metrics':
                if (! $batch->market || ! isset($markets[$batch->market])) {
                    $errors['market'] = 'Choose the marketplace this file covers.';
                }
                break;
            case 'marketplace_period_metrics':
                if (! isset($batch->mapping['market']) && ! $batch->market) {
                    $errors['market'] = 'Map a marketplace column or choose the marketplace.';
                }
                if ((! isset($batch->mapping['period_start']) || ! isset($batch->mapping['period_end'])) && (! $batch->period_start || ! $batch->period_end)) {
                    $errors['periodStart'] = 'Map the period columns or enter the period start and end.';
                }
                if ($batch->period_start && $batch->period_end && $batch->period_start->gt($batch->period_end)) {
                    $errors['periodEnd'] = 'The period ends before it starts.';
                }
                break;
            case 'product_costs':
                if (! isset($batch->mapping['asin']) && ! isset($batch->mapping['sku'])) {
                    $errors['mapping.asin'] = 'Map an ASIN or SKU column to identify products.';
                }
                break;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array{rows: list<array>, summary: ?string}
     */
    private function validateRows(ImportBatch $batch): array
    {
        $limits = config('data_feeder.limits');
        $fields = config("data_feeder.types.{$batch->import_type}.fields");
        $columns = $batch->columns;
        $rows = [];
        $seenKeys = [];
        $skipped = 0;

        foreach ($this->reader($batch)->rows($batch->sheet_name, $limits['max_columns']) as $n => $cells) {
            if ($n <= $batch->header_row) {
                continue;
            }
            if ($this->isBlank($cells) || $this->isHeaderRepeat($cells, $columns)) {
                $skipped++;

                continue;
            }
            if (count($rows) >= $limits['max_rows']) {
                throw ValidationException::withMessages(['file' => "The file has more than {$limits['max_rows']} data rows. Split it into smaller files."]);
            }

            $source = [];
            $parsed = [];
            $errors = [];
            foreach ($batch->mapping as $field => $index) {
                $cell = $cells[$index] ?? null;
                $source[$columns[$index]] = SheetReader::display($cell);
                if ($cell instanceof FormulaValue) {
                    $errors[] = "{$fields[$field]['label']}: the cell holds a formula; export values only";

                    continue;
                }
                if (ValueParser::isEmpty($cell)) {
                    if ($fields[$field]['required']) {
                        $errors[] = "{$fields[$field]['label']}: missing";
                    }
                    $parsed[$field] = null;

                    continue;
                }
                try {
                    $parsed[$field] = $this->parse($fields[$field]['type'], $cell, $batch->date_format);
                } catch (InvalidArgumentException $e) {
                    $errors[] = "{$fields[$field]['label']}: {$e->getMessage()}";
                }
            }

            $warnings = [];
            $record = null;
            $key = null;
            if (! $errors) {
                try {
                    [$key, $record, $warnings] = $this->buildRecord($batch, $parsed);
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            }

            $status = $errors ? 'invalid' : 'valid';
            if (! $errors && isset($seenKeys[$key])) {
                $status = 'duplicate';
                $errors[] = "Same {$this->keyLabel($batch)} as row {$seenKeys[$key]}";
            } elseif (! $errors) {
                $seenKeys[$key] = $n;
            }
            $rows[] = ['row' => $n, 'status' => $status, 'key' => $key, 'values' => $record, 'source' => $source, 'errors' => $errors, 'warnings' => $warnings];
        }

        if (! $rows) {
            return ['rows' => [], 'summary' => 'No data rows found below the header row.'];
        }

        $this->classifyAgainstStored($batch, $rows);

        $invalid = array_filter($rows, fn ($r) => in_array($r['status'], ['invalid', 'duplicate'], true));
        $messages = array_count_values(array_merge(...array_map(fn ($r) => array_map(fn ($e) => preg_replace('/"[^"]*"/', '"…"', $e), $r['errors']), $invalid ?: [['errors' => []]])));
        arsort($messages);
        $summary = $invalid
            ? implode('; ', array_map(fn ($m, $c) => "$m ($c row".($c === 1 ? '' : 's').')', array_keys(array_slice($messages, 0, 5, true)), array_slice($messages, 0, 5, true)))
            : null;
        if ($skipped) {
            $summary = trim(($summary ? "$summary. " : '')."$skipped blank or repeated header rows skipped.");
        }

        return ['rows' => $rows, 'summary' => $summary];
    }

    private function keyLabel(ImportBatch $batch): string
    {
        return match ($batch->import_type) {
            'marketplace_daily_metrics' => 'marketplace and date',
            'marketplace_period_metrics' => 'marketplace and period',
            'products' => 'ASIN and marketplace',
            default => 'product, marketplace and effective date',
        };
    }

    private function parse(string $type, mixed $cell, string $dateFormat): mixed
    {
        return match ($type) {
            'money' => ValueParser::money($cell),
            'integer' => ValueParser::integer($cell),
            'date' => ValueParser::date($cell, $dateFormat),
            'currency' => ValueParser::currency($cell),
            'market' => ValueParser::market($cell),
            'dashboard_marketplace' => ValueParser::dashboardMarketplace($cell),
            'asin' => ValueParser::asin($cell),
            'url' => ValueParser::url($cell),
            default => ValueParser::text($cell),
        };
    }

    /**
     * Canonical record + natural key for one parsed row.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: list<string>}
     */
    private function buildRecord(ImportBatch $batch, array $v): array
    {
        $markets = config('data_feeder.markets');
        $warnings = [];
        switch ($batch->import_type) {
            case 'marketplace_daily_metrics':
                if (($v['end_date'] ?? null) !== null && $v['end_date'] !== $v['start_date']) {
                    throw new InvalidArgumentException('Start and end dates differ; this import expects one row per day');
                }
                foreach (['units', 'ppc_orders', 'ppc_units', 'ppc_impressions', 'ppc_clicks', 'orders', 'sessions', 'refund_units'] as $count) {
                    if (($v[$count] ?? 0) < 0) {
                        throw new InvalidArgumentException(config("data_feeder.types.marketplace_daily_metrics.fields.$count.label").' cannot be negative');
                    }
                }
                $currency = $batch->currency ?: $markets[$batch->market];
                $record = ['market' => $batch->market, 'currency' => $currency, 'date' => $v['start_date']];
                foreach (config('data_feeder.types.marketplace_daily_metrics.fields') as $field => $_) {
                    if (! in_array($field, ['start_date', 'end_date'], true)) {
                        $record[$field] = $v[$field] ?? null;
                    }
                }

                return ["{$batch->market}|{$v['start_date']}", $record, $warnings];

            case 'marketplace_period_metrics':
                $market = $v['market'] ?? $batch->market;
                if (! $market) {
                    throw new InvalidArgumentException('Marketplace: missing');
                }
                $currency = $v['currency'] ?? ($batch->currency ?: $markets[$market]);
                if ($currency !== $markets[$market]) {
                    $warnings[] = "Amounts are in $currency, not {$markets[$market]} (the local currency); stored as given, no conversion";
                }
                $start = $v['period_start'] ?? $batch->period_start?->toDateString();
                $end = $v['period_end'] ?? $batch->period_end?->toDateString();
                if (! $start || ! $end) {
                    throw new InvalidArgumentException('Period: start and end are required');
                }
                if ($start > $end) {
                    throw new InvalidArgumentException('Period: ends before it starts');
                }
                $record = ['market' => $market, 'currency' => $currency, 'period_start' => $start, 'period_end' => $end];
                foreach (['sales', 'units', 'advertising_cost', 'net_profit', 'orders', 'refunds', 'amazon_fees', 'cost_of_goods'] as $f) {
                    $record[$f] = $v[$f] ?? null;
                }

                return ["$market|$start|$end", $record, $warnings];

            case 'products':
                $client = $batch->client;
                // A marketplace column wins; else the marketplace chosen for the whole file; else all of the client's
                $marketplace = $v['marketplace'] ?? $batch->market;
                if ($marketplace && ! in_array($marketplace, $client->marketplaceCodes(), true)) {
                    throw new InvalidArgumentException("Marketplace: {$client->name} does not sell in $marketplace");
                }
                $mps = $marketplace ? [$marketplace] : $client->marketplaceCodes();
                if (($v['price'] ?? null) !== null && ! $marketplace && count($mps) > 1) {
                    throw new InvalidArgumentException('Price: prices are in local currency, so a row with a price needs a marketplace');
                }
                if (($v['price'] ?? null) !== null && bccomp((string) $v['price'], '0', 4) < 0) {
                    throw new InvalidArgumentException('Price cannot be negative');
                }
                if (($v['parent_asin'] ?? null) !== null && $v['parent_asin'] === $v['asin']) {
                    throw new InvalidArgumentException('Parent ASIN: a product cannot be its own parent');
                }
                $record = ['asin' => $v['asin']];
                foreach ([...CatalogService::FIELDS, 'parent_title'] as $f) {
                    $record[$f] = $v[$f] ?? null;
                }
                $record['listings'] = array_fill_keys($mps, CatalogService::price($v['price'] ?? null));

                return [$v['asin'].'|'.implode(',', $mps), $record, $warnings];

            default: // product_costs
                $product = $this->product($batch->client_id, $v['asin'] ?? null, $v['sku'] ?? null);
                $marketplace = $v['marketplace'] ?? null;
                $currency = $v['currency'] ?? $batch->currency ?? CostService::requiredCurrency($marketplace);
                if ($currency !== CostService::requiredCurrency($marketplace)) {
                    throw new InvalidArgumentException($marketplace
                        ? "Currency: costs for $marketplace must be in ".CostService::requiredCurrency($marketplace)
                        : 'Currency: default costs (no marketplace) must be in USD');
                }
                if (bccomp((string) $v['unit_cost'], '0', 4) < 0) {
                    throw new InvalidArgumentException('Unit cost cannot be negative');
                }
                if (bccomp((string) $v['unit_cost'], '0', 4) === 0) {
                    $warnings[] = 'Unit cost is 0';
                }
                $record = [
                    'product_id' => $product->id, 'asin' => $product->asin, 'marketplace' => $marketplace, 'currency' => $currency,
                    'unit_cost' => $v['unit_cost'], 'supplier_cost' => $v['supplier_cost'] ?? null, 'effective_from' => $v['effective_from'],
                    'notes' => $v['notes'] ?? null, 'reference' => $v['reference'] ?? null,
                ];

                return [ProductCost::activeKey($product->id, $marketplace, $v['effective_from']), $record, $warnings];
        }
    }

    /** @var array<string, Product|null> */
    private array $productCache = [];

    private function product(int $clientId, ?string $asin, ?string $sku): Product
    {
        $cacheKey = "$clientId|$asin|$sku";
        if (! array_key_exists($cacheKey, $this->productCache)) {
            $q = Product::query()->where('client_id', $clientId)->where('is_parent', false);
            $this->productCache[$cacheKey] = $asin ? $q->where('asin', $asin)->first() : ($sku ? $q->where('sku', $sku)->first() : null);
        }
        $product = $this->productCache[$cacheKey];
        if (! $product) {
            throw new InvalidArgumentException($asin ? "ASIN $asin is not in this client's catalog" : ($sku ? "SKU \"$sku\" is not in this client's catalog" : 'ASIN or SKU: missing'));
        }

        return $product;
    }

    /** Mark valid rows that already exist as identical (skip) or conflict (never overwritten) */
    private function classifyAgainstStored(ImportBatch $batch, array &$rows): void
    {
        $valid = array_keys(array_filter($rows, fn ($r) => $r['status'] === 'valid'));
        foreach (array_chunk($valid, 500) as $chunk) {
            if ($batch->import_type === 'products') {
                $stored = $this->catalog->stored($batch->client_id, array_map(fn ($i) => $rows[$i]['values']['asin'], $chunk));
                foreach ($chunk as $i) {
                    $s = $stored[$rows[$i]['values']['asin']] ?? null;
                    $diff = CatalogService::differences($rows[$i]['values'], $s);
                    if ($diff) {
                        $rows[$i]['status'] = 'conflict';
                        $rows[$i]['errors'][] = 'Already in the catalog with different values ('.implode(', ', $diff).'); not overwritten (edit the product instead)';
                    } elseif ($s && ! CatalogService::missingListings($rows[$i]['values'], $s)) {
                        $rows[$i]['status'] = 'identical';
                    } elseif ($s) {
                        $rows[$i]['warnings'][] = 'Already in the catalog; adds the listing in '.implode(', ', CatalogService::missingListings($rows[$i]['values'], $s));
                    }
                }

                continue;
            }
            $existing = $this->existing($batch, array_map(fn ($i) => $rows[$i]['values'], $chunk));
            foreach ($chunk as $i) {
                $stored = $existing[$rows[$i]['key']] ?? null;
                if ($stored === null) {
                    continue;
                }
                $diff = $this->differences($batch, $rows[$i]['values'], $stored);
                $rows[$i]['status'] = $diff ? 'conflict' : 'identical';
                if ($diff) {
                    $rows[$i]['errors'][] = 'Already stored with different values ('.implode(', ', $diff).'); not overwritten';
                }
            }
        }
    }

    /**
     * Stored facts for these records, keyed like the natural key.
     *
     * @return array<string, array<string, mixed>>
     */
    private function existing(ImportBatch $batch, array $records, bool $lock = false): array
    {
        if (! $records) {
            return [];
        }
        $out = [];
        switch ($batch->import_type) {
            case 'marketplace_daily_metrics':
                $q = DB::table('marketplace_daily_metrics')->where('client_id', $batch->client_id)->where('source', $batch->source)
                    ->where('market', $records[0]['market'])->whereIn('date', array_column($records, 'date'));
                foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                    $out[$r->market.'|'.substr((string) $r->date, 0, 10)] = (array) $r;
                }
                break;
            case 'marketplace_period_metrics':
                $q = DB::table('marketplace_period_metrics')->where('client_id', $batch->client_id)->where('source', $batch->source)
                    ->whereIn('market', array_unique(array_column($records, 'market')))
                    ->whereIn('period_start', array_unique(array_column($records, 'period_start')));
                foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                    $out[$r->market.'|'.substr((string) $r->period_start, 0, 10).'|'.substr((string) $r->period_end, 0, 10)] = (array) $r;
                }
                break;
            default:
                $keys = array_map(fn ($r) => ProductCost::activeKey($r['product_id'], $r['marketplace'], $r['effective_from']), $records);
                $q = DB::table('product_costs')->whereIn('active_key', $keys);
                foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                    $out[$r->active_key] = (array) $r;
                }
        }

        return $out;
    }

    /** @return list<string> fields whose values differ */
    private function differences(ImportBatch $batch, array $record, array $stored): array
    {
        $fields = match ($batch->import_type) {
            'product_costs' => ['unit_cost', 'currency', 'supplier_cost'],
            default => array_diff(array_keys($record), ['market', 'date', 'period_start', 'period_end']),
        };
        $diff = [];
        foreach ($fields as $f) {
            $a = $record[$f] ?? null;
            $b = $stored[$f] ?? null;
            if ($a === null && $b === null) {
                continue;
            }
            if ($a === null || $b === null) {
                $diff[] = $f;
            } elseif (is_numeric($a) && is_numeric($b) ? bccomp((string) $a, (string) $b, 4) !== 0 : (string) $a !== (string) $b) {
                $diff[] = $f;
            }
        }

        return $diff;
    }

    /* ───────────── Confirm & retry ───────────── */

    public function confirm(ImportBatch $batch, User $user, string $previewHash): ImportBatch
    {
        if ($batch->status !== 'preview_ready') {
            throw new HttpException(409, "Import #{$batch->id} is {$batch->status}; only a validated preview can be confirmed.");
        }
        if (! hash_equals((string) $batch->preview_hash, $previewHash) || $this->previewHash($batch) !== $batch->preview_hash) {
            throw new HttpException(409, 'The preview is out of date. Validate the file again before confirming.');
        }

        try {
            DB::transaction(function () use ($batch, $user) {
                // Serialise confirmations of the same file for this client
                ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->first();
                $replay = ImportBatch::query()->where('client_id', $batch->client_id)->where('import_type', $batch->import_type)
                    ->where('file_hash', $batch->file_hash)->where('status', 'committed')->whereKeyNot($batch->id)->lockForUpdate()->exists();
                if ($replay) {
                    throw new HttpException(409, 'This file has already been imported by another import.');
                }

                $imported = 0;
                $identical = 0;
                $conflicts = 0;
                ImportRow::query()->where('import_batch_id', $batch->id)->where('status', 'valid')->orderBy('id')
                    ->chunkById(500, function ($chunk) use ($batch, $user, &$imported, &$identical, &$conflicts) {
                        $records = $chunk->map(fn ($r) => $r->values)->all();
                        // Re-check under lock: another import may have stored the same facts since preview
                        $existing = $batch->import_type === 'products' ? [] : $this->existing($batch, $records, true);
                        $insert = [];
                        foreach ($chunk as $row) {
                            if ($batch->import_type === 'products') {
                                // Row by row: an earlier row of this file may have added the same ASIN
                                $v = $row->values;
                                $stored = $this->catalog->stored($batch->client_id, [$v['asin']], true)[$v['asin']] ?? null;
                                $diff = CatalogService::differences($v, $stored);
                                if ($diff || ($stored && ! CatalogService::missingListings($v, $stored))) {
                                    $row->forceFill(['status' => $diff ? 'conflict' : 'identical', 'errors' => $diff ? ['In the catalog with different values ('.implode(', ', $diff).'); not overwritten'] : null])->save();
                                    $diff ? $conflicts++ : $identical++;

                                    continue;
                                }
                                try {
                                    $this->catalog->add($batch->client, $v, $user, 'import', $batch);
                                } catch (ValidationException $e) {
                                    $row->forceFill(['status' => 'conflict', 'errors' => array_merge(...array_values($e->errors()))])->save();
                                    $conflicts++;

                                    continue;
                                }
                                $row->forceFill(['status' => 'imported'])->save();
                                $imported++;

                                continue;
                            }
                            if (isset($existing[$row->natural_key])) {
                                $diff = $this->differences($batch, $row->values, $existing[$row->natural_key]);
                                $row->forceFill(['status' => $diff ? 'conflict' : 'identical', 'errors' => $diff ? ['Stored by another import after the preview ('.implode(', ', $diff).'); not overwritten'] : null])->save();
                                $diff ? $conflicts++ : $identical++;

                                continue;
                            }
                            if ($batch->import_type === 'product_costs') {
                                $v = $row->values;
                                $this->costs->save($batch->client, Product::query()->findOrFail($v['product_id']), [
                                    'marketplace' => $v['marketplace'], 'unitCost' => $v['unit_cost'], 'currency' => $v['currency'],
                                    'effectiveFrom' => $v['effective_from'], 'supplierCost' => $v['supplier_cost'], 'notes' => $v['notes'], 'reference' => $v['reference'],
                                ], $user, 'import', $batch);
                            } else {
                                $record = $row->values;
                                $insert[] = $record + [
                                    'client_id' => $batch->client_id, 'import_batch_id' => $batch->id, 'import_row_number' => $row->row_number,
                                    'source' => $batch->source, 'created_at' => now(), 'updated_at' => now(),
                                ];
                            }
                            $row->forceFill(['status' => 'imported'])->save();
                            $imported++;
                        }
                        if ($insert) {
                            DB::table(config("data_feeder.types.{$batch->import_type}.table"))->insert($insert);
                        }
                    });

                $batch->forceFill([
                    'status' => 'committed',
                    'rows_valid' => 0,
                    'rows_imported' => $imported,
                    'rows_identical' => $batch->rows_identical + $identical,
                    'rows_conflict' => $batch->rows_conflict + $conflicts,
                    'committed_at' => now(),
                    'committed_by' => $user->id,
                ])->save();
            });
        } catch (HttpException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $batch->forceFill(['status' => 'failed', 'error_summary' => 'The import failed and nothing was stored. You can retry it.'])->save();
            $this->audit->log($batch->client_id, $user, 'import.failed', 'import_batch', $batch->id, null, null, ['error' => class_basename($e)]);

            return $batch->refresh();
        }

        $this->audit->log($batch->client_id, $user, 'import.confirmed', 'import_batch', $batch->id, null, $this->counts($batch->refresh()));

        return $batch;
    }

    /** A failed import (or a stale preview) goes back to inspection; committed imports are final */
    public function retry(ImportBatch $batch, User $user): ImportBatch
    {
        if ($batch->status === 'committed') {
            throw new HttpException(409, "Import #{$batch->id} is already committed; re-importing the same file adds nothing.");
        }
        ImportRow::query()->where('import_batch_id', $batch->id)->delete();
        $batch->forceFill(['status' => 'uploaded', 'rows_total' => 0, 'rows_valid' => 0, 'rows_rejected' => 0, 'rows_identical' => 0, 'rows_conflict' => 0, 'rows_imported' => 0, 'error_summary' => null])->save();
        try {
            $this->inspect($batch, $batch->sheet_name, $batch->header_row);
        } catch (InvalidArgumentException $e) {
            $batch->forceFill(['status' => 'failed', 'error_summary' => $e->getMessage()])->save();
        }
        $this->audit->log($batch->client_id, $user, 'import.retried', 'import_batch', $batch->id);

        return $batch->refresh();
    }

    /* ───────────── Serialisation ───────────── */

    public function counts(ImportBatch $b): array
    {
        return [
            'total' => $b->rows_total,
            'valid' => $b->rows_valid,
            'rejected' => $b->rows_rejected,
            'identical' => $b->rows_identical,
            'conflict' => $b->rows_conflict,
            'imported' => $b->rows_imported,
        ];
    }

    /** ImportBatchSummary */
    public function summary(ImportBatch $b): array
    {
        return [
            'id' => (string) $b->id,
            'client' => $b->client->slug,
            'importType' => $b->import_type,
            'source' => $b->source,
            'status' => $b->status,
            'filename' => $b->original_filename,
            'fileFormat' => $b->file_format,
            'fileSize' => (int) $b->file_size,
            'market' => $b->market,
            'currency' => $b->currency,
            'periodStart' => $b->period_start?->toDateString(),
            'periodEnd' => $b->period_end?->toDateString(),
            'counts' => $this->counts($b),
            'errorSummary' => $b->error_summary,
            'uploadedBy' => $b->uploader?->name ?: ($b->uploader?->email ?? 'Unknown'),
            'uploadedAt' => $b->created_at->toIso8601ZuluString(),
            'committedAt' => $b->committed_at?->toIso8601ZuluString(),
            'committedBy' => $b->committer ? ($b->committer->name ?: $b->committer->email) : null,
            'fileAvailable' => $b->stored_path !== null,
        ];
    }

    /** ImportBatchDetail */
    public function detail(ImportBatch $b): array
    {
        $fields = config("data_feeder.types.{$b->import_type}.fields");
        $ignored = array_map(fn ($h) => ValueParser::headerKey($h), config("data_feeder.types.{$b->import_type}.ignored"));
        $mapping = $b->mapping ?? [];
        $byColumn = array_flip($mapping);

        return $this->summary($b) + [
            'sheets' => $b->sheets ?? [],
            'sheet' => $b->sheet_name,
            'headerRow' => $b->header_row,
            'dateFormat' => $b->date_format,
            'mappingVersion' => $b->mapping_version,
            'columns' => array_map(fn ($header, $i) => [
                'index' => $i,
                'header' => $header,
                'field' => $byColumn[$i] ?? null,
                'status' => isset($byColumn[$i]) ? 'mapped' : (in_array(ValueParser::headerKey($header), $ignored, true) || $header === '' ? 'ignored' : 'unmapped'),
            ], $b->columns ?? [], array_keys($b->columns ?? [])),
            'fields' => array_map(fn ($key, $def) => [
                'key' => $key,
                'label' => $def['label'],
                'type' => $def['type'],
                'required' => $def['required'],
                'column' => $mapping[$key] ?? null,
            ], array_keys($fields), $fields),
            'sampleRows' => $b->sample_rows ?? [],
            'previewHash' => $b->status === 'preview_ready' ? $b->preview_hash : null,
            'previewedAt' => $b->previewed_at?->toIso8601ZuluString(),
        ];
    }
}
