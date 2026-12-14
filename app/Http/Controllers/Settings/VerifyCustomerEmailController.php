<?php

namespace App\Http\Controllers\Settings;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\VerifyEmailResponse;
use Laravel\Fortify\Http\Controllers\VerifyEmailController;
use Laravel\Fortify\Http\Requests\VerifyEmailRequest;

class VerifyCustomerEmailController extends VerifyEmailController
{
    public function __invoke(VerifyEmailRequest $request): VerifyEmailResponse
    {
        return DB::transaction(function () use ($request): VerifyEmailResponse {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless(
                hash_equals(sha1($user->getEmailForVerification()), (string) $request->route('hash'))
                && hash_equals($user->getAuthPassword(), $request->user()->getAuthPassword()),
                403,
            );
            Auth::guard('web')->setUser($user);

            if (! $user->must_change_password) {
                return parent::__invoke($request);
            }

            // The account stays unverified until this session replaces the initial password.
            $request->session()->regenerate(true);
            $request->session()->put('import_email_verification', [
                'user_id' => $user->id,
                'email_hash' => $request->route('hash'),
                'expires_at' => $request->integer('expires'),
            ]);
            $request->session()->forget('url.intended');

            return app(VerifyEmailResponse::class);
        });
    }
}
