<?php

namespace App\Http\Requests;

use Illuminate\Validation\Validator;

/** PUT /settings/goals: the body is a JSON array of MonthlyGoal (the client's full list) */
class UpdateGoalsRequest extends ClientScopedRequest
{
    public function validationData(): array
    {
        return ['client' => $this->query('client'), 'goals' => $this->json()->all()];
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'goals' => ['present', 'array', 'max:500'],
            'goals.*' => ['array'],
            'goals.*.marketplace' => ['required', 'string', 'size:2'],
            'goals.*.month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'goals.*.salesTarget' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'goals.*.marginTarget' => ['required', 'numeric', 'between:-1,1'],
            'goals.*.tacosCeiling' => ['required', 'numeric', 'between:0,1'],
            'goals.*.currency' => ['sometimes', 'string', 'size:3'],
        ]);
    }

    public function after(): array
    {
        return [
            function (Validator $v) {
                if ($v->errors()->isNotEmpty()) {
                    return;
                }
                $allowed = $this->client()->marketplaceCodes();
                $seen = [];
                foreach ($this->json()->all() as $i => $g) {
                    if (! in_array($g['marketplace'], $allowed, true)) {
                        $v->errors()->add("goals.$i.marketplace", "This client does not sell in {$g['marketplace']}.");
                    }
                    $key = $g['marketplace'].'|'.$g['month'];
                    if (isset($seen[$key])) {
                        $v->errors()->add("goals.$i.month", "Duplicate goal for {$g['marketplace']} {$g['month']}.");
                    }
                    $seen[$key] = true;
                }
            },
        ];
    }

    public function goals(): array
    {
        return $this->validated()['goals'];
    }
}
