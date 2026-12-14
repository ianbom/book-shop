<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;

class EnsureCustomerEmailIsVerified extends EnsureEmailIsVerified
{
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if ($request->user()?->role === UserRole::Admin) {
            return $next($request);
        }

        if ($request->is('api/*') && ! $request->user()?->hasVerifiedEmail()) {
            abort(403, 'Email belum terverifikasi.');
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
