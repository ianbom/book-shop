<?php

namespace App\Http\Requests\Settings;

use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\User;
use Illuminate\Validation\Rule;

class RequiredPasswordUpdateRequest extends PasswordUpdateRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->must_change_password && EnsurePasswordChanged::hasVerifiedSession($this, $user);
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['password'] = [...$this->passwordRules(), 'different:current_password', Rule::notIn(['customer123'])];

        return $rules;
    }
}
