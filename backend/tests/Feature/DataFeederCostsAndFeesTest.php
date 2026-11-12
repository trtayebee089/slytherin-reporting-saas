<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

class DataFeederCostsAndFeesTest extends ApiTestCase
{
    use ImportFiles;

    private Client $client;

    private User $lead;

    private array $cat;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US', 'CA']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
        $this->cat = $this->makeCatalog($this->client, 'B0TEST', ['US', 'CA']);
    }

    private function cost(array $body, ?User $as = null)
    {
        return $this->as($as ?? $this->lead)->postJson('/api/data-feeder/cogs?client=acme', $body + ['asin' => $this->cat['a']->asin, 'marketplace' => 'US', 'currency' => 'USD']);
    }

    private function profitCogs(string $from, string $to, string $mp = 'US'): float
    {
        $res = $this->as($this->lead)->getJson("/api/profit?client=acme&marketplace=$mp&from=$from&to=$to&compare=none")->assertOk();

        return collect($res->json('waterfall'))->firstWhere('key', 'cogs')['value'];
    }

    public function test_effective_dated_cogs_keep_history_and_drive_profit(): void
    {
        // 10 units sold each day; the source reported COGS of 25.00 per row
        foreach (['2026-03-01', '2026-03-14', '2026-03-15', '2026-03-20'] as $d) {
            $this->metric($this->cat['a'], 'US', $d, ['units' => 10, 'cogs' => 25]);
        }
        // Before any manual cost: source-reported COGS
        $this->assertEquals(100, $this->profitCogs('2026-03-01', '2026-03-31'));

        $this->cost(['unitCost' => 8, 'effectiveFrom' => '2026-01-01'])->assertCreated()->assertJsonPath('unitCost', 8)->assertJsonPath('active', true);
        $this->cost(['unitCost' => 9.25, 'effectiveFrom' => '2026-03-15'])->assertCreated();

        // Before 15 March: $8.00/unit; from 15 March: $9.25/unit; replaces (not adds to) the reported 25.00
        $this->assertEquals(160, $this->profitCogs('2026-03-01', '2026-03-14'));
        $this->assertEquals(185, $this->profitCogs('2026-03-15', '2026-03-28'));
        $this->assertEquals(345, $this->profitCogs('2026-03-01', '2026-03-31'));

        // Correcting the March cost needs a reason and keeps the old version
        $this->cost(['unitCost' => 9.5, 'effectiveFrom' => '2026-03-15'])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->cost(['unitCost' => 9.5, 'effectiveFrom' => '2026-03-15', 'reason' => 'Supplier invoice corrected'])->assertCreated();
        $this->assertEquals(190, $this->profitCogs('2026-03-15', '2026-03-28'));
        $this->assertEquals(160, $this->profitCogs('2026-03-01', '2026-03-14'), 'earlier periods keep their cost');

        $history = $this->as($this->lead)->getJson("/api/data-feeder/cogs/{$this->cat['a']->asin}?client=acme")->assertOk();
        $this->assertSame([9.5, 9.25, 8.0], array_map('floatval', array_column($history->json('entries'), 'unitCost')));
        $this->assertFalse($history->json('entries.1.active'));
        $this->assertSame('cogs.corrected', $history->json('audit.0.event'));
        $this->assertEquals(9.25, $history->json('audit.0.before.unitCost'));
        $this->assertEquals(9.5, $history->json('audit.0.after.unitCost'));
    }

    public function test_marketplace_costs_win_over_default_usd_costs_and_currency_rules(): void
    {
        $this->metric($this->cat['a'], 'CA', '2026-03-10', ['units' => 10, 'cogs' => 0]);
        // Default cost in USD, converted with the fixed CA rate (0.73) into CAD
        $this->cost(['marketplace' => null, 'unitCost' => 7.30, 'effectiveFrom' => '2026-01-01'])->assertCreated();
        $this->assertEquals(100, $this->profitCogs('2026-03-01', '2026-03-31', 'CA'));
        // A CA-specific cost (in CAD) wins
        $this->cost(['marketplace' => 'CA', 'currency' => 'CAD', 'unitCost' => 12, 'effectiveFrom' => '2026-02-01'])->assertCreated();
        $this->assertEquals(120, $this->profitCogs('2026-03-01', '2026-03-31', 'CA'));

        $this->cost(['marketplace' => 'CA', 'currency' => 'USD', 'unitCost' => 1, 'effectiveFrom' => '2026-02-02'])->assertStatus(422)->assertJsonValidationErrors(['currency']);
        $this->cost(['marketplace' => null, 'currency' => 'CAD', 'unitCost' => 1, 'effectiveFrom' => '2026-02-02'])->assertStatus(422)->assertJsonValidationErrors(['currency']);
        $this->cost(['marketplace' => 'UK', 'currency' => 'GBP', 'unitCost' => 1, 'effectiveFrom' => '2026-02-02'])->assertStatus(422);
        $this->cost(['unitCost' => -1, 'effectiveFrom' => '2026-02-02'])->assertStatus(422)->assertJsonValidationErrors(['unitCost']);
    }

    public function test_missing_cogs_is_flagged_not_invented(): void
    {
        $this->metric($this->cat['a'], 'US', '2026-03-10', ['units' => 10, 'cogs' => 0]);
        $this->metric($this->cat['b'], 'US', '2026-03-10', ['units' => 5, 'cogs' => 40]);
        $this->metric($this->cat['s'], 'US', '2026-03-10', ['units' => 2, 'cogs' => 0]);
        $this->cost(['asin' => $this->cat['s']->asin, 'unitCost' => 3, 'effectiveFrom' => '2026-01-01'])->assertCreated();

        $res = $this->as($this->lead)->getJson('/api/profit?client=acme&marketplace=US&from=2026-03-01&to=2026-03-31&compare=none')->assertOk();
        $res->assertJsonPath('cogsCoverage', ['manualUnits' => 2, 'reportedUnits' => 5, 'missingUnits' => 10, 'missingAsins' => [$this->cat['a']->asin]]);

        $list = $this->as($this->lead)->getJson('/api/data-feeder/cogs?client=acme&marketplace=US&status=unconfigured')->assertOk();
        $this->assertEqualsCanonicalizing([$this->cat['a']->asin, $this->cat['b']->asin], array_column($list->json('items'), 'asin'));
        $this->as($this->lead)->getJson('/api/data-feeder/cogs?client=acme&search=standalone')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('items.0.status', 'partial')->assertJsonPath('items.0.costs.0.unitCost', 3);
    }

    public function test_cogs_import_creates_versions_and_never_overwrites_manual_costs(): void
    {
        $this->cost(['unitCost' => 8, 'effectiveFrom' => '2026-01-01'])->assertCreated();
        $csv = "ASIN,Marketplace,Unit Cost,Currency,Effective From\n"
            ."{$this->cat['a']->asin},US,8,USD,2026-01-01\n"     // identical to the manual cost
            ."{$this->cat['a']->asin},US,8.5,USD,2026-02-01\n"   // new version
            ."{$this->cat['b']->asin},,6,USD,2026-01-01\n"       // default cost
            ."SKU-UNKNOWN0,US,6,USD,2026-01-01\n";
        $res = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'product_costs', 'source' => 'generic', 'file' => $this->csvFile($csv, 'cogs.csv')])->assertCreated();
        $id = $res->json('id');
        $p = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk();
        $p->assertJsonPath('counts.valid', 2)->assertJsonPath('counts.identical', 1)->assertJsonPath('counts.rejected', 1);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $p->json('previewHash')])->assertOk()->assertJsonPath('counts.imported', 2);

        $entries = $this->as($this->lead)->getJson("/api/data-feeder/cogs/{$this->cat['a']->asin}?client=acme")->json('entries');
        $this->assertSame(['import', 'manual'], array_column($entries, 'source'));
        $this->assertSame((string) $id, $entries[0]['importBatchId']);
    }

    public function test_cogs_import_without_an_effective_date_applies_to_all_dates(): void
    {
        // ASIN + COGs only, as many cost sheets are kept
        $csv = "ASIN,COGs\n{$this->cat['a']->asin},7.25\n";
        $res = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'product_costs', 'source' => 'generic', 'file' => $this->csvFile($csv, 'cogs-undated.csv')])->assertCreated();
        $id = $res->json('id');
        $p = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.valid', 1)->assertJsonPath('counts.rejected', 0);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $p->json('previewHash')])->assertOk()->assertJsonPath('counts.imported', 1);

        $entries = $this->as($this->lead)->getJson("/api/data-feeder/cogs/{$this->cat['a']->asin}?client=acme")->json('entries');
        $this->assertSame('2000-01-01', $entries[0]['effectiveFrom']);
        $this->assertEquals(7.25, $entries[0]['unitCost']);
    }

    private function fee(array $body = [], string $method = 'POST', string $url = '/api/data-feeder/fees?client=acme', ?User $as = null)
    {
        return $this->as($as ?? $this->lead)->json($method, $url, $body + [
            'market' => 'US', 'category' => 'awd_storage_fee', 'periodStart' => '2026-09-30', 'periodEnd' => '2026-10-13',
            'amount' => 2067.32, 'currency' => 'USD', 'notes' => 'From Scale Insights fee screen',
        ]);
    }

    public function test_fee_entries_are_versioned_audited_and_duplicates_need_confirmation(): void
    {
        $first = $this->fee()->assertCreated()->assertJsonPath('version', 1)->assertJsonPath('coveredByAsinFacts', false);
        $entryId = $first->json('entryId');

        // Same fee again: warn, do not discard; confirming records it as a separate charge
        $this->fee()->assertStatus(409)->assertJsonPath('statusCode', 409);
        $this->fee(['confirmDuplicate' => true])->assertCreated();
        // Same amount with a different reference is not a duplicate
        $this->fee(['reference' => 'SETTLEMENT-2'])->assertCreated();

        // Correction: reason required, new version, old one kept
        $this->fee(['amount' => 2100], 'PUT', "/api/data-feeder/fees/$entryId?client=acme")->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->fee(['amount' => 2100, 'reason' => 'Amount on the invoice'], 'PUT', "/api/data-feeder/fees/$entryId?client=acme")
            ->assertOk()->assertJsonPath('version', 2)->assertJsonPath('entryId', $entryId)->assertJsonPath('amount', 2100);
        $history = $this->as($this->lead)->getJson("/api/data-feeder/fees/$entryId?client=acme")->assertOk();
        $this->assertSame(['active', 'superseded'], array_column($history->json('versions'), 'status'));
        $this->assertSame('fee.corrected', $history->json('audit.0.event'));

        $this->as($this->lead)->postJson("/api/data-feeder/fees/$entryId/void?client=acme", ['reason' => 'Entered on the wrong client'])->assertOk()->assertJsonPath('status', 'void');
        $list = $this->as($this->lead)->getJson('/api/data-feeder/fees?client=acme&market=US&from=2026-10-01&to=2026-10-31')->assertOk();
        $list->assertJsonPath('total', 2)->assertJsonPath('totals.0.total', 4134.64);
        $this->fee(['amount' => 1, 'reason' => 'x x x'], 'PUT', "/api/data-feeder/fees/$entryId?client=acme")->assertStatus(409);
    }

    public function test_fee_validation(): void
    {
        $this->fee(['category' => 'inbound_placement_fee', 'market' => 'UK', 'currency' => 'GBP'])->assertStatus(422)->assertJsonValidationErrors(['category']);
        $this->fee(['amount' => 0])->assertStatus(422)->assertJsonValidationErrors(['amount']);
        $this->fee(['amount' => -50, 'category' => 'reimbursement'])->assertCreated()->assertJsonPath('amount', -50);
        $this->fee(['periodEnd' => '2026-09-01'])->assertStatus(422)->assertJsonValidationErrors(['periodEnd']);
        $this->fee(['currency' => 'XYZ'])->assertStatus(422);
        $this->fee(['market' => 'ZZ'])->assertStatus(422);
        $this->fee(['category' => 'referral_fee'])->assertCreated()->assertJsonPath('coveredByAsinFacts', true);
    }

    public function test_cogs_and_fees_permissions_and_tenant_isolation(): void
    {
        $other = $this->makeClient('other', ['US']);
        $otherCat = $this->makeCatalog($other, 'B0OTHR');
        $analyst = $this->makeUser(Role::Analyst, [$this->client]);
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $entryId = $this->fee()->json('entryId');

        // Analysts read, but cannot change costs or fees; client viewers see nothing
        $this->as($analyst)->getJson('/api/data-feeder/cogs?client=acme')->assertOk();
        $this->cost(['unitCost' => 1, 'effectiveFrom' => '2026-01-01'], $analyst)->assertForbidden();
        $this->fee([], 'POST', '/api/data-feeder/fees?client=acme', $analyst)->assertForbidden();
        $this->as($viewer)->getJson('/api/data-feeder/cogs?client=acme')->assertForbidden();
        $this->as($viewer)->getJson('/api/data-feeder/fees?client=acme')->assertForbidden();

        // Another client's product or fee cannot be reached through this client
        $this->cost(['asin' => $otherCat['a']->asin, 'unitCost' => 1, 'effectiveFrom' => '2026-01-01'])->assertNotFound();
        $this->as($this->lead)->getJson("/api/data-feeder/cogs/{$otherCat['a']->asin}?client=acme")->assertNotFound();
        $this->cost(['unitCost' => 1, 'effectiveFrom' => '2026-01-01'], null);
        $this->as($this->lead)->getJson('/api/data-feeder/cogs?client=other')->assertForbidden();

        $otherLead = $this->makeUser(Role::TeamLead, [$other]);
        $this->as($otherLead)->getJson("/api/data-feeder/fees/$entryId?client=other")->assertNotFound();
        $this->fee(['amount' => 1, 'reason' => 'hijack'], 'PUT', "/api/data-feeder/fees/$entryId?client=other", $otherLead)->assertNotFound();
        $this->as($otherLead)->postJson("/api/data-feeder/fees/$entryId/void?client=other", ['reason' => 'hijack'])->assertNotFound();
        $this->assertDatabaseHas('amazon_fee_entries', ['root_id' => $entryId, 'status' => 'active', 'version' => 1]);
    }
}
