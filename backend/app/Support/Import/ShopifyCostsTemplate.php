<?php

namespace App\Support\Import;

use App\Support\Reporting\DateRange;
use App\Support\Reporting\Period;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * The fill-in workbook for Shopify ads & costs (the bi-weekly sheet's SHOPIFY PROFIT figures that
 * have no export: Meta, Google, Sellerboard costs). The team fills it in Excel or Google Sheets,
 * saves it as XLSX or CSV and imports it with source "template".
 *
 * Sheet 1 is the data: header on row 1 (every header maps itself on import), one row per
 * dashboard bi-week (Thursday–Wednesday) already dated, so the periods always match the report.
 * Rows left without amounts are skipped on import. The last column works out contribution profit
 * as a check while filling in; it is ignored on import. Sheet 2 explains how to fill it in.
 */
final class ShopifyCostsTemplate
{
    /** Header => [import field, kind]. Headers are aliases in config/data_feeder.php. */
    public const COLUMNS = [
        'Period start' => ['period_start', 'date'],
        'Period end' => ['period_end', 'date'],
        'Shopify Sales' => ['shopify_sales', 'money'],
        'Shipping costs' => ['shipping_costs', 'money'],
        'Payment fees' => ['payment_fees', 'money'],
        'Cost of Good' => ['cost_of_goods', 'money'],
        'Tax' => ['taxes', 'money'],
        'Advertising cost (Facebook)' => ['meta_ad_spend', 'money'],
        'Advertising cost (Google)' => ['google_ad_spend', 'money'],
        'Amazon fees -> FBA fee (MCF)' => ['mcf_fees', 'money'],
        'Meta Ad Sales' => ['meta_ad_sales', 'money'],
        'Meta Ad Orders' => ['meta_ad_orders', 'count'],
        'Clicks (all)' => ['meta_clicks', 'count'],
        'Impressions' => ['meta_impressions', 'count'],
        'Notes' => [null, 'text'],
        'Contribution profit' => [null, 'formula'],
    ];

    /** The last $count complete dashboard bi-weeks up to $anchor, oldest first */
    public static function periods(string $anchor, int $count): array
    {
        $out = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $out[] = Period::resolve('biweek', $anchor, $i);
        }

        return $out;
    }

    /** @param DateRange[] $periods  Writes the workbook to $path */
    public static function write(string $path, string $clientName, array $periods): void
    {
        $header = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('1E2A5A')->setShouldWrapText();
        $date = (new Style)->setFormat('yyyy-mm-dd');
        $money = (new Style)->setFormat('#,##0.00');
        $count = (new Style)->setFormat('#,##0');
        $calc = (new Style)->setFormat('#,##0.00;-#,##0.00')->setFontItalic()->setBackgroundColor('F3F4F6');

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Shopify costs');
        $writer->getCurrentSheet()->setSheetView((new SheetView)->setFreezeRow(2));
        $writer->getCurrentSheet()->setColumnWidth(13, 1, 2);
        $writer->getCurrentSheet()->setColumnWidthForRange(16, 3, 14);
        $writer->getCurrentSheet()->setColumnWidth(32, 15);
        $writer->getCurrentSheet()->setColumnWidth(18, 16);

        $writer->addRow(new Row(array_map(fn ($h) => Cell::fromValue($h, $header), array_keys(self::COLUMNS))));

        $r = 1;
        foreach ($periods as $p) {
            $r++;
            $cells = [];
            foreach (self::COLUMNS as [$field, $kind]) {
                $cells[] = match ($kind) {
                    'date' => Cell::fromValue(new DateTimeImmutable($field === 'period_start' ? $p->from : $p->to), $date),
                    'money' => Cell::fromValue(null, $money),
                    'count' => Cell::fromValue(null, $count),
                    'formula' => Cell::fromValue("=IF(COUNT(C$r:J$r)=8,C$r-SUM(D$r:J$r),\"\")", $calc),
                    default => Cell::fromValue(null),
                };
            }
            $writer->addRow(new Row($cells));
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('How to fill');
        $writer->getCurrentSheet()->setColumnWidth(110, 1);
        $bold = (new Style)->setFontBold();
        $lines = [
            ["Shopify costs template · $clientName", (new Style)->setFontBold()->setFontSize(14)],
            ['Fill in the "Shopify costs" sheet, one row per period. Keep the header row exactly as it is.', null],
            ['', null],
            ['Steps', $bold],
            ['1. Open this file in Excel, or upload it to Google Drive and open it with Google Sheets.', null],
            ['2. Type the amounts for each period in US dollars, as plain numbers (no formulas in the amount columns).', null],
            ['3. Save or download it: Excel workbook (.xlsx), or CSV of the "Shopify costs" sheet.', null],
            ['4. In the dashboard: Data Feeder › Import data › type "Shopify ads & costs", source "Shopify costs template". Check the preview, then confirm.', null],
            ['', null],
            ['Where the figures come from', $bold],
            ['Shopify Sales, Shipping costs, Payment fees, Cost of Good, Tax, Amazon fees -> FBA fee (MCF): Sellerboard (Shopify store).', null],
            ['Advertising cost (Facebook): Meta Ads Manager, amount spent. Advertising cost (Google): Sellerboard or Google Ads.', null],
            ['Meta Ad Sales, Meta Ad Orders, Clicks (all), Impressions: Meta Ads Manager (purchases conversion value, purchases, clicks (all), impressions). Optional.', null],
            ['', null],
            ['Rules', $bold],
            ['The periods are the dashboard\'s bi-weeks (Thursday to Wednesday). Keep these dates so the figures line up with the report; you may add rows for other periods or single days.', null],
            ['Rows you leave without amounts are skipped. A blank cell means "not known", not zero: type 0 when a cost really was zero.', null],
            ['Costs may be typed as positive or negative numbers (as Sellerboard shows them); either way they are subtracted from Shopify Sales.', null],
            ['The report shows a period\'s costs only when the dates you pick on the dashboard cover the whole period, e.g. pick a custom range from Period start to Period end.', null],
            ['Contribution profit only counts when all eight cost and sales columns (Shopify Sales to MCF) are filled for the period.', null],
            ['Importing the same period again replaces its figures. Figures typed in on the Shopify Financials page take priority over this template.', null],
            ['The "Contribution profit" column is a check while you fill in (Shopify Sales minus the seven costs); the dashboard works it out again and ignores this column.', null],
        ];
        foreach ($lines as [$text, $style]) {
            $writer->addRow(new Row([Cell::fromValue($text, $style ?? (new Style)->setShouldWrapText())]));
        }
        $writer->close();
    }
}
