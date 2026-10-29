<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Http\Requests\ReviewSectionUpdateRequest;
use App\Services\Collaboration\ReviewService;
use Illuminate\Http\JsonResponse;

class ReviewController extends Controller
{
    /** GET /reviews/{weekly|monthly} → ReviewDocument */
    public function show(ReportRequest $request, ReviewService $service, string $type): JsonResponse
    {
        return response()->json($service->get($request->report(), $type));
    }

    /** PATCH /reviews/{weekly|monthly}/:marketplace → ReviewSection */
    public function update(ReviewSectionUpdateRequest $request, ReviewService $service, string $type, string $marketplace): JsonResponse
    {
        $section = $service->update($request->report(), $type, strtoupper($marketplace), $request->patch(), $request->user());
        abort_if($section === null, 404, 'Section not found');

        return response()->json($section);
    }
}
