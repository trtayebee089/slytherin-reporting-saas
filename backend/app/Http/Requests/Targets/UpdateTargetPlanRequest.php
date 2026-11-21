<?php

namespace App\Http\Requests\Targets;

use App\Enums\TargetMetric;
use App\Http\Requests\ClientScopedRequest;
use App\Models\TargetPlan;
use App\Services\Targets\TargetPlanService;
use Illuminate\Validation\Validator;

/** PUT /targets/plans/{id}?client=… { targets?, notes?, reason? } */
class UpdateTargetPlanRequest extends ClientScopedRequest
{
    use ValidatesTargetValues;

    private ?TargetPlan $plan = null;

    public function rules(): array
    {
        return array_merge(parent::rules(), $this->targetRules());
    }

    public function after(): array
    {
        return [
            function (Validator $v) {
                if ($v->errors()->isEmpty()) {
                    $this->checkTargetValues($v, $this->plan()->periods->count());
                }
            },
        ];
    }

    /** The plan in the path, looked up inside the requested client (404 otherwise) */
    public function plan(): TargetPlan
    {
        return $this->plan ??= app(TargetPlanService::class)->findById($this->client(), (int) $this->route('id'));
    }

    /** @return list<string> */
    public function visibleMetrics(): array
    {
        return array_map(fn (TargetMetric $m) => $m->value, TargetMetric::visibleTo($this->user()));
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $out = ['targets' => $this->targets(), 'reason' => $this->validated('reason')];
        if (array_key_exists('notes', $this->validated())) {
            $out['notes'] = $this->validated('notes');
        }

        return $out;
    }
}
