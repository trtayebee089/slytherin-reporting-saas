<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

/** Manual product catalog: add, edit, and catalog file imports (products page). */
class ProductCatalogTest extends ApiTestCase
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

    public function test_team_lead_adds_and_edits_a_product_by_hand(): void
    {
        $res = $this->as($this->lead)->postJson('/api/products?client=acme', [
            'asin' => 'b0new00001', 'title' => 'Epoxy kit 1 gal', 'sku' => 'EK-1', 'parentAsin' => 'B0PAR00001', 'parentTitle' => 'Epoxy kits',
            'listings' => ['US' => 24.99, 'UK' => null],
        ])->assertCreated();
        $res->assertJsonPath('asin', 'B0NEW00001')->assertJsonPath('listings', ['US' => 24.99, 'UK' => null])->assertJsonPath('category', 'other');
        $this->assertDatabaseHas('products', ['client_id' => $this->client->id, 'asin' => 'B0PAR00001', 'is_parent' => true, 'title' => 'Epoxy kits']);

        // Listed, so it shows on the products page; the unknown UK price stays unknown
        $card = collect($this->as($this->lead)->getJson('/api/products?client=acme&marketplace=UK')->assertOk()->json('items'))->firstWhere('asin', 'B0NEW00001');
        $this->assertNotNull($card);
        $this->assertNull($card['price']);
        $this->assertNotNull(collect($this->as($this->lead)->getJson('/api/products/options?client=acme')->json())->firstWhere('asin', 'B0PAR00001'));

        $this->as($this->lead)->postJson('/api/products?client=acme', ['asin' => 'B0NEW00001', 'title' => 'Again', 'listings' => ['US' => null]])->assertStatus(409);
        $this->as($this->lead)->postJson('/api/products?client=acme', ['asin' => 'B0NEW00002', 'title' => 'Bad', 'listings' => ['CA' => null]])
            ->assertStatus(422)->assertJsonValidationErrors(['listings.CA']);
        $this->as($this->lead)->postJson('/api/products?client=acme', ['asin' => 'B0NEW00003', 'title' => 'Self', 'parentAsin' => 'B0NEW00003', 'listings' => ['US' => null]])
            ->assertStatus(422)->assertJsonValidationErrors(['parentAsin']);
        $this->as($this->lead)->postJson('/api/products?client=acme', ['asin' => 'TOO-SHORT', 'title' => 'X Y', 'listings' => ['US' => null]])
            ->assertStatus(422)->assertJsonValidationErrors(['asin']);

        $this->as($this->lead)->patchJson('/api/products/B0NEW00001?client=acme', ['title' => 'Epoxy kit (1 gallon)', 'listings' => ['UK' => 19.5]])
            ->assertOk()->assertJsonPath('title', 'Epoxy kit (1 gallon)')->assertJsonPath('listings.UK', 19.5)->assertJsonPath('sku', 'EK-1');
        $this->assertDatabaseHas('audit_events', ['event' => 'product.updated', 'client_id' => $this->client->id]);
        $this->as($this->lead)->getJson('/api/products/B0NEW00001/catalog?client=acme')->assertOk()->assertJsonPath('listings.US', 24.99);
    }

    public function test_roles_and_tenants_for_manual_products(): void
    {
        $other = $this->makeClient('other', ['US']);
        $this->makeCatalog($other, 'B0OTHR');
        $this->as($this->analyst)->postJson('/api/products?client=acme', ['asin' => 'B0NEW00001', 'title' => 'X Y', 'listings' => ['US' => null]])->assertForbidden();
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $this->as($viewer)->getJson('/api/products/B0NEW00001/catalog?client=acme')->assertForbidden();
        // Another client's product is "not found" here, and the other client is not accessible
        $this->as($this->lead)->patchJson('/api/products/B0OTHRA001?client=acme', ['title' => 'Mine now'])->assertNotFound();
        $this->as($this->lead)->patchJson('/api/products/B0OTHRA001?client=other', ['title' => 'Mine now'])->assertForbidden();
    }

    public function test_the_downloadable_template_maps_every_column(): void
    {
        // The template the Products and Import pages offer (frontend/public/templates)
        $template = file_get_contents(base_path('../frontend/public/templates/product-catalog-template.csv'));
        $csv = $template."B0NEW00001,Resin 1L,R-1,B0PAR00001,Resin family,Waves RX,resin,US,24.99,2025-03-01,https://example.com/r1.jpg\r\n";

        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'products', 'source' => 'generic', 'file' => $this->csvFile($csv, 'catalog.csv')])
            ->assertCreated()->assertJsonPath('headerRow', 1);
        $this->assertSame(['mapped' => 11], collect($up->json('columns'))->countBy('status')->all());

        $id = $up->json('id');
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()->assertJsonPath('counts.valid', 1);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertOk();
        $this->assertDatabaseHas('products', ['asin' => 'B0NEW00001', 'brand' => 'Waves RX', 'category' => 'resin', 'launch_date' => '2025-03-01', 'image_url' => 'https://example.com/r1.jpg']);
        $this->assertDatabaseHas('products', ['asin' => 'B0PAR00001', 'is_parent' => true, 'title' => 'Resin family']);
    }

    public function test_catalog_file_adds_products_and_never_overwrites(): void
    {
        $this->as($this->lead)->postJson('/api/products?client=acme', ['asin' => 'B0OLD00001', 'title' => 'Existing', 'listings' => ['US' => 10]])->assertCreated();
        $this->as($this->lead)->postJson('/api/products?client=acme', ['asin' => 'B0OLD00002', 'title' => 'Existing 2', 'listings' => ['US' => 10]])->assertCreated();

        $csv = "ASIN,Title,Seller SKU,Parent ASIN,Marketplace,Price,Launch Date,Image URL\n"
            ."B0NEW00001,Resin 1L,R-1,B0PAR00001,US,24.99,2025-03-01,https://example.com/r1.jpg\n"
            ."B0NEW00001,Resin 1L,R-1,B0PAR00001,UK,19.99,2025-03-01,\n"   // second marketplace of the same ASIN
            ."B0NEW00002,Pigment set,,,,,,\n"                                  // all of the client's marketplaces, no price
            ."B0OLD00001,Existing,,,US,10,,\n"                                 // identical: skipped
            ."B0OLD00002,Renamed,,,US,12,,\n"                                  // conflict: not overwritten
            ."B0NEW00003,Has price,,,,9.99,,\n"                                // price without marketplace (2 markets): rejected
            ."B0NEW00004,Bad image,,,US,,,ftp://x\n";                          // not an http(s) URL
        $up = $this->as($this->analyst)->post('/api/data-feeder/imports?client=acme', ['importType' => 'products', 'source' => 'generic', 'file' => $this->csvFile($csv, 'catalog.csv')])
            ->assertCreated();
        $fields = collect($up->json('fields'))->keyBy('key');
        foreach (['asin' => 0, 'title' => 1, 'sku' => 2, 'parent_asin' => 3, 'marketplace' => 4, 'price' => 5, 'launch_date' => 6, 'image_url' => 7] as $key => $col) {
            $this->assertSame($col, $fields[$key]['column'], $key);
        }

        $id = $up->json('id');
        $preview = $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.total', 7)->assertJsonPath('counts.valid', 3)->assertJsonPath('counts.identical', 1)->assertJsonPath('counts.conflict', 1)->assertJsonPath('counts.rejected', 2);
        $rows = collect($this->as($this->analyst)->getJson("/api/data-feeder/imports/$id/rows?client=acme&status=invalid,conflict")->json('items'))->keyBy('rowNumber');
        $this->assertStringContainsString('title', $rows[6]['errors'][0]);
        $this->assertStringContainsString('needs a marketplace', $rows[7]['errors'][0]);
        $this->assertStringContainsString('http(s) URL', $rows[8]['errors'][0]);

        $this->as($this->analyst)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertForbidden();
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed')->assertJsonPath('counts.imported', 3);

        $new = DB::table('products')->where('client_id', $this->client->id)->where('asin', 'B0NEW00001')->first();
        $this->assertSame('B0PAR00001', $new->parent_asin);
        $this->assertSame(['UK' => '19.99', 'US' => '24.99'], DB::table('product_marketplaces')->where('product_id', $new->id)->orderBy('marketplace')->pluck('price', 'marketplace')->all());
        $pigment = DB::table('products')->where('client_id', $this->client->id)->where('asin', 'B0NEW00002')->value('id');
        $this->assertSame(['UK' => null, 'US' => null], DB::table('product_marketplaces')->where('product_id', $pigment)->orderBy('marketplace')->pluck('price', 'marketplace')->all());
        $this->assertDatabaseHas('products', ['asin' => 'B0PAR00001', 'is_parent' => true, 'title' => 'Parent B0PAR00001']);
        $this->assertDatabaseHas('products', ['asin' => 'B0OLD00002', 'title' => 'Existing 2']);
        $this->assertSame('10.00', DB::table('product_marketplaces')->join('products', 'products.id', '=', 'product_marketplaces.product_id')->where('products.asin', 'B0OLD00002')->value('price'));
    }
}
