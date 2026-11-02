<?php

namespace App\Http\Requests;

use App\Enums\Marketplace;

/**
 * POST /products (add) and PATCH /products/:asin (edit). Body (camelCase):
 * { asin (add only), title, sku?, parentAsin?, parentTitle?, brand?, category?, imageUrl?,
 *   launchDate?, listings: { US: 24.99 | null, … } }
 */
class SaveProductRequest extends ClientScopedRequest
{
    protected function prepareForValidation(): void
    {
        $upper = fn ($v) => is_string($v) && trim($v) !== '' ? strtoupper(trim($v)) : (is_string($v) ? null : $v);
        $merge = [];
        foreach (['asin', 'parentAsin'] as $key) {
            if ($this->has($key)) {
                $merge[$key] = $upper($this->input($key));
            }
        }
        foreach (['title', 'sku', 'parentTitle', 'brand', 'category', 'imageUrl', 'launchDate'] as $key) {
            if (is_string($v = $this->input($key))) {
                $merge[$key] = trim($v) === '' ? null : trim($v);
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $adding = $this->isMethod('post');
        $asin = ['string', 'regex:/^[A-Z0-9]{10}$/'];

        return array_merge(parent::rules(), [
            'asin' => $adding ? ['required', ...$asin] : ['prohibited'],
            'title' => [$adding ? 'required' : 'sometimes', 'string', 'min:2', 'max:500'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:80'],
            'parentAsin' => ['sometimes', 'nullable', ...$asin],
            'parentTitle' => ['sometimes', 'nullable', 'string', 'max:500'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category' => ['sometimes', 'nullable', 'string', 'max:60'],
            'imageUrl' => ['sometimes', 'nullable', 'string', 'max:500', 'url:http,https'],
            'launchDate' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'listings' => [$adding ? 'required' : 'sometimes', 'array', $adding ? 'min:1' : 'min:0', 'array:'.implode(',', Marketplace::codes())],
            'listings.*' => ['present', 'nullable', 'numeric', 'min:0', 'max:1000000', 'decimal:0,2'],
        ]);
    }

    public function messages(): array
    {
        return [
            'asin.regex' => 'An ASIN is 10 letters or digits.',
            'parentAsin.regex' => 'An ASIN is 10 letters or digits.',
            'listings.required' => 'Choose at least one marketplace the product is listed in.',
            'listings.min' => 'Choose at least one marketplace the product is listed in.',
        ];
    }

    /** Validated data in CatalogService's (snake_case) record shape; only keys that were sent */
    public function record(): array
    {
        $map = ['asin' => 'asin', 'title' => 'title', 'sku' => 'sku', 'parentAsin' => 'parent_asin', 'parentTitle' => 'parent_title',
            'brand' => 'brand', 'category' => 'category', 'imageUrl' => 'image_url', 'launchDate' => 'launch_date', 'listings' => 'listings'];
        $out = [];
        foreach ($this->validated() as $key => $value) {
            if (isset($map[$key])) {
                $out[$map[$key]] = $value;
            }
        }

        return $out;
    }
}
