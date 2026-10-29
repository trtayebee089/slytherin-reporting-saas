<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Http\Resources\TeamMemberResource;
use App\Services\Collaboration\TeamDirectory;
use App\Services\MetaService;
use App\Services\Reporting\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MetaController extends Controller
{
    /** GET /meta */
    public function meta(Request $request, MetaService $meta): JsonResponse
    {
        return response()->json($meta->meta($request->user()));
    }

    /** GET /products/options?client&marketplace */
    public function productOptions(ReportRequest $request, ProductService $products): JsonResponse
    {
        return response()->json($products->options($request->report()));
    }

    /** GET /team/members */
    public function teamMembers(Request $request, TeamDirectory $team): JsonResponse
    {
        return response()->json(TeamMemberResource::collection($team->membersFor($request->user()))->resolve());
    }
}
