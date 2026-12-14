<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        if ($user->must_change_password) {
            throw ValidationException::withMessages(['email' => 'Masuk dengan password awal dan verifikasi email untuk mengaktifkan akun.']);
        }

        Validator::make($input, ['password' => $this->passwordRules()])->validate();

        DB::transaction(function () use ($user, $input): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($current->must_change_password || $current->email !== $user->email
                || ! hash_equals($current->getAuthPassword(), $user->getAuthPassword())) {
                throw ValidationException::withMessages(['email' => __('passwords.token')]);
            }

            $user->forceFill([
                'password' => $input['password'],
                'must_change_password' => false,
            ])->save();
        });
    }
}
