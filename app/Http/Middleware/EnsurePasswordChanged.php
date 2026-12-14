<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function __construct(private readonly AuthenticateSession $authenticateSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && Auth::getDefaultDriver() === 'web'
            && ($request->user()?->role === UserRole::Customer || $request->session()->has('password_hash_web'))) {
            return $this->authenticateSession->handle($request, fn (Request $request) => $this->checkActivation($request, $next));
        }

        return $this->checkActivation($request, $next);
    }

    private function checkActivation(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->must_change_password || $request->routeIs(
            'verification.notice', 'verification.verify', 'verification.send', 'logout',
        )) {
            return $next($request);
        }

        $canChangePassword = self::hasVerifiedSession($request, $user);
        if ($canChangePassword && $request->routeIs('password.change', 'password.change.update')) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json($canChangePassword
                ? ['code' => 'password_change_required', 'message' => 'Ganti password awal sebelum melanjutkan.']
                : ['code' => 'email_verification_required', 'message' => 'Verifikasi email sebelum melanjutkan.'], 403);
        }

        return to_route($canChangePassword ? 'password.change' : 'verification.notice');
    }

    public static function hasVerifiedSession(Request $request, User $user): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $proof = $request->session()->get('import_email_verification');

        return is_array($proof)
            && $proof['user_id'] === $user->id
            && $proof['expires_at'] >= now()->timestamp
            && hash_equals(sha1($user->getEmailForVerification()), $proof['email_hash']);
    }
}
