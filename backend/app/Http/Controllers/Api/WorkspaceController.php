<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ClientScopedRequest;
use App\Http\Requests\MarketplaceNoteRequest;
use App\Http\Requests\TaskUpdateRequest;
use App\Services\Collaboration\WorkspaceService;
use Illuminate\Http\JsonResponse;

class WorkspaceController extends Controller
{
    /** GET /workspace?client&marketplace */
    public function index(ClientScopedRequest $request, WorkspaceService $service): JsonResponse
    {
        $client = $request->client();
        $mp = strtoupper((string) $request->query('marketplace', 'ALL'));
        $mps = in_array($mp, $client->marketplaceCodes(), true) ? [$mp] : $client->marketplaceCodes();

        return response()->json($service->get($client, $mps));
    }

    /** PATCH /workspace/tasks/:id → WorkspaceTask */
    public function updateTask(TaskUpdateRequest $request, WorkspaceService $service, string $id): JsonResponse
    {
        $task = $service->updateTask($request->client(), $id, $request->patch(), $request->user());
        abort_if($task === null, 404, 'Task not found');

        return response()->json($task);
    }

    /** PUT /workspace/notes/:marketplace → MarketplaceNote */
    public function saveNote(MarketplaceNoteRequest $request, WorkspaceService $service, string $marketplace): JsonResponse
    {
        $client = $request->client();
        $mp = strtoupper($marketplace);
        abort_unless(in_array($mp, $client->marketplaceCodes(), true), 404, 'This client does not sell in that marketplace.');

        return response()->json($service->saveNote($client, $mp, (string) $request->validated('body'), $request->user()));
    }
}
