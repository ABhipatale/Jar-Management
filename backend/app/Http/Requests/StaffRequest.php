<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Adding or editing a delivery boy (the owner does this). On edit every field is optional. */
class StaffRequest extends ApiRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];
        if ($this->has('name')) {
            $merge['name'] = trim((string) $this->input('name'));
        }
        if ($this->has('mobile')) {
            $merge['mobile'] = $this->cleanMobile($this->input('mobile'));
        }
        if (is_string($this->input('email'))) {
            $merge['email'] = mb_strtolower(trim($this->input('email'))) ?: null;
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $staff = $this->route('staff');
        $ignore = $staff ? User::where('id', $staff)->value('id') : null;
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:120'],
            'mobile' => [$req, 'regex:/^[6-9][0-9]{9}$/', Rule::unique('users', 'mobile')->ignore($ignore)],
            'email' => ['sometimes', 'nullable', 'email', 'max:120', Rule::unique('users', 'email')->ignore($ignore)],
            'password' => [$req, Password::min(6)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => __('कृपया नाव टाका.'),
            'mobile.required' => __('कृपया मोबाईल नंबर टाका.'),
            'mobile.regex' => __('कृपया योग्य 10 अंकी मोबाईल नंबर टाका.'),
            'mobile.unique' => __('हा मोबाईल नंबर आधीच वापरात आहे.'),
            'email.unique' => __('हा ईमेल आधीच वापरात आहे.'),
            'password.required' => __('कृपया पासवर्ड टाका.'),
            'password.min' => __('पासवर्ड किमान 6 अक्षरांचा असावा.'),
        ];
    }
}
