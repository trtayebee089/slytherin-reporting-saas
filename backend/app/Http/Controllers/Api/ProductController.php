<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateNoteRequest;
use App\Http\Requests\ProductsRequest;
use App\Http\Requests\ReportRequest;
use App\Models\Product;
use App\Services\Collaboration\ActivityLogger;
use App\Services\Reporting\ProductService;
use Illuminate\Http\JsonResponse;

class ProductController extends Controller
{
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
