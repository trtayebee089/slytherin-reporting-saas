<?php

namespace App\Http\Requests;

use App\Support\Import\ValueParser;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Create (POST) or correct (PUT, reason required) a manual Amazon fee entry */
class SaveFeeRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'market' => ['required', Rule::in(array_keys(config('data_feeder.markets')))],
            'category' => ['required', Rule::in(array_keys(config('data_feeder.fee_categories')))],
            'periodStart' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'periodEnd' => ['required', 'date_format:Y-m-d', 'after_or_equal:periodStart', 'before_or_equal:2100-12-31'],
            'amount' => ['required', 'numeric', 'between:-100000000,100000000', 'decimal:0,4'],
            'currency' => ['required', Rule::in(ValueParser::CURRENCIES)],
            'referenceType' => ['nullable', Rule::in(['order', 'sku', 'asin', 'settlement', 'other'])],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'sourceDescription' => ['nullable', 'string', 'max:200'],
            'confirmDuplicate' => ['sometimes', 'boolean'],
            'reason' => [$this->isMethod('PUT') ? 'required' : 'nullable', 'string', 'min:3', 'max:500'],
        ]);
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $category = config('data_feeder.fee_categories.'.$this->input('category'));
            $market = $this->input('market');
            if ($category && $category['markets'] !== null && $market && ! in_array($market, $category['markets'], true)) {
                $v->errors()->add('category', "{$category['label']} does not apply to $market.");
            }
            if (is_numeric($this->input('amount')) && (float) $this->input('amount') == 0.0) {
                $v->errors()->add('amount', 'Enter a non-zero amount (charges positive, credits negative).');
            }
        }];
    }

    public function fee(): array
    {
        $d = $this->validated();
        $d['amount'] = (string) $d['amount'];

        return $d;
    }
}
