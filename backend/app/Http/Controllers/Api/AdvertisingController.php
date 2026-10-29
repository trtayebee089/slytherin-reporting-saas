<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdTableRequest;
use App\Http\Requests\ReportRequest;
use App\Services\Reporting\AdvertisingService;
use Illuminate\Http\JsonResponse;

class AdvertisingController extends Controller
{
    /** GET /advertising */
    public function index(ReportRequest $request, AdvertisingService $service): JsonResponse
    {
        return response()->json($service->overview($request->report()));
    }

    /** GET /advertising/{campaigns|ad-groups|targets|search-terms} */
    public function table(AdTableRequest $request, AdvertisingService $service, string $level): JsonResponse
    {
        return response()->json($service->table($request->report(), $level));
    }
}
