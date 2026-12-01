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
use App\Support\Reporting\ShopifyReport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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
 * idempotent), conflict (already stored with different values: never overwritten), imported,
 * replaced (tool exports only: overridden by a later row of the same key in the file; not an error).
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

        // Tool exports may be uploaded again: the new import overrides the stored days
        $replay = in_array($type, self::REPLACING_TYPES, true) ? null : ImportBatch::query()
            ->where('client_id', $client->id)->where('import_type', $type)
            ->where('file_hash', $hash)->where('status', 'committed')->first();
        if ($replay) {
            throw new HttpException(409, "This file was already imported (import #{$replay->id}). Nothing new to import.");
        }
        // Sellerboard Dashboard exports name their period: "…_01_12_2025-10_12_2025_(…).xlsx"
        $namePeriod = $type === 'product_period_report' ? self::periodFromName($file->getClientOriginalName()) : null;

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
            'period_start' => $options['periodStart'] ?? $namePeriod[0] ?? null,
            'period_end' => $options['periodEnd'] ?? $namePeriod[1] ?? null,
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

        self::allowLongRun();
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
                'rows_removed' => 0,
                'error_summary' => $result['summary'],
                'previewed_at' => now(),
                'preview_hash' => $this->previewHash($batch),
            ])->save();
            $batch->forceFill(['rows_removed' => count($this->staleReportRows($batch))])->save();
        });
        $this->audit->log($batch->client_id, $user, 'import.previewed', 'import_batch', $batch->id, null, $this->counts($batch), ['mappingVersion' => $batch->mapping_version]);

        return $batch->refresh();
    }

    /**
     * Large exports (a year of per-ASIN rows is ~60,000 rows) take a minute to validate or store:
     * lift PHP's time limit and finish even if the browser gives up waiting. Confirmation is one
     * transaction, so it either lands completely or not at all.
     */
    private static function allowLongRun(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }
        ignore_user_abort(true);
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
                // A per-product export has many rows per day: as marketplace totals only one would survive
                if (in_array(ValueParser::headerKey('ASIN'), array_map(fn ($c) => ValueParser::headerKey($c), $columns), true)) {
                    $errors['importType'] = 'This file has one row per product (it has an ASIN column). Import it as "Product daily metrics (per ASIN)": as marketplace totals only one product per day would be kept.';
                }
                break;
            case 'product_daily_metrics':
            case 'product_order_lines':
            case 'product_period_report':
                if (! $batch->market || ! isset($markets[$batch->market])) {
                    $errors['market'] = 'Choose the marketplace this file covers.';
                } elseif (! in_array($batch->market, $batch->client->marketplaceCodes(), true)) {
                    $errors['market'] = "{$batch->client->name} does not sell in {$batch->market}. Add the marketplace in Settings › Clients first.";
                }
                // Products report without date columns (Dashboard "group by parent"): the batch period
                if ($batch->import_type === 'product_period_report') {
                    $m = $batch->mapping ?? [];
                    $hasDates = isset($m['start_date'], $m['end_date']);
                    if (! $hasDates && (! $batch->period_start || ! $batch->period_end)) {
                        $errors['periodStart'] = 'Map the start and end date columns, or enter the period start and end (a Sellerboard file name with its dates fills them in).';
                    } elseif (! $hasDates && $batch->period_start->gt($batch->period_end)) {
                        $errors['periodEnd'] = 'The period ends before it starts.';
                    }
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
            case 'shopify_period_costs':
                $m = $batch->mapping ?? [];
                if (! isset($m['date']) && (! isset($m['period_start']) || ! isset($m['period_end'])) && (! $batch->period_start || ! $batch->period_end)) {
                    $errors['periodStart'] = 'Map a day column, or the period columns, or enter the period start and end.';
                }
                if ($batch->period_start && $batch->period_end && $batch->period_start->gt($batch->period_end)) {
                    $errors['periodEnd'] = 'The period ends before it starts.';
                }
                $amounts = array_diff(array_keys($fields), ['date', 'period_start', 'period_end', 'currency', 'meta_cpc', 'meta_ctr', 'ad_set_name']);
                if (! array_intersect($amounts, array_keys($m))) {
                    $errors['mapping.meta_ad_spend'] = 'Map at least one amount column (ad results or costs).';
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
        $adSets = [];
        $skipped = 0;
        $amountColumns = array_values(array_intersect_key($batch->mapping ?? [], array_flip(config("data_feeder.types.{$batch->import_type}.skip_rows_without", []))));
        // Products report: the stacked blocks, each ASIN's SKU rows summed
        $isReport = $batch->import_type === 'product_period_report';
        $blocks = [];
        $range = null;
        $m = $batch->mapping ?? [];
        /** Open parent group: [ASIN, units and sales its SKU rows below still have to add up to] */
        $group = null;
        /** Parent of the latest group: later "COG / Price" child lines (no sales, only ad costs) still belong to it */
        $lastParent = null;
        $parentRows = 0;
        $catalogParents = $isReport
            ? array_flip(Product::query()->where('client_id', $batch->client_id)->where('is_parent', true)->pluck('asin')->all())
            : [];
        // Dashboard "Products, group by parent" has no date columns: every row covers the batch period
        $hasDates = isset($m['start_date'], $m['end_date']);
        $batchRange = $isReport && ! $hasDates && $batch->period_start && $batch->period_end
            ? [$batch->period_start->toDateString(), $batch->period_end->toDateString()]
            : null;

        foreach ($this->reader($batch)->rows($batch->sheet_name, $limits['max_columns']) as $n => $cells) {
            if ($n <= $batch->header_row) {
                continue;
            }
            if ($isReport && isset($m['asin'])) {
                if ($hasDates) {
                    $from = $cells[$m['start_date']] ?? null;
                    $to = $cells[$m['end_date']] ?? null;
                    if (! ValueParser::isEmpty($from) && ! ValueParser::isEmpty($to)) {
                        if ($range !== [$from, $to]) {
                            $group = null;
                            $lastParent = null;
                        }
                        $range = [$from, $to];
                    }
                    $data = array_diff_key($m, array_flip(['start_date', 'end_date']));
                    if (! array_filter($data, fn ($i) => ! ValueParser::isEmpty($cells[$i] ?? null))) {
                        // Only the range's dates, nothing else: a spacer row between blocks
                        $skipped++;

                        continue;
                    }
                }
                // A block's own header row ("16-Mar-25, 31-Mar-25, Product, ASIN, …") only opens the block
                if (ValueParser::headerKey(SheetReader::display($cells[$m['asin']] ?? null)) === ValueParser::headerKey('ASIN')) {
                    $skipped++;

                    continue;
                }
                // An extra SKU line may come without dates: it belongs to the block above
                if ($hasDates && $range && ValueParser::isEmpty($from) && ValueParser::isEmpty($to) && ! ValueParser::isEmpty($cells[$m['asin']] ?? null)) {
                    [$cells[$m['start_date']], $cells[$m['end_date']]] = $range;
                }
                // A parent's total row (no SKU, or a parent ASIN in the catalog); its SKU rows follow.
                // Importing it too would count those sales twice, so it only names the parent of the rows below.
                $asinCell = strtoupper(trim((string) SheetReader::display($cells[$m['asin']] ?? null)));
                if ($asinCell !== '' && (isset($catalogParents[$asinCell]) || (isset($m['sku']) && ValueParser::isEmpty($cells[$m['sku']] ?? null)))) {
                    try {
                        $group = [
                            ValueParser::asin($cells[$m['asin']]),
                            isset($m['units']) && ! ValueParser::isEmpty($cells[$m['units']] ?? null) ? ValueParser::integer($cells[$m['units']]) : 0,
                            isset($m['sales']) && ! ValueParser::isEmpty($cells[$m['sales']] ?? null) ? ValueParser::money($cells[$m['sales']]) : '0',
                        ];
                    } catch (InvalidArgumentException) {
                        $group = null;
                    }
                    $lastParent = $group[0] ?? null;
                    $parentRows++;

                    continue;
                }
            }
            $unfilled = $amountColumns && ! array_filter($amountColumns, fn ($i) => ! ValueParser::isEmpty($cells[$i] ?? null));
            if ($unfilled || $this->isBlank($cells) || $this->isHeaderRepeat($cells, $columns)) {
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
            if ($batchRange) {
                [$parsed['start_date'], $parsed['end_date']] = $batchRange;
            }
            if (! $errors) {
                try {
                    [$key, $record, $warnings] = $this->buildRecord($batch, $parsed);
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            }
            if (! $errors && $isReport) {
                if ($group) {
                    // Rows under a parent total are its children until they add up to it
                    $record['parent_asin'] = $group[0] === $record['asin'] ? null : $group[0];
                    $group[1] -= $record['units'];
                    $group[2] = bcsub((string) $group[2], (string) $record['sales'], 2);
                    if ($group[1] <= 0 && bccomp($group[2], '0.01', 2) < 0) {
                        $group = null;
                    }
                } elseif ($lastParent !== null && preg_match('~\R\s*COG:~u', (string) ($parsed['title'] ?? ''))) {
                    // A "COG / Price" line is a child row: once the parent's sales are used up, the remaining
                    // children (no sales, only ad costs) still belong to it
                    $record['parent_asin'] = $lastParent === $record['asin'] ? null : $lastParent;
                } else {
                    $lastParent = null; // a product without variations ends the group
                }
                // Collected per block and ASIN; the day rows are written once the whole file is read
                $b = $record['period_start'].'|'.$record['period_end'];
                $blocks[$b] ??= ['start' => $record['period_start'], 'end' => $record['period_end'], 'days' => $record['days'], 'order' => count($blocks), 'asins' => []];
                $entry = &$blocks[$b]['asins'][$record['asin']];
                $line = $record['sku'] ?? '~'.$n;
                if ($entry !== null && isset($entry['skus'][$line])) {
                    // The same SKU twice in one range (a block pasted twice): counted once
                    $rows[] = ['row' => $n, 'status' => 'replaced', 'key' => null, 'values' => $record, 'source' => $source, 'errors' => [],
                        'warnings' => ["Same SKU and range as row {$entry['skus'][$line]}; counted once"]];
                } elseif ($entry === null) {
                    $entry = ['record' => $record, 'row' => $n, 'source' => $source, 'warnings' => $warnings, 'lines' => 1, 'skus' => [$line => $n]];
                } else {
                    $entry['skus'][$line] = $n;
                    foreach (self::PERIOD_REPORT_COLUMNS as $f) {
                        $entry['record'][$f] = is_int($record[$f])
                            ? $entry['record'][$f] + $record[$f]
                            : bcadd((string) $entry['record'][$f], (string) $record[$f], 2);
                    }
                    $entry['record']['sku'] ??= $record['sku'];
                    $entry['record']['title'] ??= $record['title'];
                    $entry['record']['parent_asin'] ??= $record['parent_asin'];
                    $entry['lines']++;
                }
                unset($entry);

                continue;
            }

            $status = $errors ? 'invalid' : 'valid';
            $adSet = $batch->import_type === 'shopify_period_costs' ? ($parsed['ad_set_name'] ?? null) : null;
            if (! $errors && isset($seenKeys[$key]) && $adSet !== null && ($adSets[$key] ?? null) && ! in_array($adSet, $adSets[$key], true)) {
                // Meta export broken down by ad set / campaign: the period's figures are their sum
                $earlier = &$rows[$seenKeys[$key]];
                foreach ($record as $f => $val) {
                    if (is_int($val) || is_float($val) || (is_string($val) && is_numeric($val) && ! in_array($f, ['period_start', 'period_end'], true))) {
                        $prior = $earlier['values'][$f];
                        $earlier['values'][$f] = match (true) {
                            $prior === null => $val,
                            is_int($val) && is_int($prior) => $prior + $val,
                            default => bcadd((string) $prior, (string) $val, 4),
                        };
                    }
                }
                $adSets[$key][] = $adSet;
                $earlier['warnings'] = array_values(array_filter($earlier['warnings'], fn ($w) => ! str_starts_with($w, 'Sum of ')));
                $earlier['warnings'][] = 'Sum of '.count($adSets[$key]).' ad sets / campaigns for this period';
                $earlierRow = $earlier['row'];
                unset($earlier);
                $rows[] = ['row' => $n, 'status' => 'replaced', 'key' => $key, 'values' => $record, 'source' => $source, 'errors' => [],
                    'warnings' => array_merge($warnings, ["Added into row $earlierRow (same period, ad set \"$adSet\")"])];

                continue;
            }
            if (! $errors && $batch->import_type === 'product_order_lines' && isset($seenKeys[$key])) {
                // Order lines: the product's day is the sum of its lines; orders counts distinct order numbers
                $earlier = &$rows[$seenKeys[$key]];
                foreach (self::ORDER_LINE_SUMS as $f) {
                    $earlier['values'][$f] = is_int($earlier['values'][$f]) && is_int($record[$f])
                        ? $earlier['values'][$f] + $record[$f]
                        : bcadd((string) $earlier['values'][$f], (string) $record[$f], 2);
                }
                $orders = array_values(array_unique([...$earlier['values']['order_numbers'], ...$record['order_numbers']]));
                $earlier['values']['order_numbers'] = $orders;
                $earlier['values']['orders'] = count($orders);
                $earlier['values']['lines'] = ($earlier['values']['lines'] ?? 1) + 1;
                $earlier['warnings'] = array_values(array_filter($earlier['warnings'], fn ($w) => ! str_starts_with($w, 'Sum of ')));
                $earlier['warnings'][] = "Sum of {$earlier['values']['lines']} order lines for this ASIN and day";
                $earlierRow = $earlier['row'];
                unset($earlier);
                $rows[] = ['row' => $n, 'status' => 'replaced', 'key' => $key, 'values' => $record, 'source' => $source, 'errors' => [],
                    'warnings' => array_merge($warnings, ["Added into row $earlierRow (same ASIN and day)"])];

                continue;
            }
            if (! $errors && $adSet !== null && ! isset($seenKeys[$key])) {
                $adSets[$key] = [$adSet];
            }
            if (! $errors && isset($seenKeys[$key]) && $this->replaces($batch)) {
                // Tool exports: the later row wins, the earlier one is set aside
                $earlier = &$rows[$seenKeys[$key]];
                $earlier['status'] = 'replaced';
                $earlier['warnings'][] = "Overridden by row $n (same {$this->keyLabel($batch)}; the later row is imported)";
                unset($earlier);
                $seenKeys[$key] = count($rows);
            } elseif (! $errors && isset($seenKeys[$key])) {
                $status = 'duplicate';
                $errors[] = "Same {$this->keyLabel($batch)} as row {$rows[$seenKeys[$key]]['row']}";
            } elseif (! $errors) {
                $seenKeys[$key] = count($rows);
            }
            $rows[] = ['row' => $n, 'status' => $status, 'key' => $key, 'values' => $record, 'source' => $source, 'errors' => $errors, 'warnings' => $warnings];
        }

        if ($isReport) {
            array_push($rows, ...$this->reportDayRows($batch, $blocks));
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
            $summary = trim(($summary ? "$summary. " : '')."$skipped blank, unfilled or repeated header rows skipped.");
        }
        if ($parentRows) {
            $summary = trim(($summary ? "$summary " : '')."$parentRows parent total rows skipped (their SKU rows are imported, so nothing is counted twice).");
        }

        return ['rows' => $rows, 'summary' => $summary];
    }

    /**
     * Tool exports (Scale Insights / Sellerboard metrics) replace what the same source stored before:
     * a newer export of the same marketplace and day/period is the up-to-date figure.
     * Costs and catalog rows keep their audited correction flows and are never overwritten here.
     */
    private function replaces(ImportBatch $batch): bool
    {
        return in_array($batch->import_type, self::REPLACING_TYPES, true);
    }

    /**
     * Products report override: ids of the rows earlier imports of the same report (same source and
     * marketplace) stored for the dates this file covers, for ASIN-days the file no longer has, e.g.
     * a parent's total row an older version stored as a product. Other sources are never touched.
     *
     * @return list<int>
     */
    private function staleReportRows(ImportBatch $batch, bool $lock = false): array
    {
        if ($batch->import_type !== 'product_period_report' || ! $batch->market) {
            return [];
        }
        $keep = [];
        $dates = [];
        foreach (ImportRow::query()->where('import_batch_id', $batch->id)->whereIn('status', ['valid', 'identical', 'imported', 'conflict'])
            ->whereNotNull('natural_key')->pluck('natural_key') as $key) {
            $keep[$key] = true;
            $dates[substr($key, strrpos($key, '|') + 1)] = true;
        }
        $ids = [];
        foreach (array_chunk(array_keys($dates), 200) as $chunk) {
            $q = DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')
                ->where('m.client_id', $batch->client_id)->where('m.marketplace', $batch->market)->where('m.source', $batch->source)
                ->whereIn('m.date', $chunk)->select('m.id', 'p.asin', 'm.date');
            foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                if (! isset($keep[$batch->market.'|'.$r->asin.'|'.substr((string) $r->date, 0, 10)])) {
                    $ids[] = (int) $r->id;
                }
            }
        }

        return $ids;
    }

    /** Tool exports: a newer import of the same days replaces the stored values (re-uploads allowed) */
    private const REPLACING_TYPES = ['marketplace_daily_metrics', 'product_daily_metrics', 'product_order_lines', 'product_period_report', 'marketplace_period_metrics', 'shopify_daily_metrics', 'shopify_period_costs'];

    /** Imports stored as per-ASIN daily facts (daily_product_metrics) */
    private static function isProductFacts(ImportBatch $batch): bool
    {
        return in_array($batch->import_type, ['product_daily_metrics', 'product_order_lines', 'product_period_report'], true);
    }

    private function keyLabel(ImportBatch $batch): string
    {
        return match ($batch->import_type) {
            'marketplace_daily_metrics' => 'marketplace and date',
            'product_daily_metrics', 'product_order_lines', 'product_period_report' => 'ASIN, marketplace and date',
            'marketplace_period_metrics' => 'marketplace and period',
            'shopify_daily_metrics' => 'day',
            'shopify_period_costs' => 'period',
            'products' => 'ASIN and marketplace',
            default => 'product, marketplace and effective date',
        };
    }

    private function parse(string $type, mixed $cell, string $dateFormat): mixed
    {
        return match ($type) {
            'money' => ValueParser::money($cell),
            'ratio' => ValueParser::ratio($cell),
            'integer' => ValueParser::integer($cell),
            'date' => ValueParser::date($cell, $dateFormat),
            'currency' => ValueParser::currency($cell),
            'market' => ValueParser::market($cell),
            'dashboard_marketplace' => ValueParser::dashboardMarketplace($cell),
            'asin' => ValueParser::asin($cell),
            'asin_or_none' => ValueParser::asinOrNone($cell),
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
                foreach (config('data_feeder.types.marketplace_daily_metrics.fields') as $field => $def) {
                    if (! in_array($field, ['start_date', 'end_date'], true) && ! isset($def['store'])) {
                        $record[$field] = $v[$field] ?? null;
                    }
                }
                $record['exported_ratios'] = $this->exportedRatios('marketplace_daily_metrics', $v);

                return ["{$batch->market}|{$v['start_date']}", $record, $warnings];

            case 'product_order_lines':
                foreach (['units', 'refund_units'] as $count) {
                    if (($v[$count] ?? 0) < 0) {
                        throw new InvalidArgumentException(config("data_feeder.types.product_order_lines.fields.$count.label").' cannot be negative');
                    }
                }
                // Sellerboard appends " / Price: 153,99" to the product name
                $title = isset($v['title']) ? trim((string) preg_replace('~\s*/\s*Price:.*$~u', '', $v['title'])) : null;
                // "114-5211612-2574636 / Shipped / COG: 63,67 / FBA" → the order id
                $order = trim(explode('/', (string) $v['order_number'])[0]);
                // Costs are amounts spent: Sellerboard shows them as negative numbers
                // Sellerboard shows costs as negative amounts and credits (e.g. a COGS reimbursement) as positive ones
                $cost = fn (string $f) => self::cents(bcmul((string) ($v[$f] ?? '0'), '-1', 4));
                $record = [
                    'market' => $batch->market, 'currency' => $batch->currency ?: $markets[$batch->market], 'date' => $v['order_date'],
                    'asin' => $v['asin'], 'parent_asin' => null, 'sku' => $v['sku'] ?? null, 'title' => $title ?: null, 'unattributed' => false,
                    'units' => (int) ($v['units'] ?? 0), 'refund_units' => (int) ($v['refund_units'] ?? 0),
                    'sales' => self::cents($v['sales'] ?? 0),
                    'promotion_value' => $cost('promotion_value'),
                    'refunds' => $cost('refund_cost'),
                    // One combined figure: stored as FBA fees with referral 0, so nothing is counted twice
                    'referral_fees' => '0.00',
                    'fba_fees' => $cost('amazon_fees'),
                    'cogs' => $cost('cost_of_goods'),
                    'profits' => self::cents($v['profits'] ?? 0),
                    'order_numbers' => [$order], 'orders' => 1,
                ];

                return [$batch->market.'|'.$v['asin'].'|'.$v['order_date'], $record, $warnings];

            case 'product_period_report':
                $v['start_date'] = self::reportDate($v['start_date'], false, $batch->date_format, 'Start date');
                $v['end_date'] = self::reportDate($v['end_date'], true, $batch->date_format, 'End date');
                if ($v['end_date'] < $v['start_date']) {
                    throw new InvalidArgumentException('End date is before the start date');
                }
                $days = Carbon::parse($v['start_date'])->diffInDays(Carbon::parse($v['end_date'])) + 1;
                if ($days > self::MAX_REPORT_DAYS) {
                    throw new InvalidArgumentException('The date range is longer than '.self::MAX_REPORT_DAYS.' days; export a shorter range');
                }
                foreach (['units', 'refund_units', 'sessions'] as $count) {
                    if (($v[$count] ?? 0) < 0) {
                        throw new InvalidArgumentException(config("data_feeder.types.product_period_report.fields.$count.label").' cannot be negative');
                    }
                }
                // Sellerboard appends "\n COG: 80,34 / Price: 197,76" to the product name
                $title = isset($v['title']) ? trim((string) preg_replace('~\s*(?:COG:|/\s*Price:).*$~su', '', $v['title'])) : null;
                // Sellerboard shows costs as negative amounts and credits (e.g. a COGS reimbursement) as positive ones
                $cost = fn (string $f) => self::cents(bcmul((string) ($v[$f] ?? '0'), '-1', 4));
                $record = [
                    'market' => $batch->market, 'currency' => $batch->currency ?: $markets[$batch->market],
                    'period_start' => $v['start_date'], 'period_end' => $v['end_date'], 'days' => $days,
                    'asin' => $v['asin'], 'parent_asin' => null, 'sku' => $v['sku'] ?? null, 'title' => $title ?: null, 'unattributed' => false,
                    'units' => (int) ($v['units'] ?? 0), 'refund_units' => (int) ($v['refund_units'] ?? 0), 'sessions' => (int) ($v['sessions'] ?? 0),
                    'sales' => self::cents($v['sales'] ?? 0),
                    'promotion_value' => $cost('promotion_value'),
                    'ad_spend' => $cost('ad_spend'),
                    'refunds' => $cost('refund_cost'),
                    'referral_fees' => '0.00',
                    'fba_fees' => $cost('amazon_fees'),
                    'cogs' => $cost('cost_of_goods'),
                    'profits' => self::cents($v['profits'] ?? 0),
                    'payout' => self::cents($v['payout'] ?? 0),
                ];
                if ($days > 1) {
                    $warnings[] = "Spread evenly over $days days ({$v['start_date']} to {$v['end_date']})";
                }

                return [$batch->market.'|'.$v['asin'].'|'.$v['start_date'], $record, $warnings];

            case 'product_daily_metrics':
                if (($v['end_date'] ?? null) !== null && $v['end_date'] !== $v['start_date']) {
                    throw new InvalidArgumentException('Start and end dates differ; this import expects one row per product and day');
                }
                foreach (['units', 'orders', 'organic_orders', 'organic_units', 'sessions', 'refund_units', 'promotions', 'ppc_orders', 'ppc_units', 'ppc_impressions', 'ppc_clicks'] as $count) {
                    if (($v[$count] ?? 0) < 0) {
                        throw new InvalidArgumentException(config("data_feeder.types.product_daily_metrics.fields.$count.label").' cannot be negative');
                    }
                }
                if (($v['parent_asin'] ?? null) !== null && $v['parent_asin'] === $v['asin']) {
                    $v['parent_asin'] = null; // a product without variations can list itself as "Parent"
                }
                // ASIN "NA": a line for no product (Sponsored Brands spend…), identified by its name
                $unattributed = ($v['asin'] ?? null) === null;
                if ($unattributed && ($v['title'] ?? null) === null) {
                    throw new InvalidArgumentException('ASIN: missing (a line without an ASIN needs a name)');
                }
                $record = [
                    'market' => $batch->market, 'currency' => $batch->currency ?: $markets[$batch->market], 'date' => $v['start_date'],
                    'asin' => $v['asin'], 'parent_asin' => $v['parent_asin'] ?? null, 'sku' => $v['sku'] ?? null, 'title' => $v['title'] ?? null,
                    'unattributed' => $unattributed,
                ];
                foreach (self::PRODUCT_FACTS as $column => $field) {
                    $value = $v[$field] ?? null;
                    // Columns the reports sum are never null (missing = 0); the extra columns keep "not exported" as null
                    if ($value === null && in_array($column, self::PRODUCT_FACTS_NOT_NULL, true)) {
                        $value = 0;
                    }
                    $isMoney = config("data_feeder.types.product_daily_metrics.fields.$field.type") === 'money';
                    $record[$column] = $value === null ? null : ($isMoney ? self::cents($value) : (int) $value);
                }
                $record['exported_ratios'] = $this->exportedRatios('product_daily_metrics', $v);

                if ($unattributed) {
                    $warnings[] = 'No ASIN: stored as ad spend not attributed to a product';
                }

                return [$batch->market.'|'.($unattributed ? '~'.$v['title'] : $v['asin']).'|'.$v['start_date'], $record, $warnings];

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

            case 'shopify_daily_metrics':
                foreach (['sessions', 'orders', 'checkout_sessions', 'cart_sessions', 'returning_customers'] as $count) {
                    if (($v[$count] ?? 0) < 0) {
                        throw new InvalidArgumentException(config("data_feeder.types.shopify_daily_metrics.fields.$count.label").' cannot be negative');
                    }
                }
                $record = ['currency' => $batch->currency ?: 'USD', 'date' => $v['date']];
                foreach (array_keys(config('data_feeder.types.shopify_daily_metrics.fields')) as $f) {
                    if ($f !== 'date') {
                        $record[$f] = $v[$f] ?? null;
                    }
                }

                return [$v['date'], $record, $warnings];

            case 'shopify_period_costs':
                $start = $v['date'] ?? $v['period_start'] ?? $batch->period_start?->toDateString();
                $end = $v['date'] ?? $v['period_end'] ?? $batch->period_end?->toDateString();
                if (! $start || ! $end) {
                    throw new InvalidArgumentException('Period: a day, or a start and end, is required');
                }
                if ($start > $end) {
                    throw new InvalidArgumentException('Period: ends before it starts');
                }
                $record = ['currency' => $v['currency'] ?? ($batch->currency ?: 'USD'), 'period_start' => $start, 'period_end' => $end];
                // Meta exports without Clicks / Impressions: work them out from CPC (all) and CTR (all, a percent)
                $spend = $v['meta_ad_spend'] ?? null;
                if (($v['meta_clicks'] ?? null) === null && $spend !== null && ($v['meta_cpc'] ?? null) !== null && (float) $v['meta_cpc'] > 0) {
                    $v['meta_clicks'] = (int) round((float) $spend / (float) $v['meta_cpc']);
                    $warnings[] = 'Clicks (all) worked out from amount spent ÷ CPC (all)';
                }
                if (($v['meta_impressions'] ?? null) === null && ($v['meta_clicks'] ?? null) !== null && ($v['meta_ctr'] ?? null) !== null && (float) $v['meta_ctr'] > 0) {
                    $v['meta_impressions'] = (int) round($v['meta_clicks'] / ((float) $v['meta_ctr'] / 100));
                    $warnings[] = 'Impressions worked out from clicks ÷ CTR (all)';
                }
                $any = false;
                foreach (array_keys(config('data_feeder.types.shopify_period_costs.fields')) as $f) {
                    if (! in_array($f, ['date', 'period_start', 'period_end', 'currency', 'meta_cpc', 'meta_ctr', 'ad_set_name'], true)) {
                        $record[$f] = $v[$f] ?? null;
                        $any = $any || $record[$f] !== null;
                    }
                }
                if (! $any) {
                    throw new InvalidArgumentException('No amounts in this row');
                }
                // Costs are amounts spent: Sellerboard exports them as negative numbers
                $flipped = [];
                foreach (ShopifyReport::COST_COLUMNS as $f) {
                    if ($record[$f] !== null && (float) $record[$f] < 0) {
                        $record[$f] = abs((float) $record[$f]);
                        $flipped[] = config("data_feeder.types.shopify_period_costs.fields.$f.label");
                    }
                }
                if ($flipped) {
                    $warnings[] = 'Negative costs read as amounts spent: '.implode(', ', $flipped);
                }

                return ["$start|$end", $record, $warnings];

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
                // No effective date: the cost applies to every date (the earliest date costs accept)
                $from = $v['effective_from'] ?? null;
                if ($from === null) {
                    $from = self::COST_FROM_START;
                    $warnings[] = 'No effective date: applies to all dates';
                }
                $record = [
                    'product_id' => $product->id, 'asin' => $product->asin, 'marketplace' => $marketplace, 'currency' => $currency,
                    'unit_cost' => $v['unit_cost'], 'supplier_cost' => $v['supplier_cost'] ?? null, 'effective_from' => $from,
                    'notes' => $v['notes'] ?? null, 'reference' => $v['reference'] ?? null,
                ];

                return [ProductCost::activeKey($product->id, $marketplace, $from), $record, $warnings];
        }
    }

    /** daily_product_metrics column => product_daily_metrics import field */
    /** Effective date of an imported cost with no date: it covers every report period */
    public const COST_FROM_START = '2000-01-01';

    private const PRODUCT_FACTS = [
        'sales' => 'sales', 'units' => 'units', 'orders' => 'orders', 'organic_orders' => 'organic_orders', 'organic_units' => 'organic_units',
        'sessions' => 'sessions', 'refund_units' => 'refund_units', 'refunds' => 'refund_cost', 'promotion_value' => 'promotion_value',
        'promotions' => 'promotions', 'vat' => 'vat', 'recoverable_vat_on_fees' => 'recoverable_vat_on_fees', 'referral_fees' => 'referral_fees',
        'fba_fees' => 'fulfillment_fees', 'cogs' => 'cost_of_goods', 'ad_spend' => 'ppc_cost', 'ad_sales' => 'ppc_sales', 'ad_orders' => 'ppc_orders',
        'ppc_units' => 'ppc_units', 'impressions' => 'ppc_impressions', 'clicks' => 'ppc_clicks', 'payout' => 'payout', 'profits' => 'profits',
    ];

    /** Columns an order-lines import writes (everything else in the row, e.g. ads and sessions, is kept) */
    private const ORDER_LINE_COLUMNS = ['sales', 'units', 'orders', 'refund_units', 'refunds', 'promotion_value', 'referral_fees', 'fba_fees', 'cogs', 'profits'];

    /** Columns a Products report import writes (orders, ad sales, clicks… from other sources are kept) */
    private const PERIOD_REPORT_COLUMNS = ['sales', 'units', 'refund_units', 'refunds', 'promotion_value', 'ad_spend', 'referral_fees', 'fba_fees', 'cogs', 'profits', 'payout', 'sessions'];

    /**
     * A Products report date: a date, or a month ("Aug 2026*", the whole month) whose first day
     * starts a range and whose last day ends it.
     */
    private static function reportDate(string $raw, bool $end, string $format, string $label): string
    {
        $s = trim(rtrim(trim($raw), '*'));
        if (preg_match('/^([A-Za-z]{3,9})\.?\s+(\d{4})$/', $s, $mm)) {
            $month = Carbon::createFromFormat('!M Y', ucfirst(strtolower(substr($mm[1], 0, 3))).' '.$mm[2]);
            if ($month === false) {
                throw new InvalidArgumentException("$label: \"$raw\" is not a recognised month");
            }

            return ($end ? $month->endOfMonth() : $month)->toDateString();
        }
        try {
            return ValueParser::date($s, $format);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException("$label: {$e->getMessage()}");
        }
    }

    /** "…_01_12_2025-10_12_2025_…" → ['2025-12-01', '2025-12-10'] (Sellerboard file names use DD_MM_YYYY) */
    public static function periodFromName(?string $name): ?array
    {
        if (! $name || ! preg_match('/(\d{2})_(\d{2})_(\d{4})-(\d{2})_(\d{2})_(\d{4})/', $name, $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[1], (int) $m[3]) || ! checkdate((int) $m[5], (int) $m[4], (int) $m[6])) {
            return null;
        }
        $from = "$m[3]-$m[2]-$m[1]";
        $to = "$m[6]-$m[5]-$m[4]";

        return $from <= $to ? [$from, $to] : null;
    }

    /** A range that is exactly a target period: 1–10, 11–20 or 21–end of one month */
    private static function isTargetPeriod(string $start, string $end): bool
    {
        $s = Carbon::parse($start);
        $e = Carbon::parse($end);
        if ($s->format('Y-m') !== $e->format('Y-m')) {
            return false;
        }

        return match ($s->day) {
            1 => $e->day === 10,
            11 => $e->day === 20,
            21 => $e->day === $e->daysInMonth,
            default => false,
        };
    }

    /**
     * The Products report's blocks as one import row per ASIN and day. A day covered by several
     * blocks is taken from one only: a block that is exactly a target period, else the shortest,
     * else the one later in the file.
     *
     * @param  array<string, array>  $blocks
     * @return list<array>
     */
    private function reportDayRows(ImportBatch $batch, array $blocks): array
    {
        $owner = [];
        foreach ($blocks as $b => $block) {
            $score = [self::isTargetPeriod($block['start'], $block['end']) ? 0 : 1, $block['days'], -$block['order']];
            $day = Carbon::parse($block['start']);
            for ($i = 0; $i < $block['days']; $i++, $day->addDay()) {
                $d = $day->toDateString();
                if (! isset($owner[$d]) || $score < $owner[$d][1]) {
                    $owner[$d] = [$b, $score];
                }
            }
        }
        $rows = [];
        foreach ($blocks as $b => $block) {
            $kept = array_keys(array_filter($owner, fn ($o) => $o[0] === $b));
            if (! $kept) {
                continue;
            }
            $kept = array_flip($kept);
            foreach ($block['asins'] as $asin => $entry) {
                $warnings = $entry['warnings'];
                if ($entry['lines'] > 1) {
                    $warnings[] = "Sum of {$entry['lines']} SKU rows of this ASIN";
                }
                if (count($kept) < $block['days']) {
                    $warnings[] = count($kept)." of {$block['days']} days taken from this range; the other days come from another range in the file";
                }
                foreach (self::spreadOverDays($entry['record']) as $day) {
                    if (isset($kept[$day['date']])) {
                        $rows[] = ['row' => $entry['row'], 'status' => 'valid', 'key' => $batch->market.'|'.$asin.'|'.$day['date'],
                            'values' => $day, 'source' => $entry['source'], 'errors' => [], 'warnings' => $warnings];
                    }
                }
            }
        }

        return $rows;
    }

    /** Longest date range one Products report row may cover */
    private const MAX_REPORT_DAYS = 93;

    /**
     * A Products report row as one record per day of its range. Amounts are split to the cent and
     * counts to the unit; the remainder goes to the first days, so the days add up to the file.
     *
     * @return list<array<string, mixed>>
     */
    private static function spreadOverDays(array $record): array
    {
        $days = $record['days'];
        $shares = [];
        foreach (self::PERIOD_REPORT_COLUMNS as $f) {
            $isCount = in_array($f, ['units', 'refund_units', 'sessions'], true);
            // Amounts are stored to the cent: split them as whole cents
            $total = $isCount ? (int) $record[$f] : (int) bcmul((string) $record[$f], '100', 0);
            $sign = $total < 0 ? -1 : 1;
            $abs = abs($total);
            $base = intdiv($abs, $days);
            $extra = $abs % $days;
            for ($d = 0; $d < $days; $d++) {
                $part = $sign * ($base + ($d < $extra ? 1 : 0));
                $shares[$d][$f] = $isCount ? $part : bcdiv((string) $part, '100', 2);
            }
        }
        $out = [];
        $start = Carbon::parse($record['period_start']);
        $base = array_diff_key($record, array_flip(['period_start', 'period_end', 'days']));
        for ($d = 0; $d < $days; $d++) {
            $out[] = ['date' => $start->copy()->addDays($d)->toDateString()] + $shares[$d] + $base;
        }

        return $out;
    }

    /** Order-line values added up per ASIN and day */
    private const ORDER_LINE_SUMS = ['sales', 'units', 'refund_units', 'refunds', 'promotion_value', 'fba_fees', 'cogs', 'profits'];

    /** Fact columns the reports sum (NOT NULL in daily_product_metrics) */
    private const PRODUCT_FACTS_NOT_NULL = [
        'sales', 'units', 'orders', 'sessions', 'refunds', 'referral_fees', 'fba_fees', 'cogs', 'ad_spend', 'ad_sales', 'ad_orders', 'impressions', 'clicks',
    ];

    /** Amount rounded half away from zero to cents (daily_product_metrics stores 2 decimals) */
    private static function cents(string|int|float $value): string
    {
        $v = (string) $value;
        $out = bcadd($v, (str_starts_with($v, '-') ? '-' : '').'0.005', 2);

        return $out === '-0.00' ? '0.00' : $out;
    }

    /** The ratio columns of one row as stored JSON (sorted keys; null when the file has none) */
    private function exportedRatios(string $type, array $v): ?string
    {
        $out = [];
        foreach (config("data_feeder.types.$type.fields") as $field => $def) {
            if (($def['store'] ?? null) === 'exported_ratios' && ($v[$field] ?? null) !== null) {
                $out[$field] = (string) $v[$field];
            }
        }
        ksort($out);

        return $out ? json_encode($out) : null;
    }

    /** An import row's values in the shape of its fact table */
    private function storedRow(ImportBatch $batch, array $values): array
    {
        if ($batch->import_type === 'product_order_lines') {
            $row = ['marketplace' => $values['market'], 'currency' => $values['currency'], 'date' => $values['date']];
            foreach (self::ORDER_LINE_COLUMNS as $column) {
                $row[$column] = $values[$column];
            }

            return $row;
        }
        if ($batch->import_type === 'product_period_report') {
            $row = ['marketplace' => $values['market'], 'currency' => $values['currency'], 'date' => $values['date']];
            foreach (self::PERIOD_REPORT_COLUMNS as $column) {
                $row[$column] = $values[$column];
            }

            return $row;
        }
        if ($batch->import_type !== 'product_daily_metrics') {
            return $values;
        }
        $row = ['marketplace' => $values['market'], 'currency' => $values['currency'], 'date' => $values['date'], 'exported_ratios' => $values['exported_ratios']];
        if ($values['unattributed']) {
            $row['name'] = $values['title'];
        }
        foreach (array_keys(self::PRODUCT_FACTS) as $column) {
            $row[$column] = $values[$column];
        }

        return $row;
    }

    /** The fact table an import row is stored in */
    private function factTable(ImportBatch $batch, array $values): string
    {
        return ($values['unattributed'] ?? false) ? 'daily_unattributed_ad_metrics' : config("data_feeder.types.{$batch->import_type}.table");
    }

    /** @var array<string, Product> catalog products resolved while confirming, by client and ASIN */
    private array $importedProducts = [];

    /**
     * The catalog product for an imported product row: created (with its parent) when the
     * catalog does not have the ASIN yet, and listed in the file's marketplace when it is not.
     * Existing catalog values are never changed.
     */
    private function catalogProduct(ImportBatch $batch, array $v, User $user): Product
    {
        $key = $batch->client_id.'|'.$v['asin'];
        if (isset($this->importedProducts[$key])) {
            return $this->importedProducts[$key];
        }
        $stored = Product::query()->where('client_id', $batch->client_id)->where('asin', $v['asin'])->first();
        if ($stored?->is_parent) {
            throw ValidationException::withMessages(['asin' => "ASIN {$v['asin']} is a parent ASIN in the catalog; parent ASINs have no sales of their own"]);
        }
        if ($stored && DB::table('product_marketplaces')->where('product_id', $stored->id)->where('marketplace', $v['market'])->exists()) {
            return $this->importedProducts[$key] = $stored;
        }
        $record = [
            'asin' => $v['asin'], 'title' => $v['title'] ?: $v['asin'], 'sku' => $v['sku'] ?? null,
            // An existing product keeps its own parent; a new one takes the file's
            'parent_asin' => $stored ? null : ($v['parent_asin'] ?? null),
            'listings' => [$v['market'] => null],
        ];
        try {
            $product = $this->catalog->add($batch->client, $record, $user, 'import', $batch);
        } catch (ValidationException $e) {
            if ($record['parent_asin'] === null) {
                throw $e;
            }
            // The file's parent ASIN is a sellable product in this catalog: add the product without a parent
            $product = $this->catalog->add($batch->client, ['parent_asin' => null] + $record, $user, 'import', $batch);
        }

        return $this->importedProducts[$key] = $product;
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
            if (self::isProductFacts($batch)) {
                $known = Product::query()->where('client_id', $batch->client_id)
                    ->whereIn('asin', array_values(array_unique(array_filter(array_map(fn ($i) => $rows[$i]['values']['asin'], $chunk)))))
                    ->pluck('is_parent', 'asin')->all();
                foreach ($chunk as $i) {
                    $asin = $rows[$i]['values']['asin'];
                    if ($asin === null) {
                        continue;
                    } elseif (! array_key_exists($asin, $known)) {
                        $rows[$i]['warnings'][] = "New product $asin: added to the catalog when imported";
                    } elseif ($known[$asin]) {
                        $rows[$i]['status'] = 'invalid';
                        $rows[$i]['errors'][] = "ASIN $asin is a parent ASIN in the catalog; parent ASINs have no sales of their own";
                    }
                }
            }
            foreach ($chunk as $i) {
                if ($rows[$i]['status'] !== 'valid') {
                    continue;
                }
                $stored = $existing[$rows[$i]['key']] ?? null;
                if ($stored === null) {
                    continue;
                }
                $diff = $this->differences($batch, $rows[$i]['values'], $stored);
                if ($diff && $this->replaces($batch)) {
                    $rows[$i]['warnings'][] = 'Replaces the stored values ('.implode(', ', $diff).')';

                    continue;
                }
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
            case 'product_daily_metrics':
            case 'product_order_lines':
            case 'product_period_report':
                $dates = array_values(array_unique(array_column($records, 'date')));
                $asins = array_values(array_unique(array_filter(array_column($records, 'asin'))));
                $names = array_values(array_unique(array_column(array_filter($records, fn ($r) => $r['unattributed']), 'title')));
                if ($asins) {
                    $q = DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')
                        ->where('m.client_id', $batch->client_id)->where('m.marketplace', $records[0]['market'])
                        ->whereIn('p.asin', $asins)->whereIn('m.date', $dates)->select('m.*', 'p.asin');
                    foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                        $out[$r->marketplace.'|'.$r->asin.'|'.substr((string) $r->date, 0, 10)] = (array) $r;
                    }
                }
                if ($names) {
                    $q = DB::table('daily_unattributed_ad_metrics')->where('client_id', $batch->client_id)->where('marketplace', $records[0]['market'])
                        ->whereIn('name', $names)->whereIn('date', $dates);
                    foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                        $out[$r->marketplace.'|~'.$r->name.'|'.substr((string) $r->date, 0, 10)] = (array) $r;
                    }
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
            case 'shopify_daily_metrics':
                $q = DB::table('shopify_daily_metrics')->where('client_id', $batch->client_id)->where('source', $batch->source)
                    ->whereIn('date', array_column($records, 'date'));
                foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                    $out[substr((string) $r->date, 0, 10)] = (array) $r;
                }
                break;
            case 'shopify_period_costs':
                $q = DB::table('shopify_period_costs')->where('client_id', $batch->client_id)->where('source', $batch->source)
                    ->whereIn('period_start', array_unique(array_column($records, 'period_start')));
                foreach (($lock ? $q->lockForUpdate() : $q)->get() as $r) {
                    $out[substr((string) $r->period_start, 0, 10).'|'.substr((string) $r->period_end, 0, 10)] = (array) $r;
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
            'product_daily_metrics' => [...array_keys(self::PRODUCT_FACTS), 'exported_ratios'],
            'product_order_lines' => self::ORDER_LINE_COLUMNS,
            'product_period_report' => self::PERIOD_REPORT_COLUMNS,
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

        self::allowLongRun();
        try {
            DB::transaction(function () use ($batch, $user) {
                // Serialise confirmations of the same file for this client
                ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->first();
                $replay = ! $this->replaces($batch) && ImportBatch::query()->where('client_id', $batch->client_id)->where('import_type', $batch->import_type)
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
                        $insertedRowIds = [];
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
                            if (isset($existing[$row->natural_key]) && $this->replaces($batch)) {
                                $diff = $this->differences($batch, $row->values, $existing[$row->natural_key]);
                                if (! $diff) {
                                    $row->forceFill(['status' => 'identical'])->save();
                                    $identical++;

                                    continue;
                                }
                                DB::table($this->factTable($batch, $row->values))
                                    ->where('id', $existing[$row->natural_key]['id'])
                                    ->update($this->storedRow($batch, $row->values) + ['import_batch_id' => $batch->id, 'import_row_number' => $row->row_number, 'source' => $batch->source, 'updated_at' => now()]);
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
                                $record = $this->storedRow($batch, $row->values);
                                if (self::isProductFacts($batch) && ! $row->values['unattributed']) {
                                    try {
                                        $record['product_id'] = $this->catalogProduct($batch, $row->values, $user)->id;
                                    } catch (ValidationException $e) {
                                        $row->forceFill(['status' => 'conflict', 'errors' => array_merge(...array_values($e->errors()))])->save();
                                        $conflicts++;

                                        continue;
                                    }
                                }
                                $insert[$this->factTable($batch, $row->values)][] = $record + [
                                    'client_id' => $batch->client_id, 'import_batch_id' => $batch->id, 'import_row_number' => $row->row_number,
                                    'source' => $batch->source, 'created_at' => now(), 'updated_at' => now(),
                                ];
                                // Marked imported together with the insert (one query per chunk, not per row)
                                $insertedRowIds[] = $row->id;
                                $imported++;

                                continue;
                            }
                            $row->forceFill(['status' => 'imported'])->save();
                            $imported++;
                        }
                        foreach ($insert as $table => $rows) {
                            DB::table($table)->insert($rows);
                        }
                        if ($insertedRowIds) {
                            ImportRow::query()->whereKey($insertedRowIds)->update(['status' => 'imported']);
                        }
                    });

                // Override: what an earlier import of this report stored for these dates and this file no longer has
                $stale = $this->staleReportRows($batch, true);
                foreach (array_chunk($stale, 1000) as $ids) {
                    DB::table('daily_product_metrics')->whereIn('id', $ids)->delete();
                }

                $batch->forceFill([
                    'status' => 'committed',
                    'rows_valid' => 0,
                    'rows_imported' => $imported,
                    'rows_removed' => count($stale),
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
        $batch->forceFill(['status' => 'uploaded', 'rows_total' => 0, 'rows_valid' => 0, 'rows_rejected' => 0, 'rows_identical' => 0, 'rows_conflict' => 0, 'rows_imported' => 0, 'rows_removed' => 0, 'error_summary' => null])->save();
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
            'removed' => (int) $b->rows_removed,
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
        $ignored = array_map(fn ($h) => ValueParser::headerKey($h), config("data_feeder.types.{$b->import_type}.ignored", []));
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
