<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Http\Requests\CreateNoteRequest;
use App\Http\Requests\ProductsRequest;
use App\Http\Requests\ReportRequest;
use App\Http\Requests\SaveProductRequest;
use App\Models\Product;
use App\Services\Collaboration\ActivityLogger;
use App\Services\DataFeeder\CatalogService;
use App\Services\Reporting\ProductService;
use Illuminate\Http\JsonResponse;

class ProductController extends Controller
{
    /** The editable catalog record (CatalogProduct) */
    private function catalogRecord(CatalogService $catalog, Product $p): array
    {
        $listings = $catalog->stored($p->client_id, [$p->asin])[$p->asin]['listings'];

        return [
            'asin' => $p->asin,
            'title' => $p->title,
            'sku' => $p->sku,
            'parentAsin' => $p->parent_asin,
            'brand' => $p->brand,
            'category' => $p->category,
            'imageUrl' => $p->image_url,
            'launchDate' => $p->launch_date?->toDateString(),
            'listings' => (object) array_map(fn ($price) => $price === null ? null : (float) $price, $listings),
        ];
    }

    private function sellable(ClientScopedRequest $request, string $asin): Product
    {
        // Scoped to the client: another client's ASIN is simply "not found"
        $product = Product::query()->where('client_id', $request->client()->id)->where('is_parent', false)->where('asin', strtoupper($asin))->first();
        abort_if(! $product, 404, 'Product not found');

        return $product;
    }

    /** POST /products → CatalogProduct (201); 409 when the ASIN is already in the catalog */
    public function store(SaveProductRequest $request, CatalogService $catalog): JsonResponse
    {
        $client = $request->client();
        $record = $request->record() + array_fill_keys(CatalogService::FIELDS, null) + ['parent_title' => null];
        abort_if(Product::query()->where('client_id', $client->id)->where('asin', $record['asin'])->exists(), 409,
            "{$record['asin']} is already in this client's catalog. Edit it instead.");

        return response()->json($this->catalogRecord($catalog, $catalog->add($client, $record, $request->user())), 201);
    }

    /** GET /products/:asin/catalog → CatalogProduct */
    public function catalog(ClientScopedRequest $request, CatalogService $catalog, string $asin): JsonResponse
    {
        return response()->json($this->catalogRecord($catalog, $this->sellable($request, $asin)));
    }

    /** PATCH /products/:asin → CatalogProduct */
    public function update(SaveProductRequest $request, CatalogService $catalog, string $asin): JsonResponse
    {
        $product = $catalog->update($request->client(), $this->sellable($request, $asin), $request->record(), $request->user());

        return response()->json($this->catalogRecord($catalog, $product->refresh()));
    }

    /** GET /products */
    public function index(ProductsRequest $request, ProductService $service): JsonResponse
    {
        return response()->json($service->products($request->report()));
    }

    /** GET /products/:asin */
    public function show(ReportRequest $request, ProductService $service, string $asin): JsonResponse
    {
        $detail = $service->detail($request->report(), $asin);
        abort_if($detail === null, 404, 'Product not found');

        return response()->json($detail);
    }

    /** POST /products/:asin/notes → ProductNote (201) */
    public function storeNote(CreateNoteRequest $request, ProductService $service, ActivityLogger $activity, string $asin): JsonResponse
    {
        $client = $request->client();
        // Scoped to the client: another client's ASIN is simply "not found"
        $product = Product::query()
            ->where('client_id', $client->id)
            ->where('is_parent', false)
            ->where('asin', strtoupper($asin))
            ->first();
        abort_if(! $product, 404, 'Product not found');

        $note = $service->addNote($client, $product, $request->user(), $request->validated('body'));
        $activity->log($client, $request->user(), 'added a note to', $product->shortTitle(), 'i-lucide-sticky-note');

        return response()->json($note, 201);
    }
}
