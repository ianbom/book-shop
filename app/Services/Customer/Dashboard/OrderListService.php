<?php

namespace App\Services\Customer\Dashboard;

use App\Enums\BookSaleType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Customer\OrderSettlementService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OrderListService
{
    public function __construct(private readonly OrderSettlementService $settlement) {}

    /** @return list<string> */
    public function preOrderCodes(User $user): array
    {
        return $this->orderPreOrderCodes($user)->where('code', '<>', '')
            ->distinct()->orderBy('code')->pluck('code')->all();
    }

    private function orderPreOrderCodes(User $user): Builder
    {
        $items = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('books', 'books.id', '=', 'order_items.book_id')
            ->leftJoin('pre_order_codes', fn (JoinClause $join) => $join
                ->on('pre_order_codes.id', '=', 'books.pre_order_code_id')
                ->where('orders.source', 'website'))
            ->where('orders.user_id', $user->id)
            ->where('order_items.sale_type', BookSaleType::Preorder->value)
            ->selectRaw('order_items.order_id, COALESCE(order_items.pre_order_code, pre_order_codes.code) AS code');

        return DB::query()->fromSub($items, 'order_codes');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(User $user, array $filters): array
    {
        $code = $filters['pre_order_code'] ?? null;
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
            ->when(filled($code), fn ($orders) => $orders->whereIn('orders.id',
                $this->orderPreOrderCodes($user)->where('code', $code)->select('order_id')))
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
