<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

class DataFeederImportTest extends ApiTestCase
{
    use ImportFiles;

    private Client $client;

    private User $lead;

    private User $analyst;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
        $this->analyst = $this->makeUser(Role::Analyst, [$this->client]);
    }

    private function upload(User $user, $file, array $extra = [], string $client = 'acme')
    {
        return $this->as($user)->post("/api/data-feeder/imports?client=$client", array_merge(['importType' => 'marketplace_daily_metrics', 'source' => 'scale_insights', 'file' => $file], $extra));
    }

    private function scale(array $days, string $name = 'scale-us.xlsx')
    {
        return $this->xlsxFile($this->scaleInsightsRows($days), $name);
    }

    public function test_scale_insights_upload_detects_header_maps_columns_previews_and_confirms(): void
    {
        $res = $this->upload($this->analyst, $this->scale([
            ['date' => '2026-10-01', 'sales' => 1000.10],
            ['date' => '2026-10-02', 'sales' => 2000.2],
            ['date' => '2026-10-03', 'sales' => 'n/a'],                       // not a number
            ['date' => '2026-10-04', 'sales' => 5, 'end' => '2026-10-05'],   // more than one day
            ['date' => '2026-10-05', 'sales' => '=A1*2'],                     // formula
            ['date' => '2026-10-01', 'sales' => 1],                            // duplicate date
        ]), ['market' => 'US'])->assertCreated();

        $res->assertJsonPath('status', 'uploaded')
            ->assertJsonPath('headerRow', 3)
            ->assertJsonPath('sheet', 'Daily')
            ->assertJsonPath('market', 'US');
        $fields = collect($res->json('fields'))->keyBy('key');
        $this->assertSame(9, $fields['start_date']['column']);
        $this->assertSame(11, $fields['sales']['column']);
        $this->assertSame(24, $fields['ppc_clicks']['column']);
        $columns = collect($res->json('columns'))->keyBy('header');
        // Ratios are imported as exported (kept for reference); only the section label holds no data
        $this->assertSame('mapped', $columns['ROI']['status']);
        $this->assertSame('ignored', $columns['PPC Data']['status']);
        $this->assertSame('mapped', $columns['Sales']['status']);
        // The repeated header row (row 4) is not a sample
        $this->assertSame(5, $res->json('sampleRows.0.row'));

        $id = $res->json('id');
        $preview = $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk();
        $preview->assertJsonPath('status', 'preview_ready')
            ->assertJsonPath('counts.total', 6)
            ->assertJsonPath('counts.valid', 2)
            ->assertJsonPath('counts.rejected', 3);
        $this->assertNotNull($preview->json('previewHash'));
        $this->assertDatabaseCount('marketplace_daily_metrics', 0); // nothing reportable yet

        $errors = collect($this->as($this->analyst)->getJson("/api/data-feeder/imports/$id/rows?client=acme&status=invalid,duplicate")->json('items'))->keyBy('rowNumber');
        $this->assertStringContainsString('Sales: is not a number', $errors[7]['errors'][0]);
        $this->assertStringContainsString('one row per day', $errors[8]['errors'][0]);
        $this->assertStringContainsString('formula', $errors[9]['errors'][0]);
        // The later row of a repeated date wins; the earlier one is overridden, not rejected
        $this->assertArrayNotHasKey(5, $errors->all());
        $overridden = $this->as($this->analyst)->getJson("/api/data-feeder/imports/$id/rows?client=acme&status=replaced")->json('items.0');
        $this->assertSame(5, $overridden['rowNumber']);
        $this->assertSame([], $overridden['errors']);
        $this->assertStringContainsString('Overridden by row 10', $overridden['warnings'][0]);

        // Analysts prepare, team leads confirm
        $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertForbidden();
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed')->assertJsonPath('counts.imported', 2);

        $this->assertDatabaseHas('marketplace_daily_metrics', ['client_id' => $this->client->id, 'market' => 'US', 'currency' => 'USD', 'date' => '2026-10-01', 'sales' => '1.0000', 'ppc_clicks' => 30, 'import_batch_id' => $id]);
        $this->assertSame('2000.2000', DB::table('marketplace_daily_metrics')->where('date', '2026-10-02')->value('sales'));
        $this->assertDatabaseHas('audit_events', ['event' => 'import.confirmed', 'subject_id' => $id]);
    }

    public function test_full_scale_insights_csv_maps_every_column_including_the_calculated_ratios(): void
    {
        // Same 38 columns and value formats as a real Scale Insights daily CSV export (synthetic numbers)
        $header = 'Referral Fees,Fulfillment Fees,Cost of Goods,Payout,Profits,ROI,Margin,Recoverable VAT on Fees,Start Date,End Date,Sales,Refund Units,Refund/Unit,Refund Cost,PPC Cost,Promotion Value,VAT,Orders,Units,Organic Orders,Organic Units,Sessions,Conversions,Unit Session %,PPC Sales %,PPC Orders,PPC Units,PPC Sales,PPC Impressions,PPC Clicks,Cost Per Click,PPC Conversions,ACOS,TACOS,CTR,PPC Cost Per Order,Promotions,Avg Sales Price';
        $rows = [
            '250.50,190.25,450.00,900.75,450.75,100.17%,25.00%,,01-Jun-25,01-Jun-25,1800.00,2,1.00%,30.00,320.00,15.00,,30,32,10,10,450,6.67%,7.11%,80.00%,20,22,1440.00,30000,300,1.07,6.67%,22.22%,17.78%,1.00%,16.00,3,56.25',
            '260.00,200.00,460.00,910.00,450.00,97.83%,24.00%,,02-Jun-25,02-Jun-25,1875.50,0,0.00%,0.00,330.00,0.00,,31,33,11,11,460,6.74%,7.17%,79.00%,20,22,1481.65,31000,310,1.06,6.45%,22.27%,17.60%,1.00%,16.50,0,56.83',
        ];
        $res = $this->upload($this->analyst, $this->csvFile($header."\n".implode("\n", $rows)."\n", 'scale-us.csv'), ['market' => 'US'])->assertCreated();

        $fields = collect($res->json('fields'))->keyBy('key');
        $unmappedFields = $fields->filter(fn ($f) => $f['column'] === null)->keys()->all();
        $this->assertSame([], $unmappedFields, 'every daily field has a column in the export');
        $statuses = collect($res->json('columns'))->groupBy('status')->map->pluck('header');
        $this->assertCount(38, $statuses['mapped'], 'every column of the export is imported');
        $this->assertFalse($statuses->has('ignored'), 'ignored: '.json_encode($statuses['ignored'] ?? []));
        $this->assertFalse($statuses->has('unmapped'), 'unmapped: '.json_encode($statuses['unmapped'] ?? []));

        $id = $res->json('id');
        $preview = $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.total', 2)->assertJsonPath('counts.valid', 2);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('counts.imported', 2);

        $this->assertDatabaseHas('marketplace_daily_metrics', [
            'client_id' => $this->client->id, 'date' => '2025-06-01', 'sales' => '1800.0000', 'refund_units' => 2,
            'referral_fees' => '250.5000', 'fulfillment_fees' => '190.2500', 'cost_of_goods' => '450.0000',
            'payout' => '900.7500', 'profits' => '450.7500', 'promotions' => 3, 'vat' => null, 'recoverable_vat_on_fees' => null,
            'ppc_impressions' => 30000, 'sessions' => 450, 'organic_orders' => 10, 'organic_units' => 10,
        ]);
        // The ratios Scale Insights calculated, exactly as exported (percentages as fractions)
        $ratios = json_decode(DB::table('marketplace_daily_metrics')->where('date', '2025-06-01')->value('exported_ratios'), true);
        $this->assertSame(['acos' => '0.2222', 'avg_sales_price' => '56.25', 'conversions' => '0.0667', 'cost_per_click' => '1.07', 'margin' => '0.25',
            'ppc_conversion' => '0.0667', 'ppc_cost_per_order' => '16', 'ppc_ctr' => '0.01', 'ppc_sales_pct' => '0.8', 'refund_per_unit' => '0.01',
            'roi' => '1.0017', 'tacos' => '0.1778', 'unit_session_pct' => '0.0711'], $ratios);
    }

    public function test_overlapping_reimport_skips_identical_rows_and_replaces_changed_ones(): void
    {
        $first = $this->upload($this->lead, $this->scale([['date' => '2026-10-01', 'sales' => 100], ['date' => '2026-10-02', 'sales' => 200]]), ['market' => 'US'])->json('id');
        $hash = $this->as($this->lead)->postJson("/api/data-feeder/imports/$first/preview?client=acme", [])->json('previewHash');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$first/confirm?client=acme", ['previewHash' => $hash])->assertOk();

        $second = $this->upload($this->lead, $this->scale([['date' => '2026-10-01', 'sales' => 100], ['date' => '2026-10-02', 'sales' => 250], ['date' => '2026-10-03', 'sales' => 300]], 'scale-us-2.xlsx'), ['market' => 'US'])->json('id');
        $p = $this->as($this->lead)->postJson("/api/data-feeder/imports/$second/preview?client=acme", [])->assertOk();
        $p->assertJsonPath('counts.identical', 1)->assertJsonPath('counts.conflict', 0)->assertJsonPath('counts.valid', 2);
        $replacing = collect($this->as($this->lead)->getJson("/api/data-feeder/imports/$second/rows?client=acme&status=valid")->json('items'))->keyBy('rowNumber');
        $this->assertStringContainsString('Replaces the stored values (sales)', $replacing[6]['warnings'][0]);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$second/confirm?client=acme", ['previewHash' => $p->json('previewHash')])
            ->assertOk()->assertJsonPath('counts.imported', 2);

        $this->assertDatabaseHas('marketplace_daily_metrics', ['date' => '2026-10-02', 'sales' => '250.0000', 'import_batch_id' => $second]);
        $this->assertDatabaseHas('marketplace_daily_metrics', ['date' => '2026-10-01', 'import_batch_id' => $first]);
        $this->assertDatabaseCount('marketplace_daily_metrics', 3);
    }

    public function test_a_committed_report_can_be_uploaded_again(): void
    {
        $file = fn () => $this->scale([['date' => '2026-10-01', 'sales' => 100]]);
        $id = $this->upload($this->lead, $file(), ['market' => 'US'])->json('id');
        $hash = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->json('previewHash');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $hash])->assertOk();
        // A second confirm of the same batch is refused too
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $hash])->assertStatus(409);

        // The same report again is accepted (it overrides the stored days): unchanged rows are skipped
        $stored = Storage::disk('local')->path(DB::table('import_batches')->where('id', $id)->value('stored_path'));
        $copy = tempnam(sys_get_temp_dir(), 'zl').'.xlsx';
        copy($stored, $copy);
        $again = $this->upload($this->lead, new UploadedFile($copy, 'renamed.xlsx', null, null, true), ['market' => 'US'])->assertCreated()->json('id');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$again/preview?client=acme", [])
            ->assertOk()->assertJsonPath('counts.valid', 0)->assertJsonPath('counts.identical', 1);
    }

    public function test_stale_previews_cannot_be_confirmed(): void
    {
        $id = $this->upload($this->lead, $this->scale([['date' => '2026-10-01', 'sales' => 100]]), ['market' => 'US'])->json('id');
        $old = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->json('previewHash');
        // Changing an option re-validates and gives a new fingerprint
        $new = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", ['market' => 'UK'])->json('previewHash');
        $this->assertNotSame($old, $new);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $old])->assertStatus(409);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $new])->assertOk();
        $this->assertDatabaseHas('marketplace_daily_metrics', ['market' => 'UK', 'currency' => 'GBP']);
    }

    public function test_missing_and_ambiguous_mappings_are_explained(): void
    {
        // CSV without PPC clicks and with two "Sales" columns
        $csv = "Date,Sales,Sales,Units,PPC Cost,PPC Sales,PPC Orders,PPC Units,PPC Impressions\n2026-10-01,10,11,1,1,1,1,1,1\n";
        $res = $this->upload($this->lead, $this->csvFile($csv), ['source' => 'generic', 'market' => 'US'])->assertCreated();
        $fields = collect($res->json('fields'))->keyBy('key');
        $this->assertNull($fields['sales']['column'], 'ambiguous columns are not auto-mapped');

        $id = $res->json('id');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])
            ->assertStatus(422)->assertJsonValidationErrors(['mapping.sales', 'mapping.ppc_clicks']);
        // The same column cannot feed two fields
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", ['mapping' => ['sales' => 1, 'ppc_clicks' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors(['mapping.ppc_clicks']);
        // Mapping is a patch: choose the right Sales column and a column for clicks
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", ['mapping' => ['sales' => 1, 'ppc_clicks' => 2]])
            ->assertOk()->assertJsonPath('counts.valid', 1)
            ->assertJsonPath('fields.2.column', 1);
        // null unmaps a field again
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", ['mapping' => ['ppc_clicks' => null]])
            ->assertStatus(422)->assertJsonValidationErrors(['mapping.ppc_clicks']);
        // Daily metrics need a marketplace
        $id2 = $this->upload($this->lead, $this->scale([['date' => '2026-10-01', 'sales' => 1]], 'b.xlsx'))->json('id');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id2/preview?client=acme", [])->assertStatus(422)->assertJsonValidationErrors(['market']);
    }

    public function test_invalid_values_dates_currencies_and_markets(): void
    {
        $csv = implode("\n", [
            'Country,Currency,Period Start,Period End,Sales,Units,Advertising Cost,Net Profit',
            'Germany (EUR),EUR,2026-09-30,2026-10-13,"1,234.50",10,100,50',
            'Sweden (SEK),EUR,2026-09-30,2026-10-13,500,5,10,5',
            'Atlantis,EUR,2026-09-30,2026-10-13,1,1,1,1',
            'France,XYZ,2026-09-30,2026-10-13,1,1,1,1',
            'Spain,EUR,03/04/2026,2026-10-13,1,1,1,1',
            'Italy,EUR,2026-10-13,2026-09-30,1,1,1,1',
            'Netherlands,EUR,2026-09-30,2026-10-13,"12,5",1,1,1',
            'Belgium,EUR,2026-09-30,2026-10-13,1,1.5,1,1',
        ]);
        $id = $this->upload($this->lead, $this->csvFile($csv, 'sellerboard.csv'), ['importType' => 'marketplace_period_metrics', 'source' => 'sellerboard'])->json('id');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.valid', 2)->assertJsonPath('counts.rejected', 6);
        $rows = collect($this->as($this->lead)->getJson("/api/data-feeder/imports/$id/rows?client=acme")->json('items'))->keyBy('rowNumber');
        $this->assertSame('1234.5', $rows[2]['values']['sales']);
        $this->assertStringContainsString('no conversion', $rows[3]['warnings'][0]);
        $this->assertStringContainsString('not a recognised Amazon marketplace', $rows[4]['errors'][0]);
        $this->assertStringContainsString('not a supported currency', $rows[5]['errors'][0]);
        $this->assertStringContainsString('ambiguous', $rows[6]['errors'][0]);
        $this->assertStringContainsString('ends before it starts', $rows[7]['errors'][0]);
        $this->assertStringContainsString('decimal separator', $rows[8]['errors'][0]);
        $this->assertStringContainsString('whole number', $rows[9]['errors'][0]);
    }

    public function test_unsupported_and_unsafe_files_are_rejected(): void
    {
        $bad = [
            $this->csvFile("PK\x03\x04binary", 'sneaky.csv'),
            $this->csvFile("A,B\n\xFF\xFE\x00bad", 'latin.csv'),
            $this->csvFile("A,B\n".mb_convert_encoding("Caf\u{00E9},1", 'ISO-8859-1', 'UTF-8'), 'latin1.csv'),
            $this->csvFile('not really a workbook', 'fake.xlsx'),
            $this->csvFile('old', 'legacy.xls'),
            $this->csvFile('<?php echo 1;', 'shell.php'),
            $this->macroXlsx(),
            $this->csvFile('', 'empty.csv'),
        ];
        foreach ($bad as $file) {
            $this->upload($this->lead, $file)->assertStatus(422)->assertJsonValidationErrors(['file']);
        }
        $this->assertDatabaseCount('import_batches', 0);
    }

    public function test_error_report_neutralises_formulas_and_files_stay_private(): void
    {
        $catalog = $this->makeCatalog($this->client);
        $csv = "ASIN,Unit Cost,Currency,Effective From,Notes\n{$catalog['a']->asin},8,USD,2026-01-01,ok\nB0NOPE0000,9,USD,2026-01-01,\"=HYPERLINK(\"\"http://evil\"\")\"\n";
        $res = $this->upload($this->lead, $this->csvFile($csv, '../../etc/passwd.csv'), ['importType' => 'product_costs', 'source' => 'generic'])->assertCreated();
        $id = $res->json('id');
        $this->assertSame('passwd.csv', $res->json('filename'));
        $stored = DB::table('import_batches')->where('id', $id)->value('stored_path');
        $this->assertMatchesRegularExpression('#^imports/\d+/[0-9a-f-]{36}\.csv$#', $stored);

        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()->assertJsonPath('counts.rejected', 1);
        $csvOut = $this->as($this->lead)->get("/api/data-feeder/imports/$id/errors.csv?client=acme")->assertOk()->getContent();
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://evil\"\")\"", $csvOut);
        $this->assertStringNotContainsString(',=HYPERLINK', $csvOut);

        $this->as($this->lead)->get("/api/data-feeder/imports/$id/file?client=acme")->assertOk()->assertHeader('content-disposition');
    }

    public function test_retry_resets_a_batch_for_revalidation(): void
    {
        $id = $this->upload($this->analyst, $this->scale([['date' => '2026-10-01', 'sales' => 100]]), ['market' => 'US'])->json('id');
        $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk();
        DB::table('import_batches')->where('id', $id)->update(['status' => 'failed', 'error_summary' => 'The import failed']);
        $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/retry?client=acme")->assertOk()->assertJsonPath('status', 'uploaded')->assertJsonPath('counts.total', 0);
        $this->assertDatabaseCount('import_rows', 0);
        $this->assertDatabaseHas('audit_events', ['event' => 'import.retried']);
    }

    public function test_roles_and_tenant_isolation_for_imports(): void
    {
        $other = $this->makeClient('other', ['US']);
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $otherLead = $this->makeUser(Role::TeamLead, [$other]);
        $id = $this->upload($this->lead, $this->scale([['date' => '2026-10-01', 'sales' => 100]]), ['market' => 'US'])->json('id');

        $this->as($viewer)->getJson('/api/data-feeder/imports?client=acme')->assertForbidden();
        $this->as($viewer)->getJson('/api/data-feeder/meta')->assertForbidden();
        $this->upload($viewer, $this->scale([['date' => '2026-10-01', 'sales' => 1]]), ['market' => 'US'])->assertForbidden();
        // Uploading into a client you are not assigned to
        $this->upload($this->analyst, $this->scale([['date' => '2026-10-01', 'sales' => 1]]), ['market' => 'US'], 'other')->assertForbidden();
        // Another tenant's batch id: not found, whatever the client parameter says
        foreach (["/api/data-feeder/imports/$id?client=other", "/api/data-feeder/imports/$id/rows?client=other", "/api/data-feeder/imports/$id/errors.csv?client=other", "/api/data-feeder/imports/$id/file?client=other"] as $url) {
            $this->as($otherLead)->get($url, ['Accept' => 'application/json'])->assertNotFound();
        }
        $this->as($otherLead)->postJson("/api/data-feeder/imports/$id/preview?client=other", [])->assertNotFound();
        $this->as($otherLead)->getJson("/api/data-feeder/imports/$id?client=acme")->assertForbidden();
        $this->as($otherLead)->getJson('/api/data-feeder/imports?client=other')->assertOk()->assertJsonPath('total', 0);
        $this->as($this->analyst)->getJson('/api/data-feeder/imports?client=acme')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.status', 'uploaded');
    }
}
