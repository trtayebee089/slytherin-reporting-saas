<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** NotificationPrefs */
class NotificationPrefsRequest extends FormRequest
{
    public const EVENTS = ['critical_alerts', 'review_ready', 'review_approved', 'sync_errors', 'mentions'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'channels' => ['required', 'array'],
            'channels.email' => ['required', 'boolean'],
            'channels.slack' => ['required', 'boolean'],
            'channels.clickup' => ['required', 'boolean'],
            'digest' => ['required', Rule::in(['none', 'daily', 'weekly'])],
            'events' => ['required', 'array'],
        ];
        foreach (self::EVENTS as $e) {
            $rules["events.$e"] = ['required', 'boolean'];
        }

        return $rules;
    }

    public function prefs(): array
    {
        $d = $this->validated();

        return [
            'channels' => array_map('boolval', array_intersect_key($d['channels'], array_flip(['email', 'slack', 'clickup']))),
            'digest' => $d['digest'],
            'events' => array_map('boolval', array_intersect_key($d['events'], array_flip(self::EVENTS))),
        ];
    }
}
