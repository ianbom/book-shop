<?php

namespace App\Http\Requests\Admin\Customers;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\Password;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /** @return array<string, list<Closure|ValidationRule|NotIn|Password|string>> */
    public function rules(): array
    {
        $customer = $this->route('customer');
        abort_unless($customer instanceof User && $customer->role === UserRole::Customer, 404);

        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:150', static function (string $attribute, string $value, Closure $fail) use ($customer): void {
                if (User::withTrashed()->whereKeyNot($customer->id)->whereRaw('LOWER(email) = ?', [$value])->exists()) {
                    $fail('Email sudah digunakan.');
                }
            }],
            'password' => ['bail', 'nullable', 'required_with:password_confirmation', 'string', 'confirmed', Password::default(), Rule::notIn(['customer123']), static function (string $attribute, string $value, Closure $fail): void {
                if (config('hashing.driver') === 'bcrypt' && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('Password tidak didukung oleh konfigurasi penyimpanan password.');
                }
            }],
            'password_confirmation' => ['nullable', 'required_with:password', 'string'],
            'current_password' => ['required', 'string', 'current_password:web'],
        ];
    }
}
