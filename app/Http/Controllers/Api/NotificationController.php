<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\MenuItem;
use App\Models\NotificationRead;
use App\Models\Order;
use App\Services\CanteenCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * Retrieve personalized notifications for the authenticated user (all roles),
     * filtered according to their saved notification preferences.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $orderEnabled = $user->notify_order_updates ?? true;
        $promoEnabled = $user->notify_promotions ?? true;
        $typeFilter = trim((string) $request->query('category', 'all'));

        $items = [];

        if ($orderEnabled) {
            if ($user->role === 'customer') {
                $orders = Order::with('paymentRecord:id,order_id,method,status,rejection_reason')
                    ->where('user_id', $user->id)
                    ->latest('updated_at')
                    ->limit(15)
                    ->get(['id', 'uuid', 'daily_queue_number', 'status', 'total_amount', 'cancellation_reason', 'created_at', 'updated_at']);

                foreach ($orders as $order) {
                    $statusVersion = $order->status.'_'.($order->paymentRecord?->status ?? 'none');
                    $items[] = [
                        'key' => "order_{$order->id}_{$statusVersion}",
                        'category' => 'order_update',
                        'title' => $this->customerOrderTitle($order),
                        'message' => $this->customerOrderMessage($order),
                        'order_uuid' => $order->uuid,
                        'queue_number' => $order->formatted_queue_number,
                        'link' => "/orders/{$order->uuid}",
                        'timestamp' => ($order->updated_at ?? $order->created_at)?->getTimestamp() ?? 0,
                        'created_at' => ($order->updated_at ?? $order->created_at)?->toIso8601String(),
                        'formatted_time' => ($order->updated_at ?? $order->created_at)?->format('M d • h:i A') ?? '',
                    ];
                }
            } else {
                // Staff / Admin operational alerts: pending payment / incoming orders
                $pendingOrders = Order::with('paymentRecord:id,order_id,method,status')
                    ->whereIn('status', ['pending', 'preparing', 'ready'])
                    ->latest('updated_at')
                    ->limit(10)
                    ->get(['id', 'uuid', 'customer_name', 'daily_queue_number', 'status', 'total_amount', 'created_at', 'updated_at']);

                foreach ($pendingOrders as $order) {
                    $items[] = [
                        'key' => "staff_order_{$order->id}_{$order->status}",
                        'category' => 'order_update',
                        'title' => "Order {$order->formatted_queue_number} — ".ucfirst($order->status),
                        'message' => "{$order->customer_name} • ₱".number_format((float) $order->total_amount, 2).' ('.($order->paymentRecord?->method === 'gcash' ? 'GCash' : 'Counter Cash').')',
                        'order_uuid' => $order->uuid,
                        'queue_number' => $order->formatted_queue_number,
                        'link' => '/staff',
                        'timestamp' => ($order->updated_at ?? $order->created_at)?->getTimestamp() ?? 0,
                        'created_at' => ($order->updated_at ?? $order->created_at)?->toIso8601String(),
                        'formatted_time' => ($order->updated_at ?? $order->created_at)?->format('M d • h:i A') ?? '',
                    ];
                }

                // Low stock alert for staff/admin
                $lowStockCount = MenuItem::where('is_active', true)
                    ->where(function ($q) {
                        $q->where('is_sold_out', true)->orWhere('current_stock', '<=', 5);
                    })
                    ->count();

                if ($lowStockCount > 0) {
                    $items[] = [
                        'key' => 'low_stock_alert_'.$lowStockCount,
                        'category' => 'order_update',
                        'title' => "{$lowStockCount} Menu Item(s) Low or Sold Out",
                        'message' => 'Review live inventory availability in the Menu Manager.',
                        'link' => $user->role === 'admin' ? '/admin?tab=menu' : '/staff?tab=menu',
                        'timestamp' => now()->startOfMinute()->getTimestamp(),
                        'created_at' => now()->toIso8601String(),
                        'formatted_time' => 'Today',
                    ];
                }
            }
        }

        if ($promoEnabled) {
            $announcements = CanteenCache::getActiveAnnouncements();

            foreach ($announcements as $ann) {
                $items[] = [
                    'key' => "announcement_{$ann->id}_".($ann->updated_at?->getTimestamp() ?? 0),
                    'category' => $ann->type === 'promotion' ? 'promotion' : 'announcement',
                    'title' => $ann->title,
                    'message' => $ann->message,
                    'link' => $user->role === 'customer' ? '/' : null,
                    'timestamp' => ($ann->updated_at ?? $ann->created_at)?->getTimestamp() ?? 0,
                    'created_at' => ($ann->updated_at ?? $ann->created_at)?->toIso8601String(),
                    'formatted_time' => ($ann->updated_at ?? $ann->created_at)?->format('M d • h:i A') ?? '',
                ];
            }
        }

        // Apply read status lookup
        $keys = array_column($items, 'key');
        $readKeys = [];
        if (! empty($keys)) {
            $readKeys = NotificationRead::where('user_id', $user->id)
                ->whereIn('notification_key', $keys)
                ->pluck('notification_key')
                ->all();
        }
        $readSet = array_flip($readKeys);

        usort($items, fn ($a, $b) => $b['timestamp'] <=> $a['timestamp']);

        $notifications = [];
        $unreadCount = 0;

        foreach ($items as $item) {
            $isRead = isset($readSet[$item['key']]);
            if (! $isRead) {
                $unreadCount++;
            }

            if ($typeFilter === 'order_update' && $item['category'] !== 'order_update') {
                continue;
            }
            if ($typeFilter === 'promotions' && ! in_array($item['category'], ['promotion', 'announcement'], true)) {
                continue;
            }

            unset($item['timestamp']);
            $item['is_read'] = $isRead;
            $notifications[] = $item;
        }

        return ApiResponse::success([
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
            'preferences' => [
                'order_updates' => (bool) $orderEnabled,
                'promotions' => (bool) $promoEnabled,
            ],
        ], 'Notifications retrieved successfully');
    }

    /**
     * Mark one notification key or multiple notification keys as read for the authenticated user.
     */
    public function markRead(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'key' => 'nullable|string|max:120',
            'keys' => 'nullable|array',
            'keys.*' => 'string|max:120',
        ]);

        $user = $request->user();
        $keys = [];

        if (! empty($validated['key'])) {
            $keys[] = $validated['key'];
        }
        if (! empty($validated['keys']) && is_array($validated['keys'])) {
            $keys = array_merge($keys, $validated['keys']);
        }

        $keys = array_values(array_unique(array_filter($keys)));
        if (empty($keys)) {
            return ApiResponse::error('No notification keys provided.', 422);
        }

        $now = now();
        foreach ($keys as $key) {
            NotificationRead::firstOrCreate(
                [
                    'user_id' => $user->id,
                    'notification_key' => $key,
                ],
                [
                    'read_at' => $now,
                ]
            );
        }

        return ApiResponse::success([
            'marked_count' => count($keys),
        ], 'Notifications marked as read');
    }

    private function customerOrderTitle(Order $order): string
    {
        $q = $order->formatted_queue_number;

        return match ($order->status) {
            'preparing' => "Order {$q} is now being prepared",
            'ready' => "Order {$q} is ready for pickup!",
            'completed' => "Order {$q} completed",
            'cancelled' => "Order {$q} was cancelled",
            default => $order->paymentRecord?->status === 'verified'
                ? "Order {$q} payment verified"
                : "Order {$q} placed (Pending)",
        };
    }

    private function customerOrderMessage(Order $order): string
    {
        $total = '₱'.number_format((float) $order->total_amount, 2);

        if ($order->status === 'cancelled') {
            $reason = $order->cancellation_reason ?: 'Cancelled by canteen staff.';

            return "Total {$total} • Reason: {$reason}";
        }

        if ($order->status === 'ready') {
            return "Head to the pickup counter and show queue {$order->formatted_queue_number} ({$total}).";
        }

        if ($order->paymentRecord?->status === 'rejected') {
            $rej = $order->paymentRecord->rejection_reason ?: 'Payment verification failed.';

            return "GCash note: {$rej}";
        }

        return "Total {$total} • Tap to view live order tracker & receipt.";
    }
}
