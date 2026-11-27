<?php

use App\Enums\OrderStatus;
use App\Enums\ShipmentStatus;
use App\Models\Order;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\Admin\BiteshipBookingService;
use App\Services\Admin\BiteshipShipmentService;
use App\Services\Admin\OrderStatusService;
use App\Services\Admin\ShipmentStatusService;
use App\Services\Customer\Dashboard\OrderCancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function fulfillmentOrder(): array
{
    $user = User::factory()->create(['role' => 'customer']);
    $admin = User::factory()->create(['role' => 'admin']);
    $order = Order::factory()->create(['user_id' => $user->id, 'source' => 'imported', 'import_metadata' => ['original_status' => 'pending'], 'subtotal' => '110000', 'shipping_cost' => '20000', 'total' => '130000', 'shipping_selected_at' => now()]);
    $order->items()->create(['name' => 'Buku', 'sale_type' => 'preorder', 'value' => '60000', 'quantity' => 2, 'weight' => 300, 'subtotal' => '110000', 'line_discount' => '10000', 'historical_paid' => '80000', 'historical_dp' => '50000']);
    $order->shippingAddress()->create(['destination_contact_name' => 'Customer', 'destination_contact_phone' => '+6281234567890', 'destination_address' => 'Alamat', 'destination_postal_code' => '01234']);
    $order->shipments()->create(['shipment_code' => 'SHP-WALLET', 'courier_company' => 'jne', 'courier_type' => 'REG', 'price' => '20000']);
    Http::preventStrayRequests();

    return [null, $admin, $order, $user];
}

it('removes order transfer submission review and proof routes', function () {
    expect(Route::has('customer.dashboard.orders.settlement.submissions'))->toBeFalse()
        ->and(Route::has('admin.order-payments.update'))->toBeFalse()
        ->and(Route::has('order-payments.proof'))->toBeFalse();
});

it('shows wallet settlement on admin detail and lists without manual reviews', function () {
    [, $admin, $order] = fulfillmentOrder();
    $this->withoutVite()->actingAs($admin)->get('/admin/orders')->assertOk()->assertInertia(fn ($page) => $page
        ->has('orders.data', 1)->where('orders.data.0.id', $order->id)->missing('orders.data.0.pending_review'));
    $this->get('/admin/orders/'.$order->id)->assertOk()->assertInertia(fn ($page) => $page
        ->where('order.settlement.summary.wallet_paid', '0.00')->where('order.settlement.summary.outstanding', '50000.00')
        ->missing('order.settlement.submissions'));
});

it('blocks manual imported shipping charges and archived shipment mutation paths', function () {
    [$submission, $admin, $order] = fulfillmentOrder();
    $this->actingAs($admin)->patch('/admin/orders/'.$order->id.'/shipping-cost', ['shipping_cost' => '1000'])->assertSessionHasErrors('shipping_cost');
    $shipment = $order->shipments()->firstOrFail();
    $shipment->update(['biteship_order_id' => 'historical-provider-id']);
    $order->update(['import_metadata' => ['original_status' => 'shipping']]);
    expect(fn () => app(BiteshipBookingService::class)->book($order->fresh(), $shipment->fresh()))->toThrow(ValidationException::class);
    expect(fn () => app(BiteshipShipmentService::class)->synchronize($shipment))->toThrow(ValidationException::class);
    expect(fn () => app(ShipmentStatusService::class)->update($shipment, ShipmentStatus::Delivered, 'Delivered', $admin))->toThrow(ValidationException::class);
    expect(fn () => app(BiteshipShipmentService::class)->apply($shipment->fresh(), ['status' => 'delivered']))->toThrow(ValidationException::class);
    expect($shipment->fresh()->status->value)->toBe('pending');
    Http::assertNothingSent();
});

it('fulfills an wallet-paid active import through booking and delivery without becoming an archive', function () {
    [$submission, $admin, $order] = fulfillmentOrder();
    $shipment = $order->shipments()->firstOrFail();
    $shipment->items()->create(['order_item_id' => $order->items()->firstOrFail()->id, 'quantity' => 2]);
    StoreSetting::factory()->create();
    config(['services.biteship.key' => 'test-key']);
    Http::fake([
        'api.biteship.com/v1/orders' => Http::response(['success' => true, 'id' => 'import-provider', 'status' => 'confirmed']),
        'api.biteship.com/v1/orders/import-provider' => Http::response(['success' => true, 'id' => 'import-provider', 'status' => 'delivered', 'courier' => ['waybill_id' => 'IMPORT-WB']]),
    ]);
    $order->update(['wallet_amount' => '50000.00', 'payment_status' => 'paid']);
    $user = $order->user;
    $wallet = $user->wallet()->create(['balance' => '0.00']);
    $wallet->transactions()->create(['order_id' => $order->id, 'created_by' => $user->id, 'type' => 'order_payment', 'direction' => 'debit', 'amount' => '50000.00', 'balance_before' => '50000.00', 'balance_after' => '0.00']);
    foreach ([OrderStatus::Processing, OrderStatus::Packing, OrderStatus::Shipping] as $status) {
        app(OrderStatusService::class)->update($order->fresh(), $status, null, $admin);
    }
    expect($order->fresh()->status)->toBe(OrderStatus::Shipping)
        ->and($order->fresh()->isArchivedImport())->toBeFalse()
        ->and($shipment->fresh()->biteship_order_id)->toBe('import-provider');
    app(BiteshipBookingService::class)->book($order->fresh(), $shipment->fresh());
    Http::assertSentCount(1);
    app(BiteshipShipmentService::class)->synchronize($shipment->fresh());
    app(BiteshipShipmentService::class)->synchronize($shipment->fresh());
    expect($order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($order->fresh()->isArchivedImport())->toBeFalse()
        ->and($shipment->fresh()->waybill_id)->toBe('IMPORT-WB')
        ->and($order->statusHistories()->where('status', 'completed')->count())->toBe(1)
        ->and($shipment->statusHistories()->where('status', 'delivered')->count())->toBe(1);
    $this->assertDatabaseCount('wallet_transactions', 1);
    $this->assertDatabaseCount('book_stock_movements', 0);
    Http::assertSentCount(3);
});

it('blocks imported cancellation and fulfillment before wallet settlement', function () {
    [, $admin, $order, $user] = fulfillmentOrder();
    expect(fn () => app(OrderStatusService::class)->update($order, OrderStatus::Cancelled, null, $admin))->toThrow(ValidationException::class);
    expect(fn () => app(OrderCancellationService::class)->cancel($order, $user))->toThrow(ValidationException::class);
    expect(fn () => app(OrderStatusService::class)->update($order, OrderStatus::Processing, null, $admin))->toThrow(ValidationException::class);
    expect($order->fresh()->status->value)->toBe('pending');
    $this->assertDatabaseCount('book_stock_movements', 0);
});
