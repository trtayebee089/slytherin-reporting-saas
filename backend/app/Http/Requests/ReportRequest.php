<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;
use App\Support\Reporting\DataFreshness;
use App\Support\Reporting\ReportQuery;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Common analytics filters (ListQuery in frontend/app/types/api.ts). Endpoint-specific
 * requests extend this and add their own parameters through extraRules().
 */
class ReportRequest extends ClientScopedRequest
{
    /** Longest range a single request may cover (protects the database from runaway scans) */
    public const MAX_RANGE_DAYS = 1100;

    private ?ReportQuery $report = null;

    protected function prepareForValidation(): void
    {
        if (is_string($this->query('marketplace'))) {
            $this->query->set('marketplace', strtoupper($this->query('marketplace')));
        }
    }

    public function validationData(): array
    {
        // Filters always travel in the query string (POST /ask repeats them in the body too)
        return $this->query();
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'marketplace' => ['nullable', Rule::in(Marketplace::filterValues())],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'compare' => ['nullable', Rule::in(['previous', 'last_year', 'none'])],
            'asin' => ['nullable', 'string', 'max:2000', 'regex:/^[A-Za-z0-9,\s]+$/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'pageSize' => ['nullable', 'integer', 'min:1', 'max:200'],
            'sort' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z_]+(:(asc|desc))?$/'],
            // Overview 10-day report: any day of the performance period to show (default: the upcoming one)
            'tenDay' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
        ], $this->extraRules());
    }

    /** @return array<string, mixed> */
    protected function extraRules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [
            function (Validator $v) {
                $from = $this->query('from');
                $to = $this->query('to');
                if (is_string($from) && is_string($to) && strtotime($to) - strtotime($from) > self::MAX_RANGE_DAYS * 86400) {
                    $v->errors()->add('to', 'The date range may not exceed '.self::MAX_RANGE_DAYS.' days.');
                }
            },
        ];
    }

    public function report(int $defaultPageSize = 25): ReportQuery
    {
        if ($this->report) {
            return $this->report;
        }
        $client = $this->client();
        $data = $this->validated();

        $freshness = app(DataFreshness::class);

        return $this->report = new ReportQuery(
            $client,
            $data,
            $freshness->anchor($client),
            (int) ($data['page'] ?? 1),
            (int) ($data['pageSize'] ?? $defaultPageSize),
            $freshness->firstDate($client),
        );
    }
}
