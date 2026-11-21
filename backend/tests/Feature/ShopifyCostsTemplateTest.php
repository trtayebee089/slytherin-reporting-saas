<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use App\Support\Import\ShopifyCostsTemplate;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\ShopifyReport;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\ImportFiles;

/** The Shopify costs template: download → fill in → import → report. */
class ShopifyCostsTemplateTest extends ApiTestCase
{
    use ImportFiles;

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-10-23 09:00:00'); // latest complete bi-week: 2026-10-08 → 10-21
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Download the template and read its sheets back: [sheet name => rows] */
    private function download(int $periods = 3): array
    {
        $res = $this->as($this->lead)->get("/api/data-feeder/shopify-financials/template?client=acme&periods=$periods")->assertOk();
        $this->assertStringContainsString('shopify-costs-template-acme-2026-10-21.xlsx', $res->headers->get('Content-Disposition'));
        $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        copy($res->baseResponse->getFile()->getPathname(), $path);

        $reader = new Reader;
        $reader->open($path);
        $out = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $out[$sheet->getName()][] = array_map(fn ($c) => $c instanceof FormulaCell ? $c->getValue() : $c->getValue(), $row->getCells());
            }
        }
        $reader->close();

        return $out;
    }

    private function import(string $source, UploadedFile $file): array
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'shopify_period_costs', 'source' => $source, 'file' => $file])->assertCreated();
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])->assertOk();

        return [$up, $preview];
    }

    public function test_template_has_dated_bi_weeks_and_headers_that_map_themselves(): void
    {
        $sheets = $this->download();
        $this->assertSame(['Shopify costs', 'How to fill'], array_keys($sheets));
        $rows = $sheets['Shopify costs'];
        $this->assertSame(array_keys(ShopifyCostsTemplate::COLUMNS), $rows[0]);
        $this->assertCount(4, $rows);
        $dates = array_map(fn ($r) => [$r[0]->format('Y-m-d'), $r[1]->format('Y-m-d')], array_slice($rows, 1));
        $this->assertSame([['2026-09-10', '2026-09-23'], ['2026-09-24', '2026-10-07'], ['2026-10-08', '2026-10-21']], $dates);
        $this->assertSame('=IF(COUNT(C2:J2)=8,C2-SUM(D2:J2),"")', $rows[1][15]);

        // Every data header is recognised; Notes and the check column are ignored
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'shopify_period_costs', 'source' => 'template',
            'file' => $this->csvFile(implode(',', array_map(fn ($h) => "\"$h\"", array_keys(ShopifyCostsTemplate::COLUMNS))))])->assertCreated();
        $fields = collect($up->json('fields'))->keyBy('key');
        foreach (ShopifyCostsTemplate::COLUMNS as $header => [$field]) {
            if ($field) {
                $this->assertSame(array_search($header, array_keys(ShopifyCostsTemplate::COLUMNS), true), $fields[$field]['column'], $header);
            }
        }
        $columns = collect($up->json('columns'))->keyBy('header');
        $this->assertSame('ignored', $columns['Notes']['status']);
        $this->assertSame('ignored', $columns['Contribution profit']['status']);

        $this->as($this->lead)->get('/api/data-feeder/shopify-financials/template?client=acme&periods=99')->assertStatus(422);
        $outsider = $this->makeUser(Role::TeamLead, [$this->makeClient('other', ['US'])]);
        $this->as($outsider)->get('/api/data-feeder/shopify-financials/template?client=acme')->assertForbidden();
    }

    public function test_a_filled_in_xlsx_imports_and_unfilled_rows_are_skipped(): void
    {
        $rows = $this->download()['Shopify costs'];
        // The employee fills the latest bi-week (the sheet's figures) and leaves the others empty
        $rows[3] = array_replace($rows[3], [2 => 11871.12, 3 => 0, 4 => 438.24, 5 => 3243.36, 6 => 239.93, 7 => 3962.60, 8 => 1584.95, 9 => 2914.95, 10 => 4300.50, 11 => 52, 14 => 'Checked by Maisha']);
        $this->assertInstanceOf(DateTimeInterface::class, $rows[3][0]);

        [$up, $preview] = $this->import('template', $this->xlsxFile($rows, 'filled.xlsx', 'Shopify costs'));
        $this->assertSame(1, $up->json('headerRow'));
        $preview->assertJsonPath('counts.valid', 1)->assertJsonPath('counts.rejected', 0);
        $this->assertStringContainsString('2 blank, unfilled or repeated header rows skipped', (string) $preview->json('errorSummary'));
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed');

        $saved = collect($this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->json('items'))->sole();
        $this->assertSame('template', $saved['source']);
        $this->assertSame(['2026-10-08', '2026-10-21'], [$saved['periodStart'], $saved['periodEnd']]);
        $this->assertEquals(-512.91, $saved['contributionProfit']);
        $this->assertEquals(52, $saved['metaAdOrders']);
    }

    /** Sellerboard-style sheets type costs as negative numbers; they must still lower profit (12 Nov 2026) */
    public function test_negative_costs_are_read_as_amounts_spent(): void
    {
        $header = implode(',', array_map(fn ($h) => "\"$h\"", array_keys(ShopifyCostsTemplate::COLUMNS)));
        $csv = "$header\n2026-10-08,2026-10-21,4069.35,0,-133.8,-748.18,-90.23,-498.48,-137.64,-1114.22,2456.41,42,801,56523,,";
        [$up, $preview] = $this->import('template', $this->csvFile($csv, 'sellerboard-signs.csv'));
        $preview->assertJsonPath('counts.valid', 1)->assertJsonPath('counts.rejected', 0);
        $rows = $this->as($this->lead)->getJson("/api/data-feeder/imports/{$up->json('id')}/rows?client=acme")->assertOk();
        $this->assertStringContainsString('Negative costs read as amounts spent', json_encode($rows->json()));
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertOk();

        $saved = collect($this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->json('items'))->sole();
        $this->assertEquals(133.8, $saved['paymentFees']);
        $this->assertEquals(498.48, $saved['metaAdSpend']);
        // 4,069.35 − 133.80 − 748.18 − 90.23 − 498.48 − 137.64 − 1,114.22
        $this->assertEquals(1346.80, $saved['contributionProfit']);

        $facts = ShopifyReport::facts($this->client->id, new DateRange('2026-10-08', '2026-10-21'));
        $this->assertEqualsWithDelta(1346.80, ShopifyReport::value('contribution', $facts), 0.001);
        $this->assertEqualsWithDelta(636.12, ShopifyReport::value('totalAdSpend', $facts), 0.001);
        // A window the period does not fit inside shows nothing rather than a partial figure
        $this->assertNull(ShopifyReport::value('contribution', ShopifyReport::facts($this->client->id, new DateRange('2026-10-08', '2026-10-14'))));

        // Rows already stored with negative signs (imported before this fix) report the same way
        DB::table('shopify_period_costs')->update(['payment_fees' => -133.8, 'meta_ad_spend' => -498.48]);
        $this->assertEqualsWithDelta(1346.80, ShopifyReport::value('contribution', ShopifyReport::facts($this->client->id, new DateRange('2026-10-08', '2026-10-21'))), 0.001);

        // Typed in as negatives on the Shopify Financials page: stored as amounts spent
        $this->as($this->lead)->putJson('/api/data-feeder/shopify-financials?client=acme', ['periodStart' => '2026-09-24', 'periodEnd' => '2026-10-07', 'shopifySales' => 1000, 'paymentFees' => -50])
            ->assertOk()->assertJsonPath('paymentFees', 50);
    }

    public function test_a_google_sheets_csv_download_imports_and_reimporting_replaces_the_period(): void
    {
        $header = implode(',', array_map(fn ($h) => "\"$h\"", array_keys(ShopifyCostsTemplate::COLUMNS)));
        // As Google Sheets exports it: dates as shown, thousands separators, the check column's result
        $csv = "$header\n2026-09-24,2026-10-07,,,,,,,,,,,,,,\n2026-10-08,2026-10-21,\"1,500.00\",100,45,300,50,250,100,25,,,,,,630.00";
        [$up, $preview] = $this->import('template', $this->csvFile($csv, 'Shopify costs template - Shopify costs.csv'));
        $preview->assertJsonPath('counts.valid', 1)->assertJsonPath('counts.rejected', 0);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertOk();

        // A corrected file for the same period replaces it
        [$up2, $preview2] = $this->import('template', $this->csvFile("$header\n2026-10-08,2026-10-21,1600,100,45,300,50,250,100,25,,,,,,", 'corrected.csv'));
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up2->json('id')}/confirm?client=acme", ['previewHash' => $preview2->json('previewHash')])->assertOk();
        $saved = collect($this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->json('items'))->sole();
        $this->assertEquals(1600, $saved['shopifySales']);
        $this->assertEquals(730, $saved['contributionProfit']);

        // Typed-in figures for the same period still win over the template in the report
        $this->as($this->lead)->putJson('/api/data-feeder/shopify-financials?client=acme', ['periodStart' => '2026-10-08', 'periodEnd' => '2026-10-21', 'shopifySales' => 1700])->assertOk();
        $this->assertSame(['manual', 'template'], array_values(array_unique(array_column(
            $this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->json('items'), 'source'))));
    }
}
