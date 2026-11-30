<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\CartItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentRecord;
use App\Models\User;
use App\Services\CloudinaryService;
use App\Services\QueueNumberService;
use App\Services\StockHoldService;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    public function __construct(
        protected StockHoldService $stockHoldService,
        protected QueueNumberService $queueNumberService,
        protected CloudinaryService $cloudinaryService
    ) {}

    /**
     * Checkout an order with 10-minute atomic stock reservation and batch inserts.
     */
    public function checkout(Request $request): JsonResponse
    {
        // Handle items whether passed as JSON array or JSON string in multipart form
        $rawItems = $request->input('items');
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            if (is_array($decoded)) {
                $request->merge(['items' => $decoded]);
            }
        }

        $validated = $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'nullable|string|max:30',
            'payment_method' => 'required|string|in:gcash,counter_cash',
            'reference_number' => 'nullable|string|max:100',
            'ref_no' => 'nullable|string|max:100',
            'proof_image' => 'nullable|image|mimes:jpeg,png,jpg,webp,jfif|max:10240', // Max 10MB
            'items' => 'required|array|min:1',
            'items.*.menu_item_id' => 'required_without:items.*.id|integer|exists:menu_items,id',
            'items.*.id' => 'sometimes|integer|exists:menu_items,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.custom_notes' => 'nullable|string|max:500',
        ]);

        $refNumber = $validated['reference_number'] ?? $validated['ref_no'] ?? null;
        if ($validated['payment_method'] === 'gcash' && ! $request->hasFile('proof_image')) {
            return ApiResponse::error('GCash payment proof screenshot is required.', 422, [
                'proof_image' => ['Please upload your GCash payment proof screenshot.'],
            ]);
        }

        try {
            $proofImageUrl = null;
            if ($request->hasFile('proof_image')) {
                $file = $request->file('proof_image');
                if ($this->cloudinaryService->isConfigured()) {
                    $uploaded = $this->cloudinaryService->uploadPaymentImage($file, 'payment-proofs', 'GCash payment proof');
                    $proofImageUrl = $uploaded['url'];
                } else {
                    $path = $file->store('proofs', 'public');
                    $proofImageUrl = $request->getSchemeAndHttpHost().'/api/v1/media/proofs/'.basename($path);
                }
            }

            $authenticatedUser = $request->user('sanctum');

            $this->stockHoldService->releaseExpiredCashHolds(5);

            $orderResult = DB::transaction(function () use ($validated, $refNumber, $proofImageUrl, $request, $authenticatedUser) {
                $menuIds = collect($validated['items'])
                    ->map(fn ($i) => (int) ($i['menu_item_id'] ?? $i['id']))
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $menuItemsMap = MenuItem::whereIn('id', $menuIds)
                    ->orderBy('id')
                    ->get(['id', 'name', 'price'])
                    ->keyBy('id');

                $subtotal = 0.00;
                $normalizedItems = [];

                foreach ($validated['items'] as $itemData) {
                    $menuItemId = (int) ($itemData['menu_item_id'] ?? $itemData['id']);
                    $menuItem = $menuItemsMap->get($menuItemId);
                    if (! $menuItem) {
                        throw new Exception("Menu item #{$menuItemId} not found.");
                    }

                    $quantity = (int) $itemData['quantity'];
                    $itemSubtotal = round((float) $menuItem->price * $quantity, 2);
                    $subtotal += $itemSubtotal;

                    $normalizedItems[] = [
                        'menu_item_id' => $menuItemId,
                        'item_name' => $menuItem->name,
                        'quantity' => $quantity,
                        'unit_price' => $menuItem->price,
                        'custom_notes' => $itemData['custom_notes'] ?? null,
                        'subtotal' => $itemSubtotal,
                    ];
                }

                $totalAmount = round($subtotal, 2);
                $queueInfo = $this->queueNumberService->getNextQueueNumber();

                $order = Order::create([
                    'daily_queue_number' => $queueInfo['number'],
                    'order_date' => now()->toDateString(),
                    'user_id' => $authenticatedUser?->id,
                    'customer_name' => $validated['customer_name'],
                    'customer_phone' => $validated['customer_phone'] ?? $authenticatedUser?->phone_number,
                    'guest_token' => $request->header('X-Guest-Token'),
                    'status' => 'pending',
                    'subtotal' => $totalAmount,
                    'total_amount' => $totalAmount,
                ]);

                $orderItemRows = [];
                foreach ($normalizedItems as $item) {
                    $orderItemRows[] = [
                        'order_id' => $order->id,
                        'menu_item_id' => $item['menu_item_id'],
                        'item_name' => $item['item_name'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'custom_notes' => $item['custom_notes'],
                        'subtotal' => $item['subtotal'],
                    ];
                }
                OrderItem::insert($orderItemRows);

                PaymentRecord::create([
                    'order_id' => $order->id,
                    'method' => $validated['payment_method'],
                    'amount' => $totalAmount,
                    'status' => 'unverified',
                    'reference_number' => $refNumber,
                    'proof_image_url' => $proofImageUrl,
                ]);

                $expiresAt = $this->stockHoldService->reserveStock($order, $normalizedItems, 10);

                if ($authenticatedUser) {
                    CartItem::where('user_id', $authenticatedUser->id)->delete();
                }

                return [$order, $expiresAt];
            });

            [$createdOrder, $expiresAt] = $orderResult;
            $createdOrder->load(['orderItems.menuItem:id,name,image_url', 'paymentRecord']);

            return ApiResponse::success([
                'order' => $createdOrder,
                'order_uuid' => $createdOrder->uuid,
                'daily_queue_number' => $createdOrder->daily_queue_number,
                'formatted_queue_number' => $createdOrder->formatted_queue_number,
                'hold_expires_at' => $expiresAt->toIso8601ZuluString(),
                'hold_seconds_remaining' => 600,
            ], 'Order placed successfully. Stock reserved for 10 minutes.', 201);
        } catch (QueryException $e) {
            report($e);

            return ApiResponse::error('Unable to complete checkout right now. Please try again.', 500);
        } catch (Exception $e) {
            return ApiResponse::error($e->getMessage() ?: 'Checkout failed', 400);
        }
    }

    /**
     * Lookup an order for customer tracking by today's queue number or order ID/UUID.
     */
    public function lookup(Request $request): JsonResponse
    {
        $queueNumberInput = trim((string) $request->query('queue_number', ''));
        $orderIdInput = trim((string) $request->query('order_id', ''));

        if ($queueNumberInput === '' && $orderIdInput === '') {
            return ApiResponse::error('Please provide a Queue Number or Order ID.', 422);
        }

        $query = Order::with([
            'orderItems:id,order_id,item_name,quantity,unit_price,custom_notes',
            'paymentRecord:id,order_id,method,status',
            'stockHolds' => fn ($q) => $q->where('status', 'active'),
        ]);
        $this->applyTrackingAccessScope($query, $request->user('sanctum'));

        $order = null;

        if ($queueNumberInput !== '') {
            $digits = ltrim($queueNumberInput, '#');
            if (ctype_digit($digits) && (int) $digits > 0) {
                $order = $query->whereDate('order_date', now()->toDateString())
                    ->where('daily_queue_number', (int) $digits)
                    ->orderByDesc('id')
                    ->first();
            }
        } elseif (ctype_digit($orderIdInput)) {
            $order = $query->where('id', (int) $orderIdInput)->first();
        } elseif (Str::isUuid($orderIdInput)) {
            $order = $query->where('uuid', $orderIdInput)->first();
        }

        if (! $order) {
            return ApiResponse::error('Order not found. Please check your Queue Number or Order ID.', 404);
        }

        $hold = $order->stockHolds->first();
        $secondsRemaining = $hold ? max(0, (int) floor(now()->diffInSeconds($hold->expires_at, false))) : 0;

        return ApiResponse::success([
            'order' => [
                'id' => $order->id,
                'uuid' => $order->uuid,
                'daily_queue_number' => $order->daily_queue_number,
                'formatted_queue_number' => $order->formatted_queue_number,
                'status' => $order->status,
                'customer_name' => $order->customer_name,
                'total_amount' => $order->total_amount,
                'created_at' => $order->created_at?->toIso8601String(),
                'payment_record' => $order->paymentRecord ? [
                    'method' => $order->paymentRecord->method,
                    'status' => $order->paymentRecord->status,
                ] : null,
                'order_items' => $order->orderItems->map(fn ($item) => [
                    'item_name' => $item->item_name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'custom_notes' => $item->custom_notes,
                ])->values(),
            ],
            'queue_number' => $order->formatted_queue_number,
            'hold_seconds_remaining' => $secondsRemaining,
        ], 'Order details retrieved');
    }

    /**
     * Show order details by UUID or numeric ID using index-friendly lookup.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $query = Order::with([
            'orderItems.menuItem:id,name,image_url',
            'paymentRecord',
            'stockHolds' => fn ($q) => $q->where('status', 'active'),
        ]);
        $this->applyTrackingAccessScope($query, $request->user('sanctum'));

        $order = null;
        if (ctype_digit($id)) {
            $order = $query->where('id', (int) $id)->first();
        } elseif (Str::isUuid($id)) {
            $order = $query->where('uuid', $id)->first();
        }

        if (! $order) {
            return ApiResponse::error('Order not found', 404);
        }

        $hold = $order->stockHolds->first();
        $secondsRemaining = $hold ? max(0, (int) floor(now()->diffInSeconds($hold->expires_at, false))) : 0;

        return ApiResponse::success([
            'order' => $order,
            'queue_number' => $order->formatted_queue_number,
            'hold_seconds_remaining' => $secondsRemaining,
        ], 'Order details retrieved');
    }

    /**
     * Restrict order tracking visibility by requester authentication state.
     */
    private function applyTrackingAccessScope($query, ?User $authUser): void
    {
        if (! $authUser) {
            $query->whereNull('user_id');

            return;
        }

        if (! in_array($authUser->role, ['staff', 'admin'], true)) {
            $query->where('user_id', $authUser->id);
        }
    }
}
