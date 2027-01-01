<?php

namespace App\Services\Customer\Dashboard;

use App\Enums\BookSaleType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Customer\OrderSettlementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OrderListService
{
    public function __construct(private readonly OrderSettlementService $settlement) {}

    /** @return list<string> */
    public function etaMonths(User $user): array
    {
        return OrderItem::preorderEtas()
            ->whereIn('order_id', $user->orders()->select('id'))
            ->orderBy('eta')->pluck('eta')
            ->map(fn (string $date) => substr($date, 0, 7))
            ->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(User $user, array $filters): array
    {
        $code = $filters['order_code'] ?? null;
        $book = $filters['book'] ?? null;
        $eta = filled($filters['eta'] ?? null) ? Carbon::createFromFormat('!Y-m', $filters['eta']) : null;
        $paginator = Order::query()
            ->where('user_id', $user->id)
            ->with([
                'items',
                'items.book' => fn ($query) => $query->withTrashed(),
                'items.book.images' => fn ($query) => $query->orderByDesc('is_primary')->orderBy('sort_order'),
                'shipments' => fn ($query) => $query->latest('created_at')->latest('id'),
            ])
            ->withCount('shipments')
            ->withMin(['items as preorder_estimated_date' => fn ($query) => $query->where('sale_type', BookSaleType::Preorder)], 'preorder_estimated_date')
            ->withCasts(['preorder_estimated_date' => 'date'])
            ->search($filters['search'] ?? null)
            ->when(filled($code), fn ($orders) => $orders->where('order_code', 'like', "%{$code}%"))
            ->when(filled($book), fn ($orders) => $orders->whereHas('items', fn ($items) => $items->where('name', 'like', "%{$book}%")))
            ->etaMonth($eta)
            ->status(OrderStatus::tryFrom($filters['status'] ?? ''))
            ->paymentStatus(PaymentStatus::tryFrom($filters['payment'] ?? ''))
            ->latest()
            ->paginate(15)
            ->appends($filters);

        return [
            ...$paginator->toArray(),
            'data' => $paginator->getCollection()->map(function (Order $order): array {
                $images = $order->items->first()?->book?->images;
                $image = $images?->firstWhere('is_primary') ?? $images?->first();
                $settlement = null;
                if ($order->isImported()) {
                    try {
                        $summary = $this->settlement->summary($order, $order->items);
                        $settlement = [
                            'historical_dp' => $summary['historical_dp'],
                            'outstanding' => $order->isArchivedImport() || $order->status === OrderStatus::Cancelled
                                ? null : $summary['outstanding'],
                            'shipping_selected' => $summary['shipping_selected'],
                        ];
                    } catch (ValidationException) {
                        // Keep the list available when a historical record has inconsistent amounts.
                    }
                }

                return [
                    'id' => $order->id,
                    'order_code' => $order->order_code,
                    'source' => $order->source,
                    'item_summary' => ($order->items->isEmpty() ? 'Buku' : $order->items->first()->name)
                        .($order->items->count() > 1 ? ' +'.($order->items->count() - 1).' lainnya' : ''),
                    'primary_image' => $image ? [
                        'url' => Storage::disk('public')->url($image->image_path),
                        'alt_text' => $image->alt_text,
                    ] : null,
                    'quantity' => $order->items->sum('quantity'),
                    'total' => $order->total,
                    'settlement' => $settlement,
                    'status' => $order->getRawOriginal('status'),
                    'can_cancel' => ! $order->isImported() && in_array($order->status, [OrderStatus::Pending, OrderStatus::WaitingPreorder], true),
                    'payment_status' => $order->getRawOriginal('payment_status'),
                    'shipment_status' => $order->shipments->first()?->getRawOriginal('status'),
                    'preorder_estimated_date' => $order->getAttribute('preorder_estimated_date')?->toDateString(),
                    'shipments_count' => $order->shipments_count,
                    'created_at' => $order->created_at?->toISOString(),
                ];
            })->all(),
        ];
    }
}
