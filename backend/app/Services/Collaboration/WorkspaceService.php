<?php

namespace App\Services\Collaboration;

use App\Http\Resources\TeamMemberResource;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\MarketplaceNote;
use App\Models\User;
use App\Models\WorkspaceTask;
use Illuminate\Database\Eloquent\Builder;

class WorkspaceService
{
    private const STATUS_LABELS = ['todo' => 'To do', 'in_progress' => 'In progress', 'done' => 'Done'];

    public function __construct(
        private readonly TeamDirectory $team,
        private readonly ActivityLogger $activity,
    ) {}

    /** GET /workspace → WorkspaceResponse */
    public function get(Client $client, array $mps): array
    {
        $tasks = WorkspaceTask::query()
            ->where('client_id', $client->id)
            ->where(fn (Builder $q) => $q->whereNull('marketplace')->orWhereIn('marketplace', $mps))
            ->with('assignee')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (WorkspaceTask $t) => self::task($t))
            ->all();

        $activity = ActivityLog::query()
            ->where('client_id', $client->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (ActivityLog $a) => [
                'id' => (string) $a->id,
                'actor' => $a->actor_name,
                'action' => $a->action,
                'target' => $a->target,
                'createdAt' => $a->created_at->toIso8601ZuluString(),
                'icon' => $a->icon,
            ])->all();

        $notes = MarketplaceNote::query()
            ->where('client_id', $client->id)
            ->whereIn('marketplace', $mps)
            ->orderByRaw("FIELD(marketplace, 'US', 'UK', 'CA', 'AU')")
            ->get()
            ->map(fn (MarketplaceNote $n) => self::note($n))
            ->all();

        return [
            'tasks' => $tasks,
            'activity' => $activity,
            'notes' => $notes,
            'members' => TeamMemberResource::collection($this->team->clientMembers($client))->resolve(),
        ];
    }

    public static function task(WorkspaceTask $t): array
    {
        return [
            'id' => (string) $t->id,
            'title' => $t->title,
            'status' => $t->status,
            'assignee' => $t->assignee?->name ?? 'Unassigned',
            'marketplace' => $t->marketplace,
            'dueDate' => $t->due_date->toDateString(),
            'priority' => $t->priority,
            'tags' => $t->tags ?? [],
            'clickupUrl' => (string) $t->clickup_url,
            'order' => $t->sort_order,
        ];
    }

    public static function note(MarketplaceNote $n): array
    {
        return [
            'marketplace' => $n->marketplace,
            'body' => $n->body,
            'updatedAt' => $n->updated_at->toIso8601ZuluString(),
            'updatedBy' => $n->updated_by_name,
        ];
    }

    /** PATCH /workspace/tasks/:id; returns null when the task is not this client's */
    public function updateTask(Client $client, string $id, array $patch, User $user): ?array
    {
        $task = WorkspaceTask::query()->where('client_id', $client->id)->whereKey($id)->first();
        if (! $task) {
            return null;
        }
        $before = $task->status;
        if (array_key_exists('assignee', $patch)) {
            $task->assignee_id = $this->team->resolve($client, $patch['assignee'], 'assignee')->id;
        }
        if (array_key_exists('status', $patch)) {
            $task->status = $patch['status'];
        }
        if (array_key_exists('order', $patch)) {
            $task->sort_order = $patch['order'];
        }
        $task->save();

        if ($task->status !== $before) {
            $this->activity->log($client, $user, 'moved', "“{$task->title}” to ".self::STATUS_LABELS[$task->status], 'i-lucide-arrow-right-left');
        } elseif (array_key_exists('assignee', $patch)) {
            $this->activity->log($client, $user, 'assigned', "“{$task->title}” to {$patch['assignee']}", 'i-lucide-user-check');
        }

        return self::task($task->load('assignee'));
    }

    /** PUT /workspace/notes/:marketplace */
    public function saveNote(Client $client, string $mp, string $body, User $user): array
    {
        $note = MarketplaceNote::query()->updateOrCreate(
            ['client_id' => $client->id, 'marketplace' => $mp],
            ['body' => $body, 'updated_by_id' => $user->id, 'updated_by_name' => $user->name ?: $user->email],
        );
        $this->activity->log($client, $user, 'edited', "$mp marketplace note", 'i-lucide-pencil');

        return self::note($note);
    }
}
