<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Requests\Settings\RequiredPasswordUpdateRequest;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class RequiredPasswordController extends Controller
{
    public function edit(Request $request): Response|RedirectResponse
    {
        return $request->user()->must_change_password
            ? Inertia::render('auth/change-password', ['passwordRules' => Password::defaults()->toPasswordRulesString()])
            : to_route('home');
    }

    public function update(RequiredPasswordUpdateRequest $request): RedirectResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless(
                $user->must_change_password && EnsurePasswordChanged::hasVerifiedSession($request, $user)
                && hash_equals($user->getAuthPassword(), $request->user()->getAuthPassword()),
                403,
            );

            $user->forceFill([
                'password' => $request->validated('password'),
                'must_change_password' => false,
                'email_verified_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();

            return $user;
        });

        Auth::guard('web')->setUser($user);
        $request->session()->forget('import_email_verification');
        $request->session()->regenerate(true);
        event(new Verified($user));

        return to_route('customer.dashboard.orders.index');
    }
}
