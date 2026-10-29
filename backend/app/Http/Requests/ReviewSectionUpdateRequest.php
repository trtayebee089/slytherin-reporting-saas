<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/** ReviewSectionUpdate body plus the common filters in the query string */
class ReviewSectionUpdateRequest extends ReportRequest
{
    public function validationData(): array
    {
        return array_merge($this->json()->all(), $this->query());
    }

    protected function extraRules(): array
    {
        return [
            'narrativeHtml' => ['sometimes', 'string', 'max:50000'],
            'status' => ['sometimes', Rule::in(['draft', 'in_review', 'approved'])],
        ];
    }

    /** @return array<string, mixed> only the fields present in the body */
    public function patch(): array
    {
        $sent = array_intersect(['narrativeHtml', 'status'], array_keys($this->json()->all()));

        return array_intersect_key($this->validated(), array_flip($sent));
    }
}
