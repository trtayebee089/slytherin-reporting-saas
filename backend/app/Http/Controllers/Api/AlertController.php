<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AlertBulkRequest;
use App\Http\Requests\AlertRuleRequest;
use App\Http\Requests\AlertsRequest;
use App\Http\Requests\AlertUpdateRequest;
use App\Services\Collaboration\AlertService;
use Illuminate\Http\JsonResponse;

class AlertController extends Controller
{
    /** GET /alerts */
    public function index(AlertsRequest $request, AlertService $service): JsonResponse
    {
        return response()->json($service->list($request->report(50)));
    }

    /** PATCH /alerts/:id → AlertItem */
    public function update(AlertUpdateRequest $request, AlertService $service, string $id): JsonResponse
    {
        $items = $service->update($request->client(), [$id], $request->patch(), $request->user());
        abort_if(! $items, 404, 'Alert not found');

        return response()->json($items[0]);
    }

    /** POST /alerts/bulk → AlertItem[] (ids that are not this client's are ignored) */
    public function bulk(AlertBulkRequest $request, AlertService $service): JsonResponse
    {
        return response()->json($service->update($request->client(), $request->validated('ids'), $request->patch(), $request->user()));
    }

    /** GET /alerts/rules */
    public function rules(AlertService $service): JsonResponse
    {
        return response()->json($service->rules());
    }

    /** PUT /alerts/rules/:id (create or update) */
    public function saveRule(AlertRuleRequest $request, AlertService $service, string $id): JsonResponse
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id), 422, 'Invalid rule id.');

        return response()->json($service->saveRule($id, $request->validated(), $request->user()));
    }
}
