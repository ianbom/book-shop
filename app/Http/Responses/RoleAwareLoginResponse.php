<?php

namespace App\Http\Responses;

use App\Enums\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class RoleAwareLoginResponse implements LoginResponseContract
{
    public function toResponse($request): Response
    {
        $user = $request->user();
        if ($user?->role === UserRole::Customer && ($user->must_change_password || ! $user->hasVerifiedEmail())) {
            $intended = $request->session()->pull('url.intended');
            $verificationUrl = route('verification.verify', ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())]);
            $redirect = is_string($intended) && Str::before($intended, '?') === $verificationUrl
                ? $intended : route('verification.notice');

            return $request->wantsJson()
                ? new JsonResponse(['two_factor' => false, 'email_verification_required' => true, 'redirect' => $redirect])
                : redirect()->to($redirect);
        }

        $isCustomer = $request->user()?->getRawOriginal('role') === UserRole::Customer->value;

        if ($isCustomer) {
            $request->session()->forget('url.intended');
        }

        if ($request->wantsJson()) {
            return new JsonResponse(['two_factor' => false]);
        }

        if ($isCustomer) {
            return redirect()->route('home');
        }

        return redirect()->intended(Fortify::redirects('login'));
    }
}
