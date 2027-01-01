<?php

namespace App\Services\Admin;

use App\Enums\BookSaleType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\TopupStatus;
use App\Enums\UserRole;
use App\Enums\WalletTransactionType;
use App\Models\Book;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Shipment;
use App\Models\VoucherUsage;
use App\Models\Wallet;
use App\Models\WalletTopup;
use App\Models\WalletTransaction;
use App\Services\Customer\OrderSettlementService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardDataService
{
    /** @return array<string, mixed> */
    public function data(int $period): array
    {
        $today = Carbon::today();
        $start = $today->copy()->subDays($period - 1);
        $end = $today->copy()->endOfDay();
        $risk = Book::query()->where('is_active', true)->where('sale_type', BookSaleType::ReadyStock)->where('stock', '<=', 5);
        $lowStock = (clone $risk)->orderBy('stock')->orderBy('id')->limit(6)->get(['id', 'title', 'author', 'stock']);
        $readyImports = [];
        $awaitingSettlement = 0;
        $activeStatuses = [OrderStatus::Pending, OrderStatus::WaitingPreorder, OrderStatus::Processing, OrderStatus::Packing];
        foreach (Order::query()->where('source', 'imported')->whereIn('status', [...$activeStatuses, OrderStatus::Shipping])
            ->with('items')->lazyById() as $order) {
            if ($order->isArchivedImport()) {
                continue;
            }
            $ready = $order->shipping_selected_at !== null && $order->payment_status === PaymentStatus::Paid
                && app(OrderSettlementService::class)->summary($order)['outstanding'] === '0.00';
            if ($ready) {
                $readyImports[] = $order->id;
            } elseif (in_array($order->status, $activeStatuses, true)) {
                $awaitingSettlement++;
            }
        }
        $processable = fn ($query) => $query->where(fn ($orders) => $orders->where('source', 'website')->orWhereIn('id', $readyImports));
        $pendingOrders = Order::query()->where('status', OrderStatus::Pending)->where($processable)->count();

        $trendStart = $today->copy()->startOfMonth()->subMonths(11);
        $monthlyTotals = DB::table('orders')->where('source', 'website')->whereBetween('created_at', [$trendStart, $end])
            ->selectRaw('SUBSTR(created_at, 1, 7) AS month, COUNT(*) AS total')
            ->groupBy('month')->pluck('total', 'month');
        $months = [];
        for ($offset = 0; $offset < 12; $offset++) {
            $month = $trendStart->copy()->addMonths($offset)->format('Y-m');
            $months[] = ['month' => $month, 'count' => (int) ($monthlyTotals[$month] ?? 0)];
        }
        $statusTotals = DB::table('orders')->where('source', 'website')->whereBetween('created_at', [$start, $end])
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $statuses = [
            OrderStatus::Pending, OrderStatus::WaitingPreorder, OrderStatus::Processing,
            OrderStatus::Packing, OrderStatus::Shipping, OrderStatus::Completed,
            OrderStatus::Cancelled,
        ];

        return [
            'operational' => [
                'orders_to_process' => Order::query()->whereIn('status', [
                    OrderStatus::Pending, OrderStatus::Processing, OrderStatus::Packing,
                ])->where($processable)->count(),
                'pending_orders' => $pendingOrders,
                'awaiting_settlement' => $awaitingSettlement,
                'pending_topups' => WalletTopup::query()->where('status', TopupStatus::Pending)->count(),
                'pending_shipments' => Shipment::query()->where('status', ShipmentStatus::Pending)
                    ->whereHas('order', fn ($query) => $query->where('status', '!=', OrderStatus::Cancelled)->where($processable))->count(),
                'risky_stock' => (clone $risk)->count(),
            ],
            'finance' => $this->finance(),
            'trend' => [
                'months' => $months,
                'total' => array_sum(array_column($months, 'count')),
            ],
            'statusRange' => ['from' => $start->toDateString(), 'to' => $end->toDateString()],
            'statusCounts' => array_map(fn (OrderStatus $status) => [
                'status' => $status->value,
                'count' => (int) ($statusTotals[$status->value] ?? 0),
            ], $statuses),
            'recentOrders' => Order::query()->with(['user:id,name', 'items:id,order_id,name,quantity'])
                ->latest()->limit(8)->get()->map(fn (Order $order) => [
                    'id' => $order->id,
                    'order_code' => $order->order_code,
                    'source' => $order->source,
                    'customer_name' => $order->user->name ?? 'Customer',
                    'item_summary' => $order->items->first()->name ?? 'Buku',
                    'quantity' => $order->items->sum('quantity'),
                    'total' => $order->total,
                    'status' => $order->status->value,
                    'created_at' => $order->created_at?->toISOString(),
                ])->all(),
            'actions' => ['low_stock_books' => $lowStock->toArray()],
        ];
    }

    /** @return array<string, string> */
    private function finance(): array
    {
        $customerTransactions = fn () => WalletTransaction::query()->whereHas('wallet.user',
            fn ($query) => $query->where('role', UserRole::Customer));
        $payments = $customerTransactions()->where('type', WalletTransactionType::OrderPayment);
        $gross = (float) (clone $payments)->sum('amount');
        $perOrder = (clone $payments)->select('order_id')->selectRaw('SUM(amount) AS amount')->groupBy('order_id');
        $shippingByOrder = Shipment::query()->select('order_id')->selectRaw('SUM(price) AS amount')->groupBy('order_id');
        $shipping = (float) DB::query()->fromSub($perOrder->toBase(), 'payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->leftJoinSub($shippingByOrder->toBase(), 'shipments', 'shipments.order_id', '=', 'payments.order_id')
            ->selectRaw('COALESCE(SUM(CASE WHEN payments.amount < COALESCE(shipments.amount, orders.shipping_cost) THEN payments.amount ELSE COALESCE(shipments.amount, orders.shipping_cost) END), 0) AS total')
            ->value('total');
        $money = fn (float $amount): string => number_format($amount, 2, '.', '');

        $historical = BigDecimal::of('0.00');
        foreach (OrderItem::query()->whereHas('order', fn ($query) => $query->where('source', 'imported'))
            ->select(['id', 'historical_paid'])->lazyById() as $item) {
            $historical = $historical->plus($item->historical_paid);
        }
        $importedWallet = BigDecimal::of('0.00');
        foreach ($customerTransactions()->where('type', WalletTransactionType::OrderPayment)
            ->whereHas('order', fn ($query) => $query->where('source', 'imported'))->lazyById() as $transaction) {
            $importedWallet = $importedWallet->plus($transaction->amount);
        }

        return [
            'imported_historical_paid' => (string) $historical,
            'imported_wallet_paid' => (string) $importedWallet,
            'customer_wallet_balance' => $money((float) Wallet::query()->whereHas('user',
                fn ($query) => $query->where('role', UserRole::Customer))->sum('balance')),
            'gross_order_payments' => $money($gross),
            'refunds' => $money((float) $customerTransactions()->where('type', WalletTransactionType::OrderRefund)->sum('amount')),
            'book_spend' => $money(max(0, $gross - $shipping)),
            'shipping_spend' => $money($shipping),
            'voucher_discounts' => $money((float) VoucherUsage::query()
                ->whereHas('order', fn ($query) => $query->where('status', '!=', OrderStatus::Cancelled))
                ->sum('discount_amount')),
        ];
    }
}
