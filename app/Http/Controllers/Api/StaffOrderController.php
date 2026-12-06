<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockHold;
use App\Services\CanteenCache;
use App\Services\StockHoldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StaffOrderController extends Controller
{
    private const ALLOWED_TRANSITIONS = [
        'pending' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    public function __construct(
        protected StockHoldService $stockHoldService
    ) {}

    /**
     * Get live filtered orders for kitchen fulfillment queue.
     */
    public function index(Request $request): JsonResponse
    {
        // Throttle lazy hold cleanup across polling tablets (max once per 30s)
        $cacheStore = CanteenCache::store();
        if (! $cacheStore->has('canteena:holds:last_sweep')) {
            $cacheStore->put('canteena:holds:last_sweep', true, 30);
            $this->stockHoldService->releaseExpiredCashHolds(5);
        }

        $limit = min(150, max(1, $request->integer('limit', 150)));

        $query = Order::with([
            'orderItems.menuItem:id,name',
            'paymentRecord:id,order_id,method,status,amount,cash_received,change_amount,reference_number,proof_image_url',
            'stockHolds' => fn ($q) => $q->where('status', 'active'),
        ])->latest();

        if ($request->filled('status')) {
            $statuses = array_filter(array_map('trim', explode(',', (string) $request->query('status'))));
            $query->whereIn('status', $statuses)->limit($limit);
        } else {
            // Keep polling fast at scale: always include all active queue orders plus recent finished orders
            $query->where(function ($q) {
                $q->whereIn('status', ['pending', 'preparing', 'ready'])
                    ->orWhere('order_date', '>=', now()->subDays(2)->toDateString());
            })->limit($limit);
        }

        $orders = $query->get()->map(fn (Order $order) => $this->formatStaffOrder($order));

        return ApiResponse::success([
            'orders' => $orders,
        ], 'Staff orders retrieved successfully');
    }

    /**
     * Advance order status enforcing strict state transitions: pending -> preparing -> ready -> completed.
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:pending,preparing,ready,completed,cancelled',
        ]);

        $targetStatus = $validated['status'];

        $result = DB::transaction(function () use ($request, $id, $targetStatus) {
            $order = $this->resolveOrderForUpdateOrFail($id);

            if ($order->status === $targetStatus) {
                return ['order' => $order];
            }

            $previousStatus = $order->status;
            $allowed = self::ALLOWED_TRANSITIONS[$previousStatus] ?? [];
            if (! in_array($targetStatus, $allowed, true)) {
                return [
                    'error' => ApiResponse::error(
                        "Cannot transition order from '{$previousStatus}' to '{$targetStatus}'.",
                        409
                    ),
                ];
            }

            $order->status = $targetStatus;
            if ($targetStatus === 'completed') {
                $order->completed_at = $order->completed_at ?? now();
            }
            $order->save();

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'update_order_status',
                'entity_type' => 'orders',
                'entity_id' => (string) $order->id,
                'details' => [
                    'queue_number' => $order->formatted_queue_number,
                    'from' => $previousStatus,
                    'to' => $targetStatus,
                ],
                'ip_address' => $request->ip(),
            ]);

            return ['order' => $order];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return ApiResponse::success($result['order'], 'Order status updated to '.$targetStatus);
    }

    /**
     * Verify GCash proof or Cash payment, validate/store cash received & sukli, and commit stock holds.
     */
    public function verifyPayment(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'required|string|in:verify,reject',
            'reason' => 'nullable|string|max:500',
            'cash_received' => 'nullable|numeric|min:0',
        ]);

        $result = DB::transaction(function () use ($request, $id, $validated) {
            $order = $this->resolveOrderForUpdateOrFail($id, ['paymentRecord', 'stockHolds']);

            if ($order->status !== 'pending') {
                return [
                    'error' => ApiResponse::error(
                        "Order is already '{$order->status}' and cannot be verified or rejected again.",
                        409
                    ),
                ];
            }

            if ($validated['action'] === 'verify') {
                $cashReceived = isset($validated['cash_received']) ? round((float) $validated['cash_received'], 2) : null;
                $orderTotal = round((float) $order->total_amount, 2);

                if ($cashReceived !== null && $cashReceived < $orderTotal) {
                    return [
                        'error' => ApiResponse::error(
                            'Cash received must be greater than or equal to the order total.',
                            422,
                            ['cash_received' => ['Cash received is less than the order total.']]
                        ),
                    ];
                }

                $changeAmount = $cashReceived !== null ? round($cashReceived - $orderTotal, 2) : null;

                if ($order->paymentRecord) {
                    $order->paymentRecord->status = 'verified';
                    $order->paymentRecord->verified_by_user_id = $request->user()?->id;
                    $order->paymentRecord->verified_at = now();
                    if ($cashReceived !== null) {
                        $order->paymentRecord->cash_received = $cashReceived;
                        $order->paymentRecord->change_amount = $changeAmount;
                    }
                    $order->paymentRecord->save();
                }

                $order->status = 'preparing';
                $order->save();

                $this->stockHoldService->commitHolds($order);

                AuditLog::create([
                    'user_id' => $request->user()?->id,
                    'action' => 'verify_payment',
                    'entity_type' => 'orders',
                    'entity_id' => (string) $order->id,
                    'details' => [
                        'queue_number' => $order->formatted_queue_number,
                        'method' => $order->paymentRecord?->method ?? 'counter_cash',
                        'amount' => $orderTotal,
                        'cash_received' => $cashReceived,
                        'change_amount' => $changeAmount,
                    ],
                    'ip_address' => $request->ip(),
                ]);

                return [
                    'order' => $order->fresh(['paymentRecord']),
                    'message' => 'Payment verified and stock holds committed',
                ];
            }

            if ($order->paymentRecord) {
                $order->paymentRecord->status = 'rejected';
                $order->paymentRecord->rejection_reason = $validated['reason'] ?? 'Payment rejected by staff';
                $order->paymentRecord->save();
            }

            $order->status = 'cancelled';
            $order->cancellation_reason = $validated['reason'] ?? 'Payment rejected';
            $order->save();

            $this->stockHoldService->releaseOrderHolds($order);

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'reject_payment',
                'entity_type' => 'orders',
                'entity_id' => (string) $order->id,
                'details' => ['reason' => $validated['reason'] ?? 'Payment rejected'],
                'ip_address' => $request->ip(),
            ]);

            return [
                'order' => $order->fresh(['paymentRecord']),
                'message' => 'Payment rejected and stock holds released',
            ];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return ApiResponse::success($result['order'], $result['message']);
    }

    /**
     * Cancel order with mandatory reason and return inventory.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $result = DB::transaction(function () use ($request, $id, $validated) {
            $order = $this->resolveOrderForUpdateOrFail($id);

            if (in_array($order->status, ['completed', 'cancelled'], true)) {
                return [
                    'error' => ApiResponse::error(
                        "Order is already '{$order->status}' and cannot be cancelled.",
                        409
                    ),
                ];
            }

            $order->status = 'cancelled';
            $order->cancellation_reason = $validated['reason'];
            $order->save();

            $this->stockHoldService->releaseOrderHolds($order, true);

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'cancel_order',
                'entity_type' => 'orders',
                'entity_id' => (string) $order->id,
                'details' => ['reason' => $validated['reason']],
                'ip_address' => $request->ip(),
            ]);

            return ['order' => $order];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return ApiResponse::success($result['order'], 'Order cancelled and inventory restored');
    }

    /**
     * Edit order items, quantities, and notes while keeping stock holds and totals consistent.
     */
    public function updateItems(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.menu_item_id' => 'required_without:items.*.id|integer|exists:menu_items,id',
            'items.*.id' => 'sometimes|integer|exists:menu_items,id',
            'items.*.quantity' => 'required|integer|min:1|max:99',
            'items.*.custom_notes' => 'nullable|string|max:500',
            'reason' => 'nullable|string|max:500',
        ]);

        $result = DB::transaction(function () use ($request, $id, $validated) {
            $order = $this->resolveOrderForUpdateOrFail($id, ['orderItems', 'paymentRecord', 'stockHolds']);

            if (in_array($order->status, ['completed', 'cancelled'], true)) {
                return [
                    'error' => ApiResponse::error(
                        "Order is already '{$order->status}' and its items cannot be edited.",
                        409
                    ),
                ];
            }

            $oldQtyByMenuId = [];
            $existingUnitPriceByMenuId = [];
            foreach ($order->orderItems as $existingItem) {
                $menuId = (int) $existingItem->menu_item_id;
                $oldQtyByMenuId[$menuId] = ($oldQtyByMenuId[$menuId] ?? 0) + (int) $existingItem->quantity;
                if (! isset($existingUnitPriceByMenuId[$menuId])) {
                    $existingUnitPriceByMenuId[$menuId] = (float) $existingItem->unit_price;
                }
            }

            $newQtyByMenuId = [];
            foreach ($validated['items'] as $line) {
                $menuId = (int) ($line['menu_item_id'] ?? $line['id']);
                $newQtyByMenuId[$menuId] = ($newQtyByMenuId[$menuId] ?? 0) + (int) $line['quantity'];
            }

            $allMenuIds = array_values(array_unique(array_merge(
                array_keys($oldQtyByMenuId),
                array_keys($newQtyByMenuId)
            )));
            sort($allMenuIds);

            $menuItemsMap = MenuItem::whereIn('id', $allMenuIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($allMenuIds as $menuId) {
                $menuItem = $menuItemsMap->get($menuId);
                if (! $menuItem) {
                    return ['error' => ApiResponse::error("Menu item #{$menuId} not found.", 404)];
                }

                $oldQty = $oldQtyByMenuId[$menuId] ?? 0;
                $newQty = $newQtyByMenuId[$menuId] ?? 0;
                $delta = $newQty - $oldQty;

                if ($delta > 0) {
                    if ($menuItem->is_sold_out || $menuItem->current_stock < $delta) {
                        return [
                            'error' => ApiResponse::error(
                                "Insufficient stock for '{$menuItem->name}'. Only {$menuItem->current_stock} remaining.",
                                409
                            ),
                        ];
                    }

                    $menuItem->current_stock -= $delta;
                    if ($menuItem->current_stock <= 0) {
                        $menuItem->is_sold_out = true;
                    }
                    $menuItem->save();
                } elseif ($delta < 0) {
                    $menuItem->current_stock += abs($delta);
                    if ($menuItem->current_stock > 0 && $menuItem->is_sold_out) {
                        $menuItem->is_sold_out = false;
                    }
                    $menuItem->save();
                }
            }

            $previousTotal = (float) $order->total_amount;
            $newSubtotal = 0.00;
            $newOrderItemRows = [];
            $newHoldRows = [];
            $now = now();

            $activeHoldExpiresAt = $order->stockHolds
                ->where('status', 'active')
                ->min('expires_at');
            $holdStatus = $order->status === 'pending' ? 'active' : 'committed';
            $holdExpiresAt = $holdStatus === 'active'
                ? ($activeHoldExpiresAt ?? now()->addMinutes(10))
                : $now;

            foreach ($validated['items'] as $line) {
                $menuId = (int) ($line['menu_item_id'] ?? $line['id']);
                $menuItem = $menuItemsMap->get($menuId);
                $quantity = (int) $line['quantity'];
                $unitPrice = $existingUnitPriceByMenuId[$menuId] ?? (float) $menuItem->price;
                $lineSubtotal = round($unitPrice * $quantity, 2);
                $newSubtotal += $lineSubtotal;
                $notes = isset($line['custom_notes']) ? trim((string) $line['custom_notes']) : '';

                $newOrderItemRows[] = [
                    'order_id' => $order->id,
                    'menu_item_id' => $menuId,
                    'item_name' => $menuItem->name,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'custom_notes' => $notes !== '' ? $notes : null,
                    'subtotal' => $lineSubtotal,
                ];

                $newHoldRows[] = [
                    'order_id' => $order->id,
                    'menu_item_id' => $menuId,
                    'quantity' => $quantity,
                    'status' => $holdStatus,
                    'expires_at' => $holdExpiresAt,
                    'created_at' => $now,
                ];
            }

            $newTotal = round($newSubtotal, 2);

            OrderItem::where('order_id', $order->id)->delete();
            OrderItem::insert($newOrderItemRows);

            StockHold::where('order_id', $order->id)
                ->whereIn('status', ['active', 'committed'])
                ->delete();
            StockHold::insert($newHoldRows);

            $order->subtotal = $newTotal;
            $order->total_amount = $newTotal;
            $order->save();

            if ($order->paymentRecord) {
                $order->paymentRecord->amount = $newTotal;
                if ($order->paymentRecord->cash_received !== null) {
                    $cashReceived = (float) $order->paymentRecord->cash_received;
                    if ($cashReceived < $newTotal) {
                        $order->paymentRecord->cash_received = null;
                        $order->paymentRecord->change_amount = null;
                    } else {
                        $order->paymentRecord->change_amount = round($cashReceived - $newTotal, 2);
                    }
                }
                $order->paymentRecord->save();
            }

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'edit_order_items',
                'entity_type' => 'orders',
                'entity_id' => (string) $order->id,
                'details' => [
                    'previous_total' => $previousTotal,
                    'new_total' => $newTotal,
                    'reason' => trim((string) ($validated['reason'] ?? '')) ?: null,
                    'items_count' => count($newOrderItemRows),
                ],
                'ip_address' => $request->ip(),
            ]);

            DB::afterCommit(fn () => CanteenCache::forgetMenu());

            $freshOrder = $order->fresh([
                'orderItems.menuItem:id,name',
                'paymentRecord:id,order_id,method,status,amount,cash_received,change_amount,reference_number,proof_image_url',
                'stockHolds' => fn ($q) => $q->where('status', 'active'),
            ]);

            return ['order' => $this->formatStaffOrder($freshOrder)];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        return ApiResponse::success([
            'order' => $result['order'],
        ], 'Order items updated successfully');
    }

    /**
     * Format an order consistently for the Staff Kitchen Queue.
     *
     * @return array<string, mixed>
     */
    protected function formatStaffOrder(Order $order): array
    {
        $activeHold = $order->stockHolds->first();
        $holdSeconds = $activeHold ? max(0, (int) floor(now()->diffInSeconds($activeHold->expires_at, false))) : 0;
        $isHoldExpired = $order->status === 'pending' && (
            ($activeHold !== null && $holdSeconds <= 0)
            || ($activeHold === null && $order->created_at && $order->created_at->lte(now()->subMinutes(10)))
        );

        $items = $order->orderItems->map(function ($oi) {
            return [
                'id' => $oi->menu_item_id,
                'name' => $oi->item_name ?: $oi->menuItem?->name ?: 'Item',
                'quantity' => $oi->quantity,
                'unit_price' => (float) $oi->unit_price,
                'subtotal' => (float) $oi->subtotal,
                'custom_notes' => $oi->custom_notes ?: '',
            ];
        });

        $payment = $order->paymentRecord ? [
            'method' => $order->paymentRecord->method,
            'status' => $order->paymentRecord->status,
            'amount' => (float) ($order->paymentRecord->amount ?: $order->total_amount),
            'cash_received' => $order->paymentRecord->cash_received !== null ? (float) $order->paymentRecord->cash_received : null,
            'change_amount' => $order->paymentRecord->change_amount !== null ? (float) $order->paymentRecord->change_amount : null,
            'reference_number' => $order->paymentRecord->reference_number,
            'proof_image_url' => $order->paymentRecord->proof_image_url,
        ] : [
            'method' => 'counter_cash',
            'status' => 'unverified',
            'amount' => (float) $order->total_amount,
            'cash_received' => null,
            'change_amount' => null,
            'reference_number' => null,
            'proof_image_url' => null,
        ];

        return [
            'id' => $order->id,
            'order_uuid' => $order->uuid,
            'queue_number' => $order->formatted_queue_number,
            'daily_queue_number' => $order->daily_queue_number,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'status' => $order->status,
            'created_at' => $order->created_at ? $order->created_at->format('h:i A') : '',
            'created_at_iso' => $order->created_at?->toIso8601ZuluString(),
            'hold_seconds_remaining' => $holdSeconds,
            'is_hold_expired' => $isHoldExpired,
            'total_amount' => (float) $order->total_amount,
            'payment' => $payment,
            'items' => $items,
        ];
    }

    /**
     * Index-friendly order resolution with row lock by numeric ID or UUID.
     *
     * @param  array<int, string>  $with
     */
    protected function resolveOrderForUpdateOrFail(string $id, array $with = []): Order
    {
        $query = ($with !== [] ? Order::with($with) : Order::query())->lockForUpdate();

        return is_numeric($id)
            ? $query->where('id', (int) $id)->firstOrFail()
            : $query->where('uuid', $id)->firstOrFail();
    }
}
