<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AdminReportController extends Controller
{
    /**
     * Sales analytics and financial reporting aggregated in SQL for O(1) PHP memory usage.
     */
    public function sales(Request $request): JsonResponse
    {
        $period = strtolower((string) $request->query('period', 'daily'));
        $startDate = null;
        $endDate = null;
        $exactDate = null;

        if ($period === 'custom' && ($request->filled('start_date') || $request->filled('end_date'))) {
            $request->validate([
                'start_date' => 'nullable|date',
                'end_date' => 'nullable|date',
            ]);

            $startDate = $request->filled('start_date')
                ? Carbon::parse((string) $request->query('start_date'))->toDateString()
                : null;
            $endDate = $request->filled('end_date')
                ? Carbon::parse((string) $request->query('end_date'))->toDateString()
                : null;

            if ($startDate !== null && $endDate !== null && $startDate > $endDate) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }

            if ($startDate !== null && $endDate !== null) {
                $periodLabel = Carbon::parse($startDate)->format('M d, Y').' – '.Carbon::parse($endDate)->format('M d, Y');
            } elseif ($startDate !== null) {
                $periodLabel = 'From '.Carbon::parse($startDate)->format('M d, Y');
            } else {
                $periodLabel = 'Up to '.Carbon::parse($endDate)->format('M d, Y');
            }
        } elseif (in_array($period, ['day', 'daily', 'today'], true)) {
            $exactDate = Carbon::today()->toDateString();
            $periodLabel = Carbon::today()->format('M d, Y');
        } elseif (in_array($period, ['week', 'weekly'], true)) {
            $startDate = Carbon::today()->subDays(7)->toDateString();
            $periodLabel = 'Past 7 Days';
        } elseif (in_array($period, ['month', 'monthly'], true)) {
            $startDate = Carbon::today()->subDays(30)->toDateString();
            $periodLabel = 'Past 30 Days';
        } else {
            $periodLabel = 'All Time';
        }

        $applyDateFilter = function ($query, string $column = 'order_date') use ($exactDate, $startDate, $endDate) {
            if ($exactDate !== null) {
                $query->whereDate($column, $exactDate);
            } else {
                if ($startDate !== null) {
                    $query->whereDate($column, '>=', $startDate);
                }
                if ($endDate !== null) {
                    $query->whereDate($column, '<=', $endDate);
                }
            }
        };

        // 1. Order status aggregates in SQL
        $orderStatsQuery = Order::query()
            ->selectRaw('status, COUNT(*) as order_count, COALESCE(SUM(total_amount), 0) as total_revenue')
            ->groupBy('status');
        $applyDateFilter($orderStatsQuery, 'order_date');
        $orderStats = $orderStatsQuery->get()->keyBy('status');

        $completedStat = $orderStats->get('completed');
        $cancelledStat = $orderStats->get('cancelled');

        $completedCount = $completedStat ? (int) $completedStat->order_count : 0;
        $cancelledCount = $cancelledStat ? (int) $cancelledStat->order_count : 0;
        $totalRevenue = $completedStat ? (float) $completedStat->total_revenue : 0.0;
        $aov = $completedCount > 0 ? round($totalRevenue / $completedCount, 2) : 0.00;

        // 2. Payment split aggregated in SQL
        $paymentStatsQuery = PaymentRecord::query()
            ->join('orders', 'orders.id', '=', 'payment_records.order_id')
            ->where('orders.status', 'completed')
            ->selectRaw('payment_records.method, COUNT(*) as pay_count, COALESCE(SUM(payment_records.amount), 0) as pay_amount')
            ->groupBy('payment_records.method');
        $applyDateFilter($paymentStatsQuery, 'orders.order_date');
        $paymentStats = $paymentStatsQuery->get()->keyBy('method');

        $gcashRow = $paymentStats->get('gcash');
        $cashRow = $paymentStats->get('counter_cash');

        $gcashAmount = $gcashRow ? (float) $gcashRow->pay_amount : 0.0;
        $gcashCount = $gcashRow ? (int) $gcashRow->pay_count : 0;
        $cashAmount = $cashRow ? (float) $cashRow->pay_amount : 0.0;
        $cashCount = $cashRow ? (int) $cashRow->pay_count : 0;
        $totalPaymentCount = $gcashCount + $cashCount;

        $paymentSplit = [
            'gcash' => [
                'amount' => $gcashAmount,
                'count' => $gcashCount,
                'percentage' => $totalPaymentCount > 0 ? round(($gcashCount / $totalPaymentCount) * 100, 1) : 0,
            ],
            'counter_cash' => [
                'amount' => $cashAmount,
                'count' => $cashCount,
                'percentage' => $totalPaymentCount > 0 ? round(($cashCount / $totalPaymentCount) * 100, 1) : 0,
            ],
        ];

        // 3. Full item sales breakdown aggregated in SQL + top 5 slice
        $itemBreakdownQuery = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->leftJoin('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->where('orders.status', 'completed')
            ->selectRaw('order_items.menu_item_id, MAX(COALESCE(order_items.item_name, menu_items.name, \'Item\')) as name, SUM(order_items.quantity) as quantity_sold, SUM(order_items.subtotal) as total_sales')
            ->groupBy('order_items.menu_item_id')
            ->orderByDesc('quantity_sold');
        $applyDateFilter($itemBreakdownQuery, 'orders.order_date');

        $allSellingItems = $itemBreakdownQuery->get()->map(fn ($row) => [
            'menu_item_id' => $row->menu_item_id,
            'name' => $row->name,
            'quantity_sold' => (int) $row->quantity_sold,
            'total_sales' => (float) $row->total_sales,
        ])->values();

        return ApiResponse::success([
            'date' => $periodLabel,
            'period' => $period,
            'start_date' => $exactDate ?? $startDate,
            'end_date' => $exactDate ?? $endDate,
            'metrics' => [
                'total_revenue' => $totalRevenue,
                'total_orders_completed' => $completedCount,
                'total_orders_cancelled' => $cancelledCount,
                'average_order_value' => $aov,
            ],
            'payment_split' => $paymentSplit,
            'top_selling_items' => $allSellingItems->take(5)->values(),
            'all_selling_items' => $allSellingItems,
        ], 'Sales analytics report retrieved successfully');
    }

    /**
     * Searchable, filterable, paginated Orders & Payments transaction log (User <-> Staff).
     */
    public function transactions(Request $request): JsonResponse
    {
        $perPage = min(50, max(1, $request->integer('per_page', 15)));
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $paymentMethod = trim((string) $request->query('payment_method', ''));
        $startDate = trim((string) $request->query('start_date', ''));
        $endDate = trim((string) $request->query('end_date', ''));

        $query = Order::with([
            'user:id,name,role',
            'orderItems:id,order_id,item_name,quantity,unit_price,subtotal',
            'paymentRecord:id,order_id,method,status,amount,cash_received,change_amount,reference_number,verified_by_user_id,verified_at,rejection_reason',
            'paymentRecord.verifiedBy:id,name,role',
        ])->latest('id');

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($paymentMethod !== '') {
            $query->whereHas('paymentRecord', fn ($q) => $q->where('method', $paymentMethod));
        }

        if ($startDate !== '') {
            $query->whereDate('order_date', '>=', $startDate);
        }

        if ($endDate !== '') {
            $query->whereDate('order_date', '<=', $endDate);
        }

        if ($search !== '') {
            $digits = ltrim($search, '#');
            $needle = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($needle, $digits) {
                $q->whereRaw('LOWER(customer_name) like ?', [$needle])
                    ->orWhereRaw('LOWER(CAST(uuid AS TEXT)) like ?', [$needle])
                    ->orWhereHas('paymentRecord', fn ($pq) => $pq->whereRaw("LOWER(COALESCE(reference_number, '')) like ?", [$needle]));
                if (ctype_digit($digits)) {
                    $q->orWhere('daily_queue_number', (int) $digits);
                }
            });
        }

        $paginator = $query->paginate($perPage);

        $transactions = $paginator->getCollection()->map(function (Order $order) {
            $pr = $order->paymentRecord;
            $itemsSummary = $order->orderItems
                ->map(fn ($oi) => "{$oi->quantity}x {$oi->item_name}")
                ->implode(', ');

            return [
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'queue_number' => $order->formatted_queue_number,
                'order_date' => $order->order_date?->toDateString(),
                'customer_name' => $order->customer_name,
                'customer_type' => $order->user_id ? 'Registered' : 'Guest',
                'status' => $order->status,
                'cancellation_reason' => $order->cancellation_reason,
                'total_amount' => (float) $order->total_amount,
                'payment_method' => $pr?->method ?? 'counter_cash',
                'payment_status' => $pr?->status ?? 'unverified',
                'reference_number' => $pr?->reference_number,
                'cash_received' => $pr?->cash_received !== null ? (float) $pr->cash_received : null,
                'change_amount' => $pr?->change_amount !== null ? (float) $pr->change_amount : null,
                'verified_by' => $pr?->verifiedBy?->name,
                'verified_at' => $pr?->verified_at?->format('M d, Y • h:i A'),
                'items_summary' => $itemsSummary,
                'created_at' => $order->created_at?->format('M d, Y • h:i A') ?? '',
            ];
        })->values();

        return ApiResponse::success([
            'transactions' => $transactions,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Transaction logs retrieved successfully');
    }

    /**
     * Chronological audit log of operations and cancellations with optional search, action filter, and pagination.
     */
    public function auditLogs(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, $request->integer('per_page', 25)));
        $search = trim((string) $request->query('search', ''));
        $action = trim((string) $request->query('action', ''));
        $role = trim((string) $request->query('role', ''));
        $startDate = trim((string) $request->query('start_date', ''));
        $endDate = trim((string) $request->query('end_date', ''));

        $query = AuditLog::with('user:id,name,role')->latest('id');

        if ($action !== '') {
            $query->where('action', $action);
        }

        if ($role !== '') {
            if ($role === 'system') {
                $query->whereNull('user_id');
            } else {
                $query->whereHas('user', fn ($uq) => $uq->where('role', $role));
            }
        }

        if ($startDate !== '') {
            $query->whereDate('created_at', '>=', $startDate);
        }

        if ($endDate !== '') {
            $query->whereDate('created_at', '<=', $endDate);
        }

        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(action) like ?', [$needle])
                    ->orWhereRaw('LOWER(entity_type) like ?', [$needle])
                    ->orWhereRaw("LOWER(COALESCE(CAST(entity_id AS TEXT), '')) like ?", [$needle])
                    ->orWhereRaw("LOWER(COALESCE(CAST(details AS TEXT), '')) like ?", [$needle])
                    ->orWhereHas('user', fn ($uq) => $uq->whereRaw('LOWER(name) like ?', [$needle]));
            });
        }

        $paginator = $query->paginate($perPage);

        $logs = $paginator->getCollection()->map(function ($log) {
            return [
                'id' => $log->id,
                'action' => $log->action,
                'user_name' => $log->user ? $log->user->name.' ('.ucfirst($log->user->role).')' : 'System / Guest',
                'actor_name' => $log->user?->name ?? 'System / Guest',
                'actor_role' => $log->user?->role ?? 'system',
                'entity_type' => $log->entity_type,
                'entity_id' => $log->entity_id,
                'details' => is_array($log->details) ? json_encode($log->details) : ($log->details ?: ''),
                'details_data' => is_array($log->details) ? $log->details : null,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at ? $log->created_at->format('M d, Y • h:i A') : '',
                'created_date' => $log->created_at ? $log->created_at->format('M d, Y') : '',
                'created_time' => $log->created_at ? $log->created_at->format('h:i A') : '',
            ];
        })->values();

        return ApiResponse::success([
            'logs' => $logs,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Audit logs retrieved successfully');
    }
}
