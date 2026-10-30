<?php

namespace App\Services\DataFeeder;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Append-only audit trail for imports, COGS and fee changes. */
class AuditLogger
{
    public function log(?int $clientId, ?User $user, string $event, string $subjectType, int $subjectId, ?array $before = null, ?array $after = null, ?array $meta = null): void
    {
        AuditEvent::create([
            'client_id' => $clientId,
            'user_id' => $user?->id,
            'actor_name' => $user ? ($user->name ?: $user->email) : 'System',
            'event' => $event,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'before' => $before,
            'after' => $after,
            'meta' => $meta,
            'created_at' => now(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function trail(int $clientId, string $subjectType, array $subjectIds, int $limit = 200): array
    {
        return DB::table('audit_events')
            ->where('client_id', $clientId)
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', $subjectIds ?: [0])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($e) => [
                'id' => (string) $e->id,
                'event' => $e->event,
                'actor' => $e->actor_name,
                'at' => Carbon::parse($e->created_at, 'UTC')->toIso8601ZuluString(),
                'subjectId' => (string) $e->subject_id,
                'before' => $e->before ? json_decode($e->before, true) : null,
                'after' => $e->after ? json_decode($e->after, true) : null,
                'meta' => $e->meta ? json_decode($e->meta, true) : null,
            ])->all();
    }
}
