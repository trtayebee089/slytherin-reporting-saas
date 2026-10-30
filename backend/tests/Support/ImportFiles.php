<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

/** Synthetic import files shaped like the audited exports (no real client data). */
trait ImportFiles
{
    protected function csvFile(string $content, string $name = 'export.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** XLSX with the given rows (strings starting with "=" become formula cells) */
    protected function xlsxFile(array $rows, string $name = 'export.xlsx', string $sheet = 'Daily'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'zl').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName($sheet);
        foreach ($rows as $r) {
            $writer->addRow(Row::fromValues($r));
        }
        $writer->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    /** A Scale Insights daily-metrics tab: title block, header on row 3, repeated header on row 4 */
    protected function scaleInsightsRows(array $days): array
    {
        $header = ['PPC Data', '', 'Referral Fees', 'Fulfillment Fees', 'Cost of Goods', 'Payout', 'Profits', 'ROI', 'Margin', 'Start Date', 'End Date', 'Sales', 'Refund Units', 'Refund/Unit', 'Refund Cost', 'PPC Cost', 'Orders', 'Units', 'Sessions', 'PPC Sales %', 'PPC Orders', 'PPC Units', 'PPC Sales', 'PPC Impressions', 'PPC Clicks'];
        $rows = [['', '', 'Report Link'], [], $header, $header];
        foreach ($days as $d) {
            $rows[] = ['', '', $d['referral'] ?? 15.5, 20, 30, 0, 10, 0.2, 0.1, $d['date'], $d['end'] ?? $d['date'], $d['sales'], 1, 9.99, 9.99, $d['ppc'] ?? 25.5, 9, $d['units'] ?? 10, 100, 0.4, 3, 4, $d['ppcSales'] ?? 40.25, 2000, 30];
        }

        return $rows;
    }

    protected function macroXlsx(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'zl').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('xl/workbook.xml', '<workbook/>');
        $zip->addFromString('xl/vbaProject.bin', 'macro');
        $zip->close();

        return new UploadedFile($path, 'macro.xlsx', null, null, true);
    }
}
