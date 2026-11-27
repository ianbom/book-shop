<?php

namespace App\Http\Requests\Admin\Customers;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

class AdjustWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin && ! $this->user()->trashed();
    }

    /** @return array<string, list<string|In>> */
    public function rules(): array
    {
        return [
            'direction' => ['required', Rule::in(['credit', 'debit'])],
            'amount' => ['required', 'string', 'regex:/\A(0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?\z/D'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
