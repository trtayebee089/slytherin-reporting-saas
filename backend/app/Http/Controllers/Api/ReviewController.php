<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Http\Requests\ReviewSectionUpdateRequest;
use App\Services\Collaboration\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;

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

    /** POST /reviews/{type}/:marketplace/comments { body, parentId? } → Comment (thread) */
    public function comment(ReportRequest $request, ReviewService $service, string $type, string $marketplace): JsonResponse
    {
        $d = Validator::make($request->json()->all(), [
            'body' => ['required', 'string', 'max:5000'],
            'parentId' => ['nullable', 'string', 'regex:/^\d{1,18}$/'],
        ])->validate();
        $body = trim($d['body']);
        abort_if($body === '', 422, 'Comment is empty');
        $thread = $service->addComment($request->report(), $type, strtoupper($marketplace), $body, $d['parentId'] ?? null, $request->user());
        abort_if($thread === null, 404, 'Section not found');

        return response()->json($thread, 201);
    }

    /** PATCH /reviews/{type}/:marketplace/comments/:id { resolved } → Comment */
    public function resolveComment(ReportRequest $request, ReviewService $service, string $type, string $marketplace, string $id): JsonResponse
    {
        $d = Validator::make($request->json()->all(), ['resolved' => ['required', 'boolean']])->validate();
        $thread = $service->resolveComment($request->report(), $type, strtoupper($marketplace), $id, (bool) $d['resolved']);
        abort_if($thread === null, 404, 'Comment not found');

        return response()->json($thread);
    }

    /** POST /reviews/{type}/versions/:id/restore → ReviewSection */
    public function restore(ReportRequest $request, ReviewService $service, string $type, string $id): JsonResponse
    {
        $section = $service->restore($request->report(), $type, $id, $request->user());
        abort_if($section === null, 404, 'Version not found');

        return response()->json($section);
    }

    /** POST /reviews/{type}/send { recipients[], subject, message } */
    public function send(ReportRequest $request, ReviewService $service, string $type): JsonResponse
    {
        $d = Validator::make($request->json()->all(), [
            'recipients' => ['required', 'array', 'min:1', 'max:50'],
            'recipients.*' => ['required', 'email:rfc', 'max:254'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        return response()->json($service->send($request->report(), $type, $d['recipients'], $d['subject'], (string) ($d['message'] ?? ''), $request->user()));
    }
}
