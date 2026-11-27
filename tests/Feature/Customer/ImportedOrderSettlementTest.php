<?php

use App\Models\Order;
use App\Models\Shipment;
use App\Models\StoreSetting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Customer\Dashboard\OrderCancellationService;
use App\Services\Customer\OrderSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('pays remaining books and shipping once while preserving processing and readiness', function () {
    [$order, $user, $address] = settlementOrder();
    $order->update(['status' => 'processing', 'import_metadata' => ['original_status' => 'processing']]);
    $order->shippingAddress()->delete();
    $wallet = $user->wallet()->create(['balance' => '100000.00']);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    expect($wallet->fresh()->balance)->toBe('100000.00');
    $service->pay($order, $user, '85000.00');
    $service->pay($order, $user, '85000.00');
    expect($wallet->fresh()->balance)->toBe('15000.00')
        ->and($order->fresh()->wallet_amount)->toBe('85000.00')
        ->and($order->fresh()->payment_status->value)->toBe('paid')
        ->and($order->fresh()->status->value)->toBe('processing')
        ->and($service->summary($order->fresh())['outstanding'])->toBe('0.00')
        ->and($order->items()->whereNotNull('preorder_ready_at')->exists())->toBeFalse();
    $service->assertFulfillable($order->fresh());
    expect(fn () => $service->selectShipping($order, $user, settlementShipping($address)))->toThrow(ValidationException::class);
    $this->assertDatabaseHas('wallet_transactions', ['type' => 'order_payment', 'direction' => 'debit', 'amount' => '85000.00', 'balance_before' => '100000.00', 'balance_after' => '15000.00']);
    $this->assertDatabaseCount('wallet_transactions', 1);
    $this->assertDatabaseCount('book_stock_movements', 0);
    $this->assertDatabaseCount('order_payment_submissions', 0);
});

it('blocks insufficient balance and partial payment without side effects', function () {
    [$order, $user, $address] = settlementOrder();
    $wallet = $user->wallet()->create(['balance' => '84999.99']);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    expect(fn () => $service->pay($order, $user, '84000.00'))->toThrow(ValidationException::class);
    expect(fn () => $service->pay($order, $user, '85000.00'))->toThrow(ValidationException::class);
    expect($wallet->fresh()->balance)->toBe('84999.99')->and($order->fresh()->payment_status->value)->toBe('unpaid');
    $this->assertDatabaseCount('wallet_transactions', 0);
});

it('does not debit again when another payment completes during rate verification', function () {
    [$order, $user, $address] = settlementOrder();
    $wallet = $user->wallet()->create(['balance' => '100000.00']);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    Http::swap(new Factory);
    $paid = false;
    Http::fake(function () use ($order, $user, $service, &$paid) {
        if (! $paid) {
            $paid = true;
            $service->pay($order, $user, '85000.00');
        }

        return Http::response(['success' => true, 'pricing' => [['courier_code' => 'jne', 'courier_service_code' => 'REG', 'price' => 20000]]]);
    });
    $service->pay($order, $user, '85000.00');
    expect($wallet->fresh()->balance)->toBe('15000.00');
    $this->assertDatabaseCount('wallet_transactions', 1);
});

it('preserves decimal cents and rolls back the debit when ledger storage fails', function () {
    [$order, $user, $address] = settlementOrder();
    $order->items()->firstOrFail()->update(['subtotal' => '110000.01']);
    $wallet = $user->wallet()->create(['balance' => '85000.02']);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    WalletTransaction::creating(fn () => throw new RuntimeException('test ledger rollback'));
    try {
        expect(fn () => $service->pay($order, $user, '85000.01'))->toThrow(RuntimeException::class);
    } finally {
        WalletTransaction::flushEventListeners();
    }
    expect($wallet->fresh()->balance)->toBe('85000.02')->and($order->fresh()->payment_status->value)->toBe('unpaid');
    $this->assertDatabaseCount('wallet_transactions', 0);
    $service->pay($order, $user, '85000.01');
    expect($wallet->fresh()->balance)->toBe('0.01');
});

it('rejects payment before shipping and reselection of a processed shipment', function () {
    [$order, $user, $address] = settlementOrder();
    $user->wallet()->create(['balance' => '100000.00']);
    $service = app(OrderSettlementService::class);
    expect(fn () => $service->pay($order, $user, '65000.00'))->toThrow(ValidationException::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    $order->shipments()->sole()->update(['biteship_order_id' => 'already-booked']);
    expect(fn () => $service->selectShipping($order, $user, settlementShipping($address)))->toThrow(ValidationException::class);
    expect(fn () => $service->pay($order, $user, '85000.00'))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('wallet_transactions', 0);
});

it('revalidates rates and allows unpaid shipping reselection', function () {
    [$order, $user, $address] = settlementOrder();
    $user->wallet()->create(['balance' => '100000.00']);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    $shipmentId = $order->shipments()->sole()->id;
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['api.biteship.com/v1/rates/couriers' => Http::response(['success' => true, 'pricing' => [['courier_code' => 'jne', 'courier_service_code' => 'REG', 'price' => 25000]]])]);
    expect(fn () => $service->pay($order, $user, '85000.00'))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('wallet_transactions', 0);
    $service->selectShipping($order, $user, [...settlementShipping($address), 'shipping_cost' => '25000.00']);
    expect($order->shipments()->sole()->id)->toBe($shipmentId);
    $service->pay($order, $user, '90000.00');
    expect($user->wallet->balance)->toBe('10000.00');
});

it('automatically settles a zero balance on shipping save without a wallet debit', function () {
    [$order, $user, $address] = settlementOrder();
    foreach ($order->items as $item) {
        $item->update(['historical_paid' => $item->subtotal]);
    }
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['api.biteship.com/v1/rates/couriers' => Http::response(['success' => true, 'pricing' => [['courier_code' => 'jne', 'courier_service_code' => 'REG', 'price' => 0]]])]);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, [...settlementShipping($address), 'shipping_cost' => '0.00']);
    expect($order->fresh()->payment_status->value)->toBe('paid')->and($order->fresh()->wallet_amount)->toBe('0.00');
    $service->assertFulfillable($order->fresh());
    $this->assertDatabaseCount('wallet_transactions', 0);
});

it('rechecks the payment snapshot under lock after the provider request', function () {
    [$order, $user, $address] = settlementOrder();
    $wallet = $user->wallet()->create(['balance' => '100000.00']);
    $service = app(OrderSettlementService::class);
    $service->selectShipping($order, $user, settlementShipping($address));
    Http::swap(new Factory);
    Http::fake(function () use ($order) {
        $order->items()->firstOrFail()->update(['weight' => 900]);

        return Http::response(['success' => true, 'pricing' => [['courier_code' => 'jne', 'courier_service_code' => 'REG', 'price' => 20000]]]);
    });
    expect(fn () => $service->pay($order, $user, '85000.00'))->toThrow(ValidationException::class);
    expect($wallet->fresh()->balance)->toBe('100000.00');
    $this->assertDatabaseCount('wallet_transactions', 0);
});

it('authorizes payment endpoints and exposes wallet balance without transfer controls', function () {
    [$order, $user, $address] = settlementOrder();
    $user->wallet()->create(['balance' => '100000.00']);
    $base = '/customer/dashboard/orders/'.$order->id.'/settlement';
    $this->actingAs(User::factory()->create(['role' => 'customer']))->post($base.'/payment', ['amount' => '85000.00'])->assertNotFound();
    $this->actingAs($user)->post($base.'/shipping', settlementShipping($address))->assertRedirect();
    $this->withoutVite()->get('/customer/dashboard/orders/'.$order->id)->assertOk()->assertInertia(fn ($page) => $page
        ->where('settlement_balance', '100000.00')->where('order.settlement.summary.wallet_paid', '0.00')
        ->missing('settlement_banks')->missing('order.settlement.submissions'));
    $this->post($base.'/payment', ['amount' => '85000.00'])->assertRedirect()->assertSessionHasNoErrors();
    $this->post($base.'/payment', ['amount' => '85000.00'])->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseCount('wallet_transactions', 1);
});

function settlementOrder(): array
{
    $user = User::factory()->create(['role' => 'customer']);
    $order = Order::factory()->create(['user_id' => $user->id, 'source' => 'imported', 'import_metadata' => ['original_status' => 'waiting_preorder'], 'status' => 'waiting_preorder', 'subtotal' => '155000.00', 'total' => '155000.00']);
    $order->items()->createMany([
        ['name' => 'Buku Pertama', 'category' => 'others', 'value' => '60000', 'quantity' => 2, 'weight' => 300, 'subtotal' => '110000', 'line_discount' => '10000', 'historical_dp' => '50000', 'historical_paid' => '80000', 'sale_type' => 'preorder', 'pre_order_code' => 'PO-01'],
        ['name' => 'Buku Kedua', 'category' => 'others', 'value' => '50000', 'quantity' => 1, 'weight' => 500, 'subtotal' => '45000', 'line_discount' => '5000', 'historical_dp' => '20000', 'historical_paid' => '10000', 'sale_type' => 'preorder', 'pre_order_code' => 'PO-02'],
    ]);
    $order->shippingAddress()->create(['destination_contact_name' => 'Customer', 'destination_contact_phone' => null, 'destination_address' => 'Alamat lama', 'destination_postal_code' => '01234']);
    $address = $user->addresses()->create(['label' => 'Rumah', 'destination_contact_name' => 'Customer', 'destination_contact_phone' => '+6281234567890', 'destination_contact_email' => 'customer@example.com', 'destination_address' => 'Alamat lengkap', 'destination_postal_code' => '01234', 'destination_area_id' => 'destination-area', 'subdistrict_name' => 'Desa', 'destination_latitude' => '-6.2', 'destination_longitude' => '106.8']);
    StoreSetting::factory()->create(['origin_area_id' => 'origin-area', 'bank_accounts' => [['bank_name' => 'Bank Contoh', 'account_number' => '001234', 'account_holder' => 'Toko']]]);
    config(['services.biteship.key' => 'test-key']);
    Http::preventStrayRequests();
    Http::fake(['api.biteship.com/v1/rates/couriers' => Http::response(['success' => true, 'pricing' => [['courier_code' => 'jne', 'courier_service_code' => 'REG', 'courier_service_name' => 'Regular', 'price' => 20000, 'duration' => '2-3 hari']]])]);
    Storage::fake('local');

    return [$order, $user, $address];
}

function settlementShipping($address): array
{
    return ['address_id' => $address->id, 'courier_company' => 'jne', 'courier_type' => 'REG', 'shipping_cost' => '20000.00'];
}

it('rejects direct customer mutations of fully paid import archives', function (string $status) {
    [$order, $user, $address] = settlementOrder();
    $order->update(['status' => $status === 'delivered' ? 'shipping' : 'completed', 'payment_status' => 'paid', 'import_metadata' => ['original_status' => $status]]);
    foreach ($order->items as $item) {
        $item->update(['historical_paid' => $item->subtotal]);
    }
    $saved = $order->fresh()->getAttributes();
    $snapshot = $order->shippingAddress()->firstOrFail()->getAttributes();
    $service = app(OrderSettlementService::class);
    expect(fn () => $service->rates($order, $address))->toThrow(ValidationException::class);
    $this->withoutVite()->actingAs($user)->get('/customer/dashboard/orders/'.$order->id)->assertOk();
    $this->post('/customer/dashboard/orders/'.$order->id.'/settlement/shipping', settlementShipping($address))->assertSessionHasErrors('settlement');
    expect(fn () => $service->pay($order, $user, '1.00'))->toThrow(ValidationException::class);
    expect(fn () => app(OrderCancellationService::class)->cancel($order, $user))->toThrow(ValidationException::class);
    expect($order->fresh()->getAttributes())->toBe($saved)
        ->and($order->shippingAddress()->firstOrFail()->getAttributes())->toBe($snapshot)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();
    Http::assertNothingSent();
    $this->assertDatabaseCount('order_payment_submissions', 0);
    $this->assertDatabaseCount('shipments', 0);
})->with(['delivered', 'completed']);

it('derives LAWAS totals and snapshot rates without cart or master data', function () {
    [$order, , $address] = settlementOrder();
    $service = app(OrderSettlementService::class);
    expect($service->summary($order))->toMatchArray(['subtotal' => '155000.00', 'historical_dp' => '70000.00', 'historical_paid' => '90000.00', 'wallet_paid' => '0.00', 'outstanding_books' => '65000.00', 'outstanding' => '65000.00', 'weight' => 1100, 'shipping_selected' => false]);
    expect($service->rates($order, $address)[0]['price'])->toBe('20000.00');
    Http::assertSent(fn ($request) => count($request['items']) === 2 && $request['items'][0]['name'] === 'Buku Pertama' && $request['items'][0]['quantity'] === 2 && $request['items'][0]['weight'] === 300 && ! array_key_exists('height', $request['items'][0]));
    expect(Order::count())->toBe(1);
    $this->assertDatabaseCount('shipments', 0);
});

it('rolls back the shipping claim when a later write fails', function () {
    [$order, $user, $address] = settlementOrder();
    $snapshot = $order->shippingAddress()->firstOrFail()->getAttributes();
    Shipment::creating(fn () => throw new RuntimeException('test rollback'));
    try {
        expect(fn () => app(OrderSettlementService::class)->selectShipping($order, $user, settlementShipping($address)))->toThrow(RuntimeException::class);
    } finally {
        Shipment::flushEventListeners();
    }
    expect($order->fresh()->shipping_selected_at)->toBeNull()->and($order->shippingAddress()->firstOrFail()->getAttributes())->toBe($snapshot);
    $this->assertDatabaseCount('shipments', 0);
});

it('rejects invalid snapshot dimensions before requesting rates', function () {
    [$order, , $address] = settlementOrder();
    $order->items()->firstOrFail()->update(['height' => '-1']);
    expect(fn () => app(OrderSettlementService::class)->rates($order, $address))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('rejects foreign owners archived imports and forged shipping prices', function () {
    [$order, $user, $address] = settlementOrder();
    $service = app(OrderSettlementService::class);
    expect(fn () => $service->selectShipping($order, User::factory()->create(), settlementShipping($address)))->toThrow(HttpException::class);
    expect(fn () => $service->selectShipping($order, $user, [...settlementShipping($address), 'shipping_cost' => '1']))->toThrow(ValidationException::class);
    $order->update(['import_metadata' => ['original_status' => 'shipping']]);
    expect(fn () => $service->rates($order->fresh(), $address))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('shipments', 0);
});

it('revalidates item and address changes made during the provider request', function () {
    [$order, $user, $address] = settlementOrder();
    Http::fake(function () use ($order) {
        $order->items()->firstOrFail()->update(['weight' => 900]);

        return Http::response(['success' => true, 'pricing' => [['courier_code' => 'jne', 'courier_service_code' => 'REG', 'price' => 20000]]]);
    });
    expect(fn () => app(OrderSettlementService::class)->selectShipping($order, $user, settlementShipping($address)))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('shipments', 0);
    expect($order->fresh()->shipping_selected_at)->toBeNull();
});
