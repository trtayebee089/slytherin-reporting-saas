<?php

namespace App\Services\Collaboration;

use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Client;
use App\Models\User;
use App\Support\Reporting\Calc;
use App\Support\Reporting\ReportQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AlertService
{
    public function __construct(
        private readonly TeamDirectory $team,
        private readonly ActivityLogger $activity,
    ) {}

    /** Snoozes that ran out become open again (persisted, so every reader agrees) */
    public function wakeSnoozed(Client $client): void
    {
        Alert::query()
            ->where('client_id', $client->id)
            ->where('status', 'snoozed')
            ->whereNotNull('snoozed_until')
            ->where('snoozed_until', '<', now($client->timezone)->toDateString())
            ->update(['status' => 'open', 'snoozed_until' => null]);
    }

    /** Alerts in the query's marketplaces; ASIN filter keeps account-level alerts (no product) */
    private function scoped(ReportQuery $q): Builder
    {
        $query = Alert::query()->where('client_id', $q->client->id)->whereIn('marketplace', $q->mps);
        if ($q->productIds !== null) {
            $query->where(fn (Builder $b) => $b->whereNull('product_id')->orWhereIn('product_id', $q->productIds ?: [0]));
        }

        return $query;
    }

    private function ordered(Builder $query): Builder
    {
        return $query->orderByRaw("FIELD(severity, 'critical', 'high', 'medium', 'low')")->orderByDesc('created_at')->orderByDesc('id');
    }

    /** GET /alerts → AlertsResponse */
    public function list(ReportQuery $q): array
    {
        $this->wakeSnoozed($q->client);
        $query = $this->scoped($q);
        if ($v = $q->csv('severity')) {
            $query->whereIn('severity', $v);
        }
        if ($v = $q->csv('source')) {
            $query->whereIn('source', $v);
        }
        if ($v = $q->csv('status')) {
            $query->whereIn('status', $v);
        }
        if ($owners = $q->csv('owner')) {
            $names = array_values(array_diff($owners, ['unassigned']));
            $query->where(function (Builder $b) use ($owners, $names) {
                if (in_array('unassigned', $owners, true)) {
                    $b->orWhereNull('owner_id');
                }
                if ($names) {
                    $b->orWhereHas('owner', fn (Builder $u) => $u->whereIn('name', $names));
                }
            });
        }

        $total = (clone $query)->count();
        $items = $this->ordered($query)->with(['owner', 'product'])
            ->forPage($q->page, $q->pageSize)
            ->get()
            ->map(fn (Alert $a) => self::toItem($a))
            ->all();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $q->page,
            'pageSize' => $q->pageSize,
            'unread' => $this->scoped($q)->where('status', 'open')->where('is_read', false)->count(),
        ];
    }

    /** Open alerts for the overview "needs attention" panel and review risks */
    public function open(Client $client, array $mps, int $limit = 6): array
    {
        $this->wakeSnoozed($client);

        return $this->ordered(Alert::query()->where('client_id', $client->id)->whereIn('marketplace', $mps)->where('status', 'open'))
            ->with(['owner', 'product'])
            ->limit($limit)
            ->get()
            ->map(fn (Alert $a) => self::toItem($a))
            ->all();
    }

    /** AlertItem */
    public static function toItem(Alert $a): array
    {
        return [
            'id' => (string) $a->id,
            'severity' => $a->severity,
            'title' => $a->title,
            'description' => $a->description,
            'source' => $a->source,
            'marketplace' => $a->marketplace,
            'asin' => $a->product?->asin,
            'owner' => $a->owner?->name,
            'status' => $a->status,
            'read' => $a->is_read,
            'createdAt' => $a->created_at->toIso8601ZuluString(),
            'snoozedUntil' => $a->snoozed_until?->toDateString(),
            'metric' => $a->metric,
        ];
    }

    /**
     * Apply an AlertUpdateRequest to alerts of one client. Ids from another client simply do not
     * match, so they cannot be touched by editing the id or the client parameter.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function update(Client $client, array $ids, array $patch, User $user): array
    {
        $alerts = Alert::query()->where('client_id', $client->id)->whereIn('id', $ids)->get();
        if ($alerts->isEmpty()) {
            return [];
        }

        $changes = [];
        if (array_key_exists('owner', $patch)) {
            $changes['owner_id'] = $patch['owner'] === null ? null : $this->team->resolve($client, $patch['owner'], 'owner')->id;
        }
        if (array_key_exists('read', $patch)) {
            $changes['is_read'] = (bool) $patch['read'];
        }
        if (array_key_exists('snoozedUntil', $patch)) {
            $changes['snoozed_until'] = $patch['snoozedUntil'];
        }
        if (array_key_exists('status', $patch)) {
            $changes['status'] = $patch['status'];
            if ($patch['status'] === 'snoozed' && empty($patch['snoozedUntil'])) {
                $changes['snoozed_until'] = now($client->timezone)->addDay()->toDateString();
            }
            if ($patch['status'] !== 'snoozed') {
                $changes['snoozed_until'] = null;
            }
        }

        DB::transaction(function () use ($alerts, $changes, $patch, $client, $user) {
            foreach ($alerts as $alert) {
                $alert->fill($changes)->save();
            }
            $action = match ($patch['status'] ?? null) {
                'resolved' => ['resolved', 'i-lucide-shield-check'],
                'snoozed' => ['snoozed', 'i-lucide-alarm-clock'],
                'open' => ['reopened', 'i-lucide-rotate-ccw'],
                default => array_key_exists('owner', $patch) ? ['assigned', 'i-lucide-user-check'] : null,
            };
            if ($action) {
                $target = $alerts->count() === 1 ? 'alert “'.$alerts->first()->title.'”' : $alerts->count().' alerts';
                $this->activity->log($client, $user, $action[0], $target, $action[1]);
            }
        });

        return $alerts->map(fn (Alert $a) => self::toItem($a->fresh(['owner', 'product'])))->all();
    }

    /** AlertRule */
    public static function rule(AlertRule $r): array
    {
        return [
            'id' => $r->public_id,
            'name' => $r->name,
            'metric' => $r->metric,
            'condition' => $r->condition,
            'threshold' => (float) $r->threshold,
            'marketplace' => $r->marketplace,
            'channel' => $r->channel,
            'severity' => $r->severity,
            'enabled' => $r->enabled,
            'lastTriggeredAt' => $r->last_triggered_at?->toIso8601ZuluString(),
        ];
    }

    public function rules(): array
    {
        return AlertRule::query()->orderBy('id')->get()->map(fn ($r) => self::rule($r))->all();
    }

    /** PUT /alerts/rules/:id: create or update; lastTriggeredAt stays server-managed */
    public function saveRule(string $publicId, array $data, User $user): array
    {
        $rule = AlertRule::query()->firstOrNew(['public_id' => $publicId]);
        $rule->fill([
            'name' => $data['name'],
            'metric' => $data['metric'],
            'condition' => $data['condition'],
            'threshold' => $data['threshold'],
            'marketplace' => $data['marketplace'],
            'channel' => $data['channel'],
            'severity' => $data['severity'],
            'enabled' => $data['enabled'],
            'updated_by' => $user->id,
        ])->save();

        return self::rule($rule);
    }

    public static function money(float $v, string $currency): string
    {
        return Calc::money($v, $currency);
    }
}
