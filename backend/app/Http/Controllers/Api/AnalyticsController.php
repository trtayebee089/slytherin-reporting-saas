<?php

namespace App\Http\Controllers\Api;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\InventoryRequest;
use App\Http\Requests\ReportRequest;
use App\Http\Requests\SalesRequest;
use App\Services\Reporting\ForecastService;
use App\Services\Reporting\InventoryService;
use App\Services\Reporting\LaunchService;
use App\Services\Reporting\OverviewService;
use App\Services\Reporting\ProfitService;
use App\Services\Reporting\SalesService;
use Illuminate\Http\JsonResponse;

/** Read-only analytics endpoints. Permissions are enforced on the routes. */
class AnalyticsController extends Controller
{
    public function overview(ReportRequest $request, OverviewService $service): JsonResponse
    {
        // Profit rows of the report grid follow the Profit page's permission
        return response()->json($service->overview($request->report(), $request->user()->hasPermission(Permission::ProfitView)));
    }

    public function sales(SalesRequest $request, SalesService $service): JsonResponse
    {
        return response()->json($service->sales($request->report(), $request->validated('granularity') ?? 'day'));
    }

    public function salesAsins(ReportRequest $request, SalesService $service): JsonResponse
    {
        return response()->json($service->asins($request->report()));
    }

    public function inventory(InventoryRequest $request, InventoryService $service): JsonResponse
    {
        return response()->json($service->inventory($request->report()));
    }

    public function forecast(ReportRequest $request, ForecastService $service): JsonResponse
    {
        return response()->json($service->forecast($request->report()));
    }

    public function profit(ReportRequest $request, ProfitService $service): JsonResponse
    {
        return response()->json($service->profit($request->report()));
    }

    public function launches(ReportRequest $request, LaunchService $service): JsonResponse
    {
        return response()->json($service->launches($request->report()));
    }

    public function launchCurve(ReportRequest $request, LaunchService $service, string $asin): JsonResponse
    {
        $curve = $service->curveFor($request->report(), $asin);
        abort_if($curve === null, 404, 'Product not found');

        return response()->json($curve);
    }
}
