<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Customers\AdjustWalletRequest;
use App\Http\Requests\Admin\Customers\UpdateCustomerRequest;
use App\Http\Resources\Admin\CustomerResource;
use App\Models\CartItem;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Admin\CustomerListService;
use App\Services\Admin\CustomerWalletAdjustmentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function __construct(private readonly CustomerListService $service) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'verification_status' => ['nullable', Rule::in(['verified', 'unverified'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sort' => ['nullable', Rule::in(CustomerListService::SORTS)],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        return Inertia::render('admin/customers/index', [
            'customers' => CustomerResource::collection($this->service->paginate($filters)),
            'filters' => $filters,
        ]);
    }

    public function adjustWallet(AdjustWalletRequest $request, User $customer, CustomerWalletAdjustmentService $service): RedirectResponse
    {
        $service->adjust($customer, [
            'direction' => $request->validated('direction'),
            'amount' => $request->validated('amount'),
            'reason' => $request->validated('reason'),
        ], $request->user());

        return back()->with('success', 'Saldo customer berhasil diperbarui.');
    }

    public function update(UpdateCustomerRequest $request, User $customer): RedirectResponse
    {
        try {
            $emailChanged = DB::transaction(function () use ($request, $customer): bool {
                $customer = User::query()->lockForUpdate()->findOrFail($customer->id);
                abort_unless($customer->role === UserRole::Customer, 404);

                $email = $request->validated('email');
                $password = $request->validated('password');
                $emailChanged = Str::lower($customer->email) !== $email;
                if (! $emailChanged && $password === null) {
                    return false;
                }

                $broker = Password::broker(config('fortify.passwords'));
                $broker->deleteToken($customer);

                if ($emailChanged) {
                    $customer->email = $email;
                    $customer->email_verified_at = null;
                    $broker->deleteToken($customer);
                }

                if ($password !== null) {
                    $customer->password = Hash::make($password);
                    $customer->setRememberToken(Str::random(60));
                }

                $customer->save();

                if ($password !== null && config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))->table(config('session.table'))
                        ->where('user_id', $customer->id)->delete();
                }

                if ($emailChanged) {
                    $customer->sendEmailVerificationNotification();
                }

                return $emailChanged;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Email sudah digunakan.']);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $emailChanged
                ? 'Data pelanggan disimpan. Verifikasi email baru masuk antrean.'
                : 'Data pelanggan disimpan.',
        ]);

        return back();
    }

    public function show(User $customer): Response
    {
        abort_unless($customer->role === UserRole::Customer, 404);

        $wallet = $customer->wallet()->first();
        $paginate = fn ($query, string $pageName) => $query
            ->paginate(10, ['*'], $pageName)
            ->withQueryString();

        return Inertia::render('admin/customers/show', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'email_verified_at' => $customer->email_verified_at?->toISOString(),
                'created_at' => $customer->created_at?->toISOString(),
                'wallet_balance' => $wallet?->balance ?? '0.00',
            ],
            'addresses' => JsonResource::collection($paginate($customer->addresses()->withTrashed()->latest(), 'addresses_page')->through(fn ($address) => [
                'id' => $address->id,
                'label' => $address->label,
                'recipient_name' => $address->destination_contact_name,
                'phone' => $address->destination_contact_phone,
                'email' => $address->destination_contact_email,
                'address' => $address->destination_address,
                'note' => $address->destination_note,
                'postal_code' => $address->destination_postal_code,
                'province' => $address->province_name,
                'city' => $address->city_name,
                'district' => $address->district_name,
                'subdistrict' => $address->subdistrict_name,
                'latitude' => $address->destination_latitude,
                'longitude' => $address->destination_longitude,
                'is_default' => $address->is_default,
                'deleted' => $address->trashed(),
            ])),
            'orders' => JsonResource::collection($paginate($customer->orders()->latest()->withCount('items'), 'orders_page')->through(fn ($order) => [
                'id' => $order->id,
                'order_code' => $order->order_code,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
                'total' => $order->total,
                'items_count' => $order->items_count,
                'created_at' => $order->created_at?->toISOString(),
            ])),
            'topups' => JsonResource::collection($paginate($customer->walletTopups()->latest(), 'topups_page')->through(fn ($topup) => [
                'id' => $topup->id,
                'topup_code' => $topup->topup_code,
                'requested_amount' => $topup->requested_amount,
                'credited_amount' => $topup->credited_amount,
                'status' => $topup->status->value,
                'reviewed_at' => $topup->reviewed_at?->toISOString(),
                'created_at' => $topup->created_at?->toISOString(),
            ])),
            'transactions' => JsonResource::collection($paginate(WalletTransaction::query()->where('wallet_id', $wallet?->id ?? 0)->with(['order', 'topup', 'creator' => fn ($query) => $query->withTrashed()])->latest()->orderByDesc('id'), 'transactions_page')->through(fn ($transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->type->value,
                'direction' => $transaction->direction->value,
                'amount' => $transaction->amount,
                'balance_before' => $transaction->balance_before,
                'balance_after' => $transaction->balance_after,
                'note' => $transaction->note,
                'creator' => $transaction->creator ? ['id' => $transaction->creator->id, 'name' => $transaction->creator->name] : null,
                'order_code' => $transaction->order?->order_code,
                'topup_code' => $transaction->topup?->topup_code,
                'created_at' => $transaction->created_at?->toISOString(),
            ])),
            'vouchers' => JsonResource::collection($paginate($customer->voucherUsages()->with(['voucher', 'order'])->latest(), 'vouchers_page')->through(fn ($usage) => [
                'id' => $usage->id,
                'code' => $usage->voucher?->code,
                'name' => $usage->voucher?->name,
                'discount_amount' => $usage->discount_amount,
                'order_code' => $usage->order?->order_code,
                'created_at' => $usage->created_at?->toISOString(),
            ])),
            'cartItems' => JsonResource::collection($paginate(CartItem::query()->whereHas('cart', fn ($query) => $query->where('user_id', $customer->id))->with('book')->latest(), 'cart_page')->through(fn ($item) => [
                'id' => $item->id,
                'title' => $item->book?->title,
                'author' => $item->book?->author,
                'quantity' => $item->quantity,
                'price' => $item->book?->price,
            ])),
        ]);
    }
}
