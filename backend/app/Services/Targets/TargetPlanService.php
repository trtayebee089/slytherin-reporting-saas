<?php

namespace App\Services\Targets;

use App\Enums\Marketplace;
use App\Enums\TargetMetric;
use App\Models\Client;
use App\Models\TargetChange;
use App\Models\TargetNote;
use App\Models\TargetPeriod;
use App\Models\TargetPlan;
use App\Models\TargetValue;
use App\Models\User;
use App\Support\Targets\PeriodSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Monthly target plans: create, edit, copy and their audit history. Every write runs in one
 * transaction and records each changed value (previous value, new value, who, when, why) in
 * target_changes. Nothing here reads or writes reporting facts.
 */
class TargetPlanService
{
    /** Currency of a marketplace scope: local for one marketplace, USD when several roll up (as the reports do) */
    public static function currencyFor(Client $client, string $marketplace): string
    {
        $mps = $marketplace === 'ALL' ? $client->marketplaceCodes() : [$marketplace];

        return count($mps) === 1 ? Marketplace::from($mps[0])->currency() : 'USD';
    }

    public function find(Client $client, string $marketplace, int $year, int $month): ?TargetPlan
    {
        return TargetPlan::query()->with(['periods', 'values', 'creator:id,name', 'updater:id,name'])
            ->where('client_id', $client->id)->where('marketplace', $marketplace)
            ->where('year', $year)->where('month', $month)->first();
    }

    /** A plan by id inside the client (another client's id is "not found") */
    public function findById(Client $client, int $id): TargetPlan
    {
        $plan = TargetPlan::query()->with(['periods', 'values', 'creator:id,name', 'updater:id,name'])
            ->where('client_id', $client->id)->find($id);
        abort_if(! $plan, 404, 'Target plan not found');

        return $plan;
    }

    /**
     * @param  array{marketplace: string, month: string, periodEndDays?: list<int>|null, notes?: string|null, targets?: list<array{period: int, metric: string, value: float|int|string|null}>, reason?: string|null}  $data
     */
    public function create(Client $client, User $user, array $data): TargetPlan
    {
        [$year, $month] = PeriodSchedule::parseMonth($data['month']);
        $endDays = $data['periodEndDays'] ?? PeriodSchedule::defaultEndDays();

        $plan = DB::transaction(function () use ($client, $user, $data, $year, $month, $endDays) {
            if ($this->find($client, $data['marketplace'], $year, $month)) {
                abort(409, 'Targets for this month and marketplace already exist. Edit them instead.');
            }
            try {
                // A concurrent create of the same plan loses on the unique key
                $plan = TargetPlan::create([
                    'client_id' => $client->id,
                    'marketplace' => $data['marketplace'],
                    'year' => $year,
                    'month' => $month,
                    'currency' => self::currencyFor($client, $data['marketplace']),
                    'period_end_days' => $endDays,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                abort(409, 'Targets for this month and marketplace already exist. Edit them instead.');
            }
            foreach (PeriodSchedule::periods($year, $month, $endDays) as $p) {
                $plan->periods()->create(['period_number' => $p['number'], 'start_date' => $p['start'], 'end_date' => $p['end']]);
            }
            $this->log($plan, $user, 'plan_created', null, null, null, null, $data['reason'] ?? null);
            $plan->load('periods', 'values');
            $this->applyTargets($plan, $user, $data['targets'] ?? [], $data['reason'] ?? null, 'created');

            return $plan;
        });

        return $this->fresh($plan);
    }

    /**
     * Change some period targets (a null value removes one) and/or the plan's notes. Unchanged
     * values are not logged.
     *
     * @param  array{targets?: list<array{period: int, metric: string, value: float|int|string|null}>, notes?: string|null, reason?: string|null}  $data
     */
    public function update(TargetPlan $plan, User $user, array $data): TargetPlan
    {
        DB::transaction(function () use ($plan, $user, $data) {
            // Serialise concurrent edits of the same plan
            $locked = TargetPlan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $locked->load('periods', 'values');
            $changed = $this->applyTargets($locked, $user, $data['targets'] ?? [], $data['reason'] ?? null);
            if (array_key_exists('notes', $data) && $data['notes'] !== $locked->notes) {
                $locked->notes = $data['notes'];
                $changed = true;
            }
            if ($changed) {
                $locked->updated_by = $user->id;
                $locked->touch();
                $locked->save();
            }
        });

        return $this->fresh($plan);
    }

    /**
     * Copy the previous month's targets of the same marketplace into $month. Additive targets
     * can be prorated by period length (a 10-day period copied into an 8-day one keeps 80 %);
     * ratios are copied unchanged. The destination may exist but must have no targets yet.
     *
     * @param  array{marketplace: string, month: string, prorate?: bool}  $data
     */
    public function copyPrevious(Client $client, User $user, array $data): TargetPlan
    {
        [$year, $month] = PeriodSchedule::parseMonth($data['month']);
        $prev = CarbonImmutable::create($year, $month, 1)->subMonth();
        $source = $this->find($client, $data['marketplace'], $prev->year, $prev->month);
        if (! $source || $source->values->isEmpty()) {
            abort(404, 'There are no targets for '.$prev->format('F Y').' to copy.');
        }
        $prorate = (bool) ($data['prorate'] ?? false);
        $reason = 'Copied from '.$prev->format('F Y').($prorate ? ' (prorated by period length)' : '');

        $plan = DB::transaction(function () use ($client, $user, $data, $year, $month, $source, $prorate, $reason) {
            $plan = $this->find($client, $data['marketplace'], $year, $month);
            if ($plan && $plan->values->isNotEmpty()) {
                abort(409, 'This month already has targets. Clear them or edit them instead of copying.');
            }
            if (! $plan) {
                $plan = $this->create($client, $user, [
                    'marketplace' => $data['marketplace'], 'month' => $data['month'],
                    'periodEndDays' => $source->period_end_days, 'reason' => $reason,
                ]);
            }
            if ($plan->currency !== $source->currency) {
                abort(422, "Targets are in {$source->currency} last month and {$plan->currency} now, so they cannot be copied.");
            }

            $sourceDays = $source->periods->mapWithKeys(fn (TargetPeriod $p) => [$p->period_number => PeriodSchedule::daysBetween($p->start_date->toDateString(), $p->end_date->toDateString())]);
            $targetDays = $plan->periods->mapWithKeys(fn (TargetPeriod $p) => [$p->period_number => PeriodSchedule::daysBetween($p->start_date->toDateString(), $p->end_date->toDateString())]);
            $items = [];
            foreach ($source->values as $v) {
                $number = $source->periods->firstWhere('id', $v->target_period_id)?->period_number;
                if (! $number || ! isset($targetDays[$number])) {
                    continue;
                }
                $metric = TargetMetric::from($v->metric);
                $value = (float) $v->value;
                if ($prorate && ! $metric->isRatio() && $sourceDays[$number] > 0) {
                    $value = $value * $targetDays[$number] / $sourceDays[$number];
                    $value = $metric->kind() === 'count' ? round($value) : round($value, 2);
                }
                $items[] = ['period' => $number, 'metric' => $v->metric, 'value' => $value];
            }
            $plan->load('periods', 'values');
            $this->applyTargets($plan, $user, $items, $reason, 'copied');

            return $plan;
        });

        return $this->fresh($plan);
    }

    public function addNote(TargetPlan $plan, User $user, array $data): TargetNote
    {
        return TargetNote::create([
            'target_plan_id' => $plan->id,
            'period_number' => $data['period'] ?? null,
            'metric' => $data['metric'] ?? null,
            'body' => $data['body'],
            'user_id' => $user->id,
            'user_name' => $user->name,
        ]);
    }

    /**
     * @param  list<string>  $visibleMetrics
     * @return array{changes: list<array<string, mixed>>, notes: list<array<string, mixed>>}
     */
    public function history(TargetPlan $plan, array $visibleMetrics): array
    {
        $visible = fn ($row) => $row->metric === null || in_array($row->metric, $visibleMetrics, true);

        return [
            'changes' => TargetChange::query()->where('target_plan_id', $plan->id)->orderByDesc('id')->limit(500)->get()
                ->filter($visible)->map(fn (TargetChange $c) => [
                    'id' => $c->id,
                    'at' => $c->created_at?->toIso8601ZuluString(),
                    'user' => $c->user_name,
                    'action' => $c->action,
                    'period' => $c->period_number,
                    'metric' => $c->metric,
                    'oldValue' => $c->old_value === null ? null : (float) $c->old_value,
                    'newValue' => $c->new_value === null ? null : (float) $c->new_value,
                    'reason' => $c->reason,
                ])->values()->all(),
            'notes' => TargetNote::query()->where('target_plan_id', $plan->id)->orderByDesc('id')->limit(500)->get()
                ->filter($visible)->map(fn (TargetNote $n) => self::note($n))->values()->all(),
        ];
    }

    /** @return array<string, mixed> TargetNote */
    public static function note(TargetNote $n): array
    {
        return [
            'id' => $n->id,
            'at' => $n->created_at?->toIso8601ZuluString(),
            'user' => $n->user_name,
            'period' => $n->period_number,
            'metric' => $n->metric,
            'body' => $n->body,
        ];
    }

    /**
     * @param  list<string>  $visibleMetrics
     * @return array<string, mixed> TargetPlan
     */
    public static function serialize(TargetPlan $plan, array $visibleMetrics): array
    {
        $numbers = $plan->periods->pluck('period_number', 'id');
        $targets = $plan->values
            ->filter(fn (TargetValue $v) => in_array($v->metric, $visibleMetrics, true))
            ->map(fn (TargetValue $v) => ['period' => (int) $numbers[$v->target_period_id], 'metric' => $v->metric, 'value' => (float) $v->value])
            ->sortBy(fn ($t) => sprintf('%02d|%s', $t['period'], $t['metric']))->values()->all();

        return [
            'id' => $plan->id,
            'marketplace' => $plan->marketplace,
            'month' => $plan->monthKey(),
            'currency' => $plan->currency,
            'periodEndDays' => $plan->period_end_days,
            'periods' => $plan->periods->map(fn (TargetPeriod $p) => [
                'number' => $p->period_number,
                'start' => $p->start_date->toDateString(),
                'end' => $p->end_date->toDateString(),
                'days' => PeriodSchedule::daysBetween($p->start_date->toDateString(), $p->end_date->toDateString()),
            ])->values()->all(),
            'targets' => $targets,
            'notes' => $plan->notes,
            'createdBy' => $plan->creator?->name,
            'updatedBy' => $plan->updater?->name,
            'createdAt' => $plan->created_at?->toIso8601ZuluString(),
            'updatedAt' => $plan->updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Upsert, change or remove values on a loaded plan and log each real change.
     *
     * @param  list<array{period: int, metric: string, value: float|int|string|null}>  $items
     * @return bool whether anything changed
     */
    private function applyTargets(TargetPlan $plan, User $user, array $items, ?string $reason, string $createAction = 'created'): bool
    {
        $periods = $plan->periods->keyBy('period_number');
        $existing = $plan->values->keyBy(fn (TargetValue $v) => $v->target_period_id.'|'.$v->metric);
        $changed = false;

        foreach ($items as $item) {
            $period = $periods[(int) $item['period']] ?? null;
            if (! $period) {
                continue; // validated earlier; defensive
            }
            $key = $period->id.'|'.$item['metric'];
            $current = $existing[$key] ?? null;
            $new = $item['value'] === null ? null : round((float) $item['value'], 4);
            $old = $current ? round((float) $current->value, 4) : null;
            if ($new === $old) {
                continue;
            }
            if ($new === null) {
                $current->delete();
                $this->log($plan, $user, 'removed', $period->period_number, $item['metric'], $old, null, $reason);
            } elseif ($current) {
                $current->update(['value' => $new, 'updated_by' => $user->id]);
                $this->log($plan, $user, 'updated', $period->period_number, $item['metric'], $old, $new, $reason);
            } else {
                $existing[$key] = TargetValue::create([
                    'target_plan_id' => $plan->id, 'target_period_id' => $period->id, 'metric' => $item['metric'],
                    'value' => $new, 'created_by' => $user->id, 'updated_by' => $user->id,
                ]);
                $this->log($plan, $user, $createAction, $period->period_number, $item['metric'], null, $new, $reason);
            }
            $changed = true;
        }

        return $changed;
    }

    private function log(TargetPlan $plan, User $user, string $action, ?int $period, ?string $metric, ?float $old, ?float $new, ?string $reason): void
    {
        TargetChange::create([
            'target_plan_id' => $plan->id,
            'period_number' => $period,
            'metric' => $metric,
            'action' => $action,
            'old_value' => $old,
            'new_value' => $new,
            'reason' => $reason,
            'user_id' => $user->id,
            'user_name' => $user->name,
        ]);
    }

    private function fresh(TargetPlan $plan): TargetPlan
    {
        return TargetPlan::query()->with(['periods', 'values', 'creator:id,name', 'updater:id,name'])->findOrFail($plan->id);
    }
}
