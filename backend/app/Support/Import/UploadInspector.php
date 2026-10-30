<?php

namespace App\Support\Import;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Decides whether an uploaded file is a CSV or XLSX we are willing to parse. Nothing the client
 * sends (name, extension, MIME type) is trusted on its own: the bytes are checked too.
 */
final class UploadInspector
{
    /** @return 'csv'|'xlsx' */
    public static function inspect(UploadedFile $file): string
    {
        $limits = config('data_feeder.limits');
        $fail = fn (string $message) => throw ValidationException::withMessages(['file' => $message]);

        if (! $file->isValid()) {
            $fail('The upload did not complete.');
        }
        if ($file->getSize() <= 0) {
            $fail('The file is empty.');
        }
        if ($file->getSize() > $limits['max_file_bytes']) {
            $fail('The file is larger than '.round($limits['max_file_bytes'] / 1048576).' MB.');
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $head = (string) file_get_contents($file->getRealPath(), false, null, 0, 8);
        $isZip = str_starts_with($head, "PK\x03\x04");

        if ($ext === 'xlsx') {
            if (! $isZip) {
                // Encrypted workbooks and old .xls files are OLE containers, not zip
                $fail('This is not a readable .xlsx file (it may be encrypted or an old .xls workbook). Save it as .xlsx or CSV.');
            }
            self::checkXlsx($file->getRealPath(), $limits, $fail);

            return 'xlsx';
        }

        if (in_array($ext, ['csv', 'txt'], true)) {
            if ($isZip || str_contains((string) file_get_contents($file->getRealPath(), false, null, 0, 65536), "\0")) {
                $fail('The CSV contains binary data.');
            }
            $bytes = (string) file_get_contents($file->getRealPath());
            if (! mb_check_encoding(preg_replace('/^\xEF\xBB\xBF/', '', $bytes), 'UTF-8')) {
                $fail('The CSV is not UTF-8 encoded. Export it as "CSV UTF-8".');
            }

            return 'csv';
        }

        $fail('Only .csv and .xlsx files are supported (not .xls, .xlsm or other formats).');
    }

    private static function checkXlsx(string $path, array $limits, callable $fail): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $fail('The .xlsx file is damaged.');
        }
        $expanded = 0;
        $hasWorkbook = false;
        if ($zip->numFiles > $limits['max_xlsx_entries']) {
            $fail('The .xlsx file has too many parts.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) ($stat['name'] ?? '');
            $expanded += (int) ($stat['size'] ?? 0);
            if (str_contains($name, '..') || str_starts_with($name, '/')) {
                $fail('The .xlsx file contains unsafe paths.');
            }
            if (stripos($name, 'vbaProject.bin') !== false) {
                $fail('Workbooks with macros are not accepted. Save as a plain .xlsx.');
            }
            if ($name === 'xl/workbook.xml') {
                $hasWorkbook = true;
            }
        }
        $zip->close();
        if (! $hasWorkbook) {
            $fail('The file is not an Excel workbook.');
        }
        if ($expanded > $limits['max_xlsx_expanded_bytes']) {
            $fail('The workbook expands to more than '.round($limits['max_xlsx_expanded_bytes'] / 1048576).' MB.');
        }
    }

    /** Display-safe file name: no path, no control characters, bounded length */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? 'upload';

        return mb_substr(trim($name) ?: 'upload', 0, 200);
    }
}
