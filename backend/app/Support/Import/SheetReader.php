<?php

namespace App\Support\Import;

use DateTimeInterface;
use Generator;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Streams rows from a CSV or XLSX file. Values are returned as read (no formulas are evaluated,
 * no macros or external links are touched); formula cells are wrapped in FormulaValue so the
 * importer can refuse them.
 */
final class SheetReader
{
    public function __construct(private readonly string $path, private readonly string $format) {}

    private function open(): ReaderInterface
    {
        if ($this->format === 'xlsx') {
            $options = new XlsxOptions;
            $options->SHOULD_FORMAT_DATES = false;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new XlsxReader($options);
        } else {
            $options = new CsvOptions;
            $options->FIELD_DELIMITER = $this->delimiter();
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $reader = new CsvReader($options);
        }
        $reader->open($this->path);

        return $reader;
    }

    /** Comma, semicolon or tab, whichever splits the first line most */
    private function delimiter(): string
    {
        $line = (string) fgets($fh = fopen($this->path, 'r'));
        fclose($fh);
        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return list<string> sheet names (CSV has one unnamed sheet) */
    public function sheets(): array
    {
        if ($this->format !== 'xlsx') {
            return [];
        }
        $reader = $this->open();
        $names = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $names[] = $sheet->getName();
        }
        $reader->close();

        return $names;
    }

    /**
     * Rows of one sheet (first sheet when null), 1-based row number => list of cell values.
     *
     * @return Generator<int, list<mixed>>
     */
    public function rows(?string $sheetName = null, int $maxColumns = 200): Generator
    {
        $reader = $this->open();
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if ($this->format === 'xlsx' && $sheetName !== null && $sheet->getName() !== $sheetName) {
                    continue;
                }
                $n = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $n++;
                    $values = [];
                    foreach (array_slice($row->getCells(), 0, $maxColumns) as $cell) {
                        $values[] = $cell instanceof FormulaCell ? new FormulaValue($cell->getValue(), $cell->getComputedValue()) : $cell->getValue();
                    }
                    yield $n => $values;
                }

                return;
            }
        } finally {
            $reader->close();
        }
    }

    /** A printable form of a cell for previews, error reports and provenance */
    public static function display(mixed $v): string
    {
        return match (true) {
            // The formula text as written (exports neutralise it, see CsvWriter)
            $v instanceof FormulaValue => mb_substr($v->formula, 0, 200),
            $v instanceof DateTimeInterface => $v->format('Y-m-d'),
            is_bool($v) => $v ? 'TRUE' : 'FALSE',
            is_float($v) => rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.'),
            $v === null => '',
            default => mb_substr(trim((string) $v), 0, 200),
        };
    }
}
