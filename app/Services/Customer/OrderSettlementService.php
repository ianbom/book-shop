<?php

namespace App\Services\Customer;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\WalletTransactionDirection;
use App\Enums\WalletTransactionType;
use App\Http\Requests\Customer\SaveAddressRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderShippingAddress;
use App\Models\StoreSetting;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\Wallet;
use App\Support\OrderImportMoney as Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderSettlementService
{
    private const ADDRESS_FIELDS = ['destination_contact_name', 'destination_contact_phone', 'destination_contact_email', 'destination_address', 'destination_note', 'destination_postal_code', 'destination_area_id', 'destination_location_id', 'destination_latitude', 'destination_longitude', 'province_name', 'city_name', 'district_name', 'subdistrict_name'];

    public function __construct(private readonly BiteshipRates $rates) {}

    /**
     * @param  iterable<OrderItem>|null  $items
     * @return array{subtotal: string, historical_dp: string, historical_paid: string, wallet_paid: string, outstanding_books: string, shipping_cost: string, total: string, outstanding: string, weight: int, shipping_selected: bool, books_paid: bool}
     */
    public function summary(Order $order, ?iterable $items = null): array
    {
        $subtotal = $dp = $paid = $weight = 0;
        foreach ($items ?? $order->items()->get() as $item) {
            $subtotal = Money::add($subtotal, Money::cents($item->subtotal));
            $dp = Money::add($dp, Money::cents($item->historical_dp));
            $paid = Money::add($paid, Money::cents($item->historical_paid));
            $weight += $item->weight * $item->quantity;
        }
        $walletPaid = Money::cents($order->wallet_amount);
        $shipping = Money::cents($order->shipping_cost);
        $total = Money::add($subtotal, $shipping);
        $received = Money::add($paid, $walletPaid);
        if ($paid > $subtotal || $received > $total) {
            $this->invalid('Tagihan tidak konsisten. Hubungi admin.');
        }

        return [
            'subtotal' => Money::decimal($subtotal), 'historical_dp' => Money::decimal($dp),
            'historical_paid' => Money::decimal($paid), 'wallet_paid' => Money::decimal($walletPaid),
            'outstanding_books' => Money::decimal(max(0, $subtotal - $received)),
            'shipping_cost' => Money::decimal($shipping), 'total' => Money::decimal($total),
            'outstanding' => Money::decimal($total - $received), 'weight' => $weight,
            'shipping_selected' => $order->shipping_selected_at !== null,
            'books_paid' => $paid >= $subtotal,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function rates(Order $order, UserAddress $address): array
    {
        $order = Order::query()->findOrFail($order->id);
        $this->mutable($order);
        $address = UserAddress::query()->where('user_id', $order->user_id)->findOrFail($address->id);
        $setting = StoreSetting::query()->firstOrFail();

        return $this->rates->get($this->payload($order, $address, $setting), exact: true);
    }

    /** @param array<string, mixed> $data */
    public function selectShipping(Order $order, User $user, array $data): void
    {
        $order = $this->owned($order, $user);
        $this->mutable($order);
        Validator::make($data, [
            'address_id' => ['required', 'integer'], 'courier_company' => ['required', 'string', 'max:100'],
            'courier_type' => ['required', 'string', 'max:100'], 'shipping_cost' => ['required', 'string'],
        ])->validate();
        $address = $user->addresses()->whereKey($data['address_id'])->firstOrFail();
        $setting = StoreSetting::query()->firstOrFail();
        $payload = $this->payload($order, $address, $setting);
        $context = $this->selectionContext($order, $address, $setting);
        $rate = $this->verifiedRate($payload, $data);

        DB::transaction(function () use ($order, $user, $data, $context, $rate): void {
            $order = $this->owned($order, $user, lock: true);
            $this->mutable($order);
            $address = $user->addresses()->lockForUpdate()->whereKey($data['address_id'])->firstOrFail();
            $setting = StoreSetting::query()->lockForUpdate()->firstOrFail();
            if ($context !== $this->selectionContext($order, $address, $setting)) {
                $this->invalid('Item, alamat, atau toko berubah. Pilih ulang pengiriman.');
            }
            $shipments = $order->shipments()->lockForUpdate()->get();
            if ($shipments->count() > 1 || $shipments->contains(fn ($shipment) => $shipment->status->value !== 'pending' || $shipment->biteship_order_id !== null)) {
                $this->invalid('Pengiriman telah diproses. Hubungi admin.');
            }
            $order->shippingAddress()->updateOrCreate([], ['source_address_id' => $address->id, ...Arr::only($address->getAttributes(), self::ADDRESS_FIELDS)]);
            $shipment = $order->shipments()->updateOrCreate([], [
                'shipment_code' => $shipments->value('shipment_code') ?? 'SHP-'.Str::upper(Str::random(10)),
                ...Arr::only($rate, ['courier_company', 'courier_type', 'courier_service_name', 'price', 'duration']),
                'rate_response' => [...$rate['rate_response'], '_settlement_payload_hash' => $this->hash($this->payload($order, $address, $setting))],
            ]);
            $shipment->items()->delete();
            foreach ($order->items()->get() as $item) {
                $shipment->items()->create(['order_item_id' => $item->id, 'quantity' => $item->quantity]);
            }
            $shipment->statusHistories()->create(['status' => 'pending', 'description' => 'Pengiriman dipilih customer; belum dibooking.', 'occurred_at' => now()]);
            $summary = $this->summary($order);
            $order->update(['address_id' => $address->id, 'shipping_cost' => $rate['price'], 'shipping_selected_at' => now(), 'total' => Money::decimal(Money::add(Money::cents($summary['subtotal']), Money::cents($rate['price'])))]);
            if ($this->summary($order)['outstanding'] === '0.00') {
                $order->update(['payment_status' => PaymentStatus::Paid]);
            }
        }, 3);
    }

    public function pay(Order $order, User $user, string $amount): void
    {
        $order = $this->owned($order, $user);
        $amount = Money::decimal(Money::cents($amount));
        if ($order->isImported() && ! $order->isArchivedImport() && $order->payment_status === PaymentStatus::Paid
            && $order->wallet_amount === $amount && $this->summary($order)['outstanding'] === '0.00') {
            return;
        }
        $this->mutable($order);
        if (! $order->shipping_selected_at || $amount === '0.00' || $this->summary($order)['outstanding'] !== $amount) {
            $this->invalid('Pilih pengiriman dan bayar seluruh sisa tagihan.');
        }
        $setting = StoreSetting::query()->firstOrFail();
        $shipment = $order->shipments()->sole();
        $payload = $this->payload($order, $order->shippingAddress()->firstOrFail(), $setting);
        if (($shipment->rate_response['_settlement_payload_hash'] ?? null) !== $this->hash($payload)) {
            $this->invalid('Tarif atau alamat berubah. Pilih ulang pengiriman.');
        }
        $fingerprint = $this->fingerprint($order);
        $settingHash = $this->hash($setting->getAttributes());
        $this->verifiedRate($payload, ['courier_company' => $shipment->courier_company, 'courier_type' => $shipment->courier_type, 'shipping_cost' => $order->shipping_cost]);

        DB::transaction(function () use ($order, $user, $amount, $fingerprint, $settingHash): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $wallet = Wallet::query()->where('user_id', $user->id)->lockForUpdate()->first();
            $order = $this->owned($order, $user, lock: true);
            if ($order->payment_status === PaymentStatus::Paid && $order->wallet_amount === $amount
                && $this->summary($order)['outstanding'] === '0.00') {
                return;
            }
            $this->mutable($order);
            $setting = StoreSetting::query()->lockForUpdate()->firstOrFail();
            $shipments = $order->shipments()->lockForUpdate()->get();
            if ($shipments->count() !== 1 || $shipments->first()->status->value !== 'pending' || $shipments->first()->biteship_order_id !== null
                || $fingerprint !== $this->fingerprint($order) || $settingHash !== $this->hash($setting->getAttributes())
                || $this->summary($order)['outstanding'] !== $amount) {
                $this->invalid('Tagihan atau pengiriman berubah. Periksa ulang sebelum membayar.');
            }
            $before = Money::cents($wallet->balance ?? '0.00');
            $debit = Money::cents($amount);
            if (! $wallet || $before < $debit) {
                throw ValidationException::withMessages(['wallet_balance' => 'Saldo tidak mencukupi. Isi ulang saldo sebelum membayar.']);
            }
            $after = Money::decimal($before - $debit);
            $wallet->update(['balance' => $after]);
            $wallet->transactions()->create([
                'order_id' => $order->id, 'created_by' => $user->id,
                'type' => WalletTransactionType::OrderPayment, 'direction' => WalletTransactionDirection::Debit,
                'amount' => $amount, 'balance_before' => Money::decimal($before), 'balance_after' => $after,
            ]);
            $order->update(['wallet_amount' => $amount, 'payment_status' => PaymentStatus::Paid]);
            $order->statusHistories()->create([
                'status' => $order->status, 'changed_by' => $user->id, 'note' => 'Pelunasan pesanan melalui wallet.',
            ]);
        }, 3);
    }

    private function fingerprint(Order $order): string
    {
        return $this->hash([
            Arr::only($order->getAttributes(), ['id', 'source', 'subtotal', 'shipping_cost', 'total', 'shipping_selected_at']),
            $order->items()->orderBy('id')->get()->map(fn ($item) => $item->getAttributes())->all(),
            Arr::only($order->shippingAddress()->firstOrFail()->getAttributes(), self::ADDRESS_FIELDS),
            $order->shipments()->orderBy('id')->get()->map(fn ($shipment) => Arr::only($shipment->getAttributes(), ['id', 'courier_company', 'courier_type', 'price']))->all(),
        ]);
    }

    public function assertFulfillable(Order $order): void
    {
        if ($order->isImported() && ($order->isArchivedImport() || ! $order->shipping_selected_at || $order->payment_status !== PaymentStatus::Paid
            || $this->summary($order)['outstanding'] !== '0.00')) {
            $this->invalid('Pesanan import belum memiliki pengiriman dan pelunasan wallet.');
        }
    }

    private function owned(Order $order, User $user, bool $lock = false): Order
    {
        abort_unless($order->user_id === $user->id && $user->role->value === 'customer', 403);

        return Order::query()->where('user_id', $user->id)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($order->id);
    }

    private function mutable(Order $order): void
    {
        if (! $order->isImported() || $order->isArchivedImport() || ! in_array($order->status, [OrderStatus::Pending, OrderStatus::WaitingPreorder, OrderStatus::Processing, OrderStatus::Packing], true)
            || $order->payment_status === PaymentStatus::Paid) {
            $this->invalid('Pesanan tidak dapat diubah atau sudah dibayar.');
        }
    }

    /** @return array<string, mixed> */
    private function payload(Order $order, UserAddress|OrderShippingAddress $address, StoreSetting $setting): array
    {
        Validator::make($address->getAttributes(), Arr::except((new SaveAddressRequest)->rules(), ['label']))->validate();
        $items = $order->items()->orderBy('id')->get();
        if ($items->isEmpty() || $items->contains(fn ($item) => $item->quantity < 1 || $item->weight < 1)) {
            $this->invalid('Item atau berat pengiriman belum lengkap.');
        }

        foreach ($items as $item) {
            Validator::make($item->getAttributes(), [
                'height' => ['nullable', 'numeric', 'gt:0'],
                'length' => ['nullable', 'numeric', 'gt:0'],
                'width' => ['nullable', 'numeric', 'gt:0'],
            ])->validate();
        }

        return $this->rates->orderPayload($setting, $address, $items);
    }

    private function selectionContext(Order $order, UserAddress $address, StoreSetting $setting): string
    {
        return $this->hash([$this->payload($order, $address, $setting), $order->items()->orderBy('id')->get()->map(fn ($item) => $item->getAttributes())->all(), $address->getAttributes(), $setting->getAttributes()]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function verifiedRate(array $payload, array $data): array
    {
        $rate = collect($this->rates->get($payload, exact: true))->first(fn ($rate) => $rate['courier_company'] === $data['courier_company'] && $rate['courier_type'] === $data['courier_type']);
        if (! $rate || Money::cents($rate['price']) !== Money::cents($data['shipping_cost'])) {
            $this->invalid('Tarif berubah atau layanan tidak tersedia. Pilih ulang pengiriman.');
        }

        return $rate;
    }

    /** @param array<array-key, mixed> $value */
    private function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['settlement' => $message]);
    }
}
