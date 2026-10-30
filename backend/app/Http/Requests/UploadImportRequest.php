<?php

namespace App\Http\Requests;

use App\Support\Import\ValueParser;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Multipart upload: ?client=…; fields importType, source, file and optional batch options */
class UploadImportRequest extends ClientScopedRequest
{
    public function validationData(): array
    {
        return array_merge($this->all(), $this->query());
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'importType' => ['required', Rule::in(array_keys(config('data_feeder.types')))],
            'source' => ['required', Rule::in(array_keys(config('data_feeder.sources')))],
            'file' => ['required', 'file', 'max:'.intdiv(config('data_feeder.limits.max_file_bytes'), 1024)],
            'market' => ['nullable', Rule::in(array_keys(config('data_feeder.markets')))],
            'currency' => ['nullable', Rule::in(ValueParser::CURRENCIES)],
            'periodStart' => ['nullable', 'date_format:Y-m-d'],
            'periodEnd' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:periodStart'],
            'sheet' => ['nullable', 'string', 'max:120'],
            'dateFormat' => ['nullable', Rule::in(['auto', 'm/d/Y', 'd/m/Y'])],
        ]);
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $type = $this->input('importType');
            $source = $this->input('source');
            if ($type && $source && ! in_array($type, config("data_feeder.sources.$source.types", []), true)) {
                $v->errors()->add('importType', 'This source does not provide that kind of data.');
            }
        }];
    }

    public function options(): array
    {
        return array_intersect_key($this->validated(), array_flip(['market', 'currency', 'periodStart', 'periodEnd', 'sheet', 'dateFormat']));
    }
}
