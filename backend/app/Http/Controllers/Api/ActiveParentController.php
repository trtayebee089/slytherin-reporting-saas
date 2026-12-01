<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Services\Targets\ActiveParentList;
use Illuminate\Http\JsonResponse;

/** The client's active parent list for the Target Planner (client-scoped: ?client=…) */
class ActiveParentController extends Controller
{
    public function __construct(private readonly ActiveParentList $list) {}

    /** GET /report-parents → { items: { asin, title, label, children }[] } */
    public function index(ClientScopedRequest $request): JsonResponse
    {
        return response()->json(['items' => $this->list->parents($request->client())]);
    }

    /** PUT /report-parents { items: { asin, title? }[] } replaces the list (empty = every parent) */
    public function save(ClientScopedRequest $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:500'],
            'items.*.asin' => ['required', 'string', 'regex:/^[A-Za-z0-9]{10}$/'],
            'items.*.title' => ['nullable', 'string', 'max:500'],
        ], ['items.*.asin.regex' => 'An ASIN is 10 letters or digits.']);

        return response()->json(['items' => $this->list->save($request->client(), $data['items'], $request->user())]);
    }
}
