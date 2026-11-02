<?php

namespace App\Services\DataFeeder;

use App\Models\Client;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The product catalog maintained by hand or from catalog files (until the SP-API integration
 * exists). Policy (docs/data-feeder.md):
 * - a product is identified by its ASIN within the client; a parent ASIN that is not in the
 *   catalog yet is created as a parent row (titled from the file, else "Parent <ASIN>");
 * - imports only add: new products and missing marketplace listings. A stored product whose
 *   values differ is a conflict and is never overwritten; it is corrected with the edit form;
 * - an unknown price is stored as NULL, never as 0.
 *
 * A record is ['asin', 'title', 'sku', 'parent_asin', 'parent_title', 'brand', 'category',
 * 'image_url', 'launch_date', 'listings' => [marketplace => price|null]].
 */
class CatalogService
{
    /** Product columns a record may set (null in a record = "not given", never "clear") */
    public const FIELDS = ['title', 'sku', 'parent_asin', 'brand', 'category', 'image_url', 'launch_date'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Stored products with their listings, keyed by ASIN.
     *
     * @param  list<string>  $asins
     * @return array<string, array{product: Product, listings: array<string, ?string>}>
     */
    public function stored(int $clientId, array $asins, bool $lock = false): array
    {
        $q = Product::query()->where('client_id', $clientId)->whereIn('asin', array_values(array_unique($asins)));
        $out = [];
        foreach (($lock ? $q->lockForUpdate() : $q)->get() as $p) {
            $out[$p->asin] = [
                'product' => $p,
                'listings' => DB::table('product_marketplaces')->where('product_id', $p->id)->pluck('price', 'marketplace')->all(),
            ];
        }

        return $out;
    }

    /** @return list<string> fields given in the record that differ from what is stored */
    public static function differences(array $record, ?array $stored): array
    {
        if (! $stored) {
            return [];
        }
        $p = $stored['product'];
        if ($p->is_parent) {
            return ['ASIN (stored as a parent ASIN)'];
        }
        $diff = [];
        foreach (self::FIELDS as $f) {
            if (($record[$f] ?? null) === null) {
                continue;
            }
            $current = $f === 'launch_date' ? $p->launch_date?->toDateString() : $p->{$f};
            if ((string) $current !== (string) $record[$f]) {
                $diff[] = $f;
            }
        }
        foreach ($record['listings'] as $mp => $price) {
            $current = $stored['listings'][$mp] ?? null;
            if ($price !== null && array_key_exists($mp, $stored['listings'])
                && ($current === null || bccomp((string) $price, (string) $current, 2) !== 0)) {
                $diff[] = "price $mp";
            }
        }

        return $diff;
    }

    /** @return list<string> marketplaces in the record the stored product is not listed in */
    public static function missingListings(array $record, ?array $stored): array
    {
        return array_values(array_diff(array_keys($record['listings']), array_keys($stored['listings'] ?? [])));
    }

    /** Price as stored (2 decimals), or null when unknown */
    public static function price(mixed $price): ?string
    {
        return $price === null || $price === '' ? null : number_format(round((float) $price, 2), 2, '.', '');
    }

    /**
     * Add a product and/or its missing listings. Existing values are never changed here.
     *
     * @throws ValidationException when the record cannot be stored as given
     */
    public function add(Client $client, array $record, ?User $user, string $via = 'manual', ?ImportBatch $batch = null): Product
    {
        $this->assertListable($client, $record);

        return DB::transaction(function () use ($client, $record, $user, $via, $batch) {
            $stored = $this->stored($client->id, [$record['asin']], true)[$record['asin']] ?? null;
            if ($stored && $stored['product']->is_parent) {
                throw ValidationException::withMessages(['asin' => "{$record['asin']} is already a parent ASIN in this catalog."]);
            }
            $this->ensureParent($client, $record);

            $product = $stored['product'] ?? Product::create([
                'client_id' => $client->id,
                'asin' => $record['asin'],
                'is_parent' => false,
                'title' => $record['title'],
                'sku' => $record['sku'] ?? null,
                'parent_asin' => $record['parent_asin'] ?? null,
                'brand' => $record['brand'] ?? null,
                'category' => $record['category'] ?? 'other',
                'image_url' => $record['image_url'] ?? null,
                'launch_date' => $record['launch_date'] ?? null,
            ]);
            $added = self::missingListings($record, $stored);
            foreach ($added as $mp) {
                DB::table('product_marketplaces')->insert([
                    'product_id' => $product->id, 'marketplace' => $mp, 'price' => self::price($record['listings'][$mp]),
                    'active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $this->audit->log($client->id, $user, $stored ? 'product.listings_added' : 'product.created', 'product', $product->id, null,
                ['asin' => $product->asin, 'title' => $product->title, 'listings' => array_intersect_key($record['listings'], array_flip($added))],
                ['via' => $via, 'importBatchId' => $batch?->id]);

            return $product;
        });
    }

    /**
     * Edit a product: fields given in $data replace the stored ones (null clears an optional
     * field), listings given are added or re-priced. Listings are never removed here.
     */
    public function update(Client $client, Product $product, array $data, User $user): Product
    {
        $record = ['asin' => $product->asin, 'listings' => $data['listings'] ?? []] + $data;
        $this->assertListable($client, $record);

        return DB::transaction(function () use ($client, $product, $data, $record, $user) {
            $before = $product->only(self::FIELDS) + ['listings' => $this->stored($client->id, [$product->asin], true)[$product->asin]['listings']];
            if (array_key_exists('parent_asin', $data) && $data['parent_asin'] !== null) {
                $this->ensureParent($client, $record);
            }
            $product->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            $product->category ??= 'other';
            $product->save();
            foreach ($record['listings'] as $mp => $price) {
                DB::table('product_marketplaces')->updateOrInsert(
                    ['product_id' => $product->id, 'marketplace' => $mp],
                    ['price' => self::price($price), 'active' => true, 'updated_at' => now()] + (array_key_exists($mp, $before['listings']) ? [] : ['created_at' => now()]),
                );
            }
            $after = $product->only(self::FIELDS) + ['listings' => $this->stored($client->id, [$product->asin])[$product->asin]['listings']];
            $this->audit->log($client->id, $user, 'product.updated', 'product', $product->id, $before, $after, ['via' => 'manual']);

            return $product;
        });
    }

    private function assertListable(Client $client, array $record): void
    {
        $errors = [];
        foreach (array_keys($record['listings']) as $mp) {
            if (! in_array($mp, $client->marketplaceCodes(), true)) {
                $errors["listings.$mp"] = "{$client->name} does not sell in $mp.";
            }
        }
        if (($record['parent_asin'] ?? null) !== null && $record['parent_asin'] === $record['asin']) {
            $errors['parentAsin'] = 'A product cannot be its own parent.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Create the parent row when the catalog does not have it yet */
    private function ensureParent(Client $client, array $record): void
    {
        $asin = $record['parent_asin'] ?? null;
        if ($asin === null) {
            return;
        }
        $parent = Product::query()->where('client_id', $client->id)->where('asin', $asin)->lockForUpdate()->first();
        if ($parent && ! $parent->is_parent) {
            throw ValidationException::withMessages(['parentAsin' => "Parent ASIN $asin is a sellable product in this catalog, not a parent."]);
        }
        if (! $parent) {
            Product::create([
                'client_id' => $client->id, 'asin' => $asin, 'is_parent' => true,
                'title' => $record['parent_title'] ?? "Parent $asin", 'brand' => $record['brand'] ?? null, 'category' => $record['category'] ?? 'other',
            ]);
        }
    }
}
