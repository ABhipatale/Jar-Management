<?php

namespace App\Http\Requests;

use App\Support\CurrentCompany;
use Illuminate\Validation\Rule;

class CustomerRequest extends ApiRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'mobile' => $this->cleanMobile($this->input('mobile')),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'mobile' => ['required', 'regex:/^[6-9][0-9]{9}$/'],
            'address' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:active,inactive'],
            // Temporary = walk-in / one-time customer (kept off daily routes).
            'is_temporary' => ['sometimes', 'boolean'],
            // The delivery boy (of this company) who serves the customer; empty = anyone.
            'delivery_user_id' => ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('company_id', CurrentCompany::id())->where('role', 'delivery')],
            // Bottles / deposit (only used when the company has them switched on).
            'takes_jar' => ['sometimes', 'boolean'],
            'takes_bottle' => ['sometimes', 'boolean'],
            'jar_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'bottle_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'no_deposit' => ['sometimes', 'boolean'],
            // Old udhari from before the app (added to the pending amount).
            // Below zero only when it already is (an imported customer who had paid in advance), so they stay editable.
            'opening_balance' => ['sometimes', 'nullable', 'numeric', 'min:'.min(0, (float) ($this->route('customer')?->opening_balance ?? 0)), 'max:10000000'],
            // Old jars / bottles the customer already has (checked against the shop's stock).
            'opening_jars' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'opening_bottles' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            // Daily delivery route (only shown when the company has routes switched on).
            'route_morning' => ['sometimes', 'boolean'],
            'route_evening' => ['sometimes', 'boolean'],
            'morning_qty' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'evening_qty' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'schedule_type' => ['sometimes', 'in:daily,every,weekdays,booked'],
            'schedule_every' => ['sometimes', 'integer', 'min:2', 'max:60'],
            'schedule_days' => ['sometimes', 'nullable', 'string', 'regex:/^[1-7](,[1-7]){0,6}$/', 'required_if:schedule_type,weekdays'],
            'delivery_note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => __('कृपया ग्राहकाचे नाव टाका.'),
            'name.max' => __('ग्राहकाचे नाव खूप मोठे आहे.'),
            'mobile.required' => __('कृपया मोबाईल नंबर टाका.'),
            'mobile.regex' => __('कृपया योग्य 10 अंकी मोबाईल नंबर टाका.'),
            'status.in' => __('चुकीची ग्राहक स्थिती.'),
            'jar_rate.min' => __('दर उणे असू शकत नाही.'),
            'bottle_rate.min' => __('दर उणे असू शकत नाही.'),
            'opening_balance.min' => __('जुनी उधारी उणे असू शकत नाही.'),
            'opening_jars.min' => __('जुने जार उणे असू शकत नाहीत.'),
            'schedule_days.required_if' => __('किमान एक वार निवडा.'),
            'morning_qty.min' => __('किमान 1 जार टाका.'),
            'evening_qty.min' => __('किमान 1 जार टाका.'),
            'opening_bottles.min' => __('जुने जार उणे असू शकत नाहीत.'),
        ];
    }
}
