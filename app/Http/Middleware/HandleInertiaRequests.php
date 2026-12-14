<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $canAccessCustomerData = $user?->role === UserRole::Customer
            && $user->hasVerifiedEmail() && ! $user->must_change_password;

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user?->must_change_password ? $user->only(['id', 'name', 'email', 'role', 'email_verified_at']) : $user,
            ],
            'cartCount' => fn () => $canAccessCustomerData
                ? (int) ($user->cart()->withSum('items', 'quantity')->first()?->items_sum_quantity ?? 0)
                : 0,
            'walletBalance' => fn () => $canAccessCustomerData
                ? (string) ($user->wallet()->value('balance') ?? '0.00')
                : null,
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
