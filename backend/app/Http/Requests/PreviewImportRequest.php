<?php

namespace App\Http\Requests;

use App\Support\Import\ValueParser;
use Illuminate\Validation\Rule;

/** Mapping and batch options for POST /data-feeder/imports/:id/preview */
class PreviewImportRequest extends ClientScopedRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'mapping' => ['sometimes', 'array', 'max:60'],
            'mapping.*' => ['nullable', 'integer', 'min:0', 'max:500'],
            'sheet' => ['sometimes', 'nullable', 'string', 'max:120'],
            'headerRow' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'market' => ['sometimes', 'nullable', Rule::in(array_keys(config('data_feeder.markets')))],
            'currency' => ['sometimes', 'nullable', Rule::in(ValueParser::CURRENCIES)],
            'periodStart' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'periodEnd' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'dateFormat' => ['sometimes', Rule::in(['auto', 'm/d/Y', 'd/m/Y'])],
        ]);
    }

    public function options(): array
    {
        return array_intersect_key($this->validated(), array_flip(['mapping', 'sheet', 'headerRow', 'market', 'currency', 'periodStart', 'periodEnd', 'dateFormat']));
    }
}
