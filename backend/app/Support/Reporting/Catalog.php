<?php

namespace App\Support\Reporting;

use App\Models\Client;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * A client's catalog loaded once per request: sellable products (children and standalone),
 * parent groupings and the marketplaces/prices each product is listed in.
 */
final class Catalog
{
    /** @var Collection<int, Product> sellable products, keyed by nothing (ordered by id) */
    public readonly Collection $products;

    /** @var array<string, Product> */
    public readonly array $byAsin;

    /** @var list<array{product: Product, children: list<Product>}> */
    public readonly array $parents;

    /** @var array<int, array<string, ?float>> product id => marketplace => price (null = unknown) */
    public readonly array $prices;

    public function __construct(public readonly Client $client)
    {
        $all = Product::query()->where('client_id', $client->id)->orderBy('id')->get();
        $this->products = $all->where('is_parent', false)->values();
        $this->byAsin = $this->products->keyBy('asin')->all();

        $parents = [];
        foreach ($all->where('is_parent', true) as $parent) {
            $children = $this->products->where('parent_asin', $parent->asin)->values()->all();
            if ($children) {
                $parents[] = ['product' => $parent, 'children' => $children];
            }
        }
        $this->parents = $parents;

        $prices = [];
        $rows = \DB::table('product_marketplaces')
            ->whereIn('product_id', $this->products->pluck('id'))
            ->where('active', true)
            ->get(['product_id', 'marketplace', 'price']);
        foreach ($rows as $row) {
            $prices[$row->product_id][$row->marketplace] = $row->price === null ? null : (float) $row->price;
        }
        $this->prices = $prices;
    }

    /** @return list<string> marketplaces a product is listed in */
    public function marketplacesOf(Product $product): array
    {
        return array_keys($this->prices[$product->id] ?? []);
    }

    /** @param list<string> $mps */
    public function listedIn(Product $product, array $mps): bool
    {
        return (bool) array_intersect($this->marketplacesOf($product), $mps);
    }

    /** Listing price, or null when unknown (added by hand without a price) or not listed */
    public function price(Product $product, string $mp): ?float
    {
        return $this->prices[$product->id][$mp] ?? null;
    }

    public function find(string $asin): ?Product
    {
        return $this->byAsin[strtoupper($asin)] ?? null;
    }

    /** @return array{product: Product, children: list<Product>}|null */
    public function parent(?string $asin): ?array
    {
        foreach ($this->parents as $p) {
            if ($p['product']->asin === $asin) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Expand a comma list of parent/child ASINs to sellable product ids.
     * null = no filter; an empty array = the filter matched nothing in this client's catalog.
     *
     * @return list<int>|null
     */
    public function resolveAsins(?string $param): ?array
    {
        if ($param === null || trim($param) === '') {
            return null;
        }
        $ids = [];
        foreach (explode(',', $param) as $raw) {
            $asin = strtoupper(trim($raw));
            if ($asin === '') {
                continue;
            }
            if ($parent = $this->parent($asin)) {
                foreach ($parent['children'] as $child) {
                    $ids[$child->id] = $child->id;
                }
            } elseif ($product = $this->find($asin)) {
                $ids[$product->id] = $product->id;
            }
        }

        return array_values($ids);
    }
}
