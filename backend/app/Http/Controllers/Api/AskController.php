<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AskRequest;
use App\Services\Collaboration\AskService;
use Illuminate\Http\JsonResponse;

class AskController extends Controller
{
    /** POST /ask → AskResponse */
    public function ask(AskRequest $request, AskService $service): JsonResponse
    {
        return response()->json($service->answer($request->report(), trim($request->validated('question')), $request->user()));
    }

    /** GET /ask/suggestions */
    public function suggestions(): JsonResponse
    {
        return response()->json(AskService::SUGGESTIONS);
    }
}
