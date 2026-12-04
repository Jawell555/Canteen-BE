<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Order;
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

        $orders = $query->get()->map(function ($order) {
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
        });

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

        $result = DB::transaction(function () use ($id, $targetStatus) {
            $order = $this->resolveOrderForUpdateOrFail($id);

            if ($order->status === $targetStatus) {
                return ['order' => $order];
            }

            $allowed = self::ALLOWED_TRANSITIONS[$order->status] ?? [];
            if (! in_array($targetStatus, $allowed, true)) {
                return [
                    'error' => ApiResponse::error(
                        "Cannot transition order from '{$order->status}' to '{$targetStatus}'.",
                        409
                    ),
                ];
            }

            $order->status = $targetStatus;
            if ($targetStatus === 'completed') {
                $order->completed_at = $order->completed_at ?? now();
            }
            $order->save();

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

            $this->stockHoldService->releaseOrderHolds($order);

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
