<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Feedback;
use App\Models\Order;
use App\Services\CanteenCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeedbackController extends Controller
{
    public function store(Request $request)
    {
        // Accept both singular and plural from the frontend, map to DB 'comments'
        $request->merge([
            'comments' => $request->input('comments') ?? $request->input('comment'),
        ]);

        $validated = $request->validate([
            'order_id' => 'required',
            'rating' => 'required|integer|min:1|max:5',
            'comments' => 'nullable|string|max:1000',
        ]);

        $authUser = auth('sanctum')->user() ?? $request->user('sanctum');
        $guestToken = trim((string) $request->header('X-Guest-Token', ''));

        // Resolve the Order safely (UUID only for unauthenticated guests to prevent ID enumeration)
        $orderIdentifier = (string) $validated['order_id'];
        $order = null;
        if ($authUser && is_numeric($orderIdentifier)) {
            $order = Order::find((int) $orderIdentifier) ?? Order::where('uuid', $orderIdentifier)->first();
        } else {
            $order = Order::where('uuid', $orderIdentifier)->first();
        }

        if (! $order) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }

        // Enforce strict ownership verification (C-02)
        if ($order->user_id !== null) {
            if (! $authUser || (int) $authUser->id !== (int) $order->user_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to submit feedback for this order.',
                ], 403);
            }
        } else {
            if ($guestToken === '' || empty($order->guest_token) || ! hash_equals((string) $order->guest_token, $guestToken)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to submit feedback for this order.',
                ], 403);
            }
        }

        // Enforce the completed status rule
        if ($order->status !== 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'You can only leave feedback for completed orders.',
            ], 422);
        }

        // Check for duplicate reviews before insert
        if (Feedback::where('order_id', $order->id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Feedback has already been submitted for this order.',
            ], 422);
        }

        // Never trust client-supplied user_id
        $userId = $authUser?->id ?? $order->user_id;

        try {
            $feedback = Feedback::create([
                'order_id' => $order->id,
                'user_id' => $userId,
                'rating' => $validated['rating'],
                'comments' => $validated['comments'],
            ]);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23505', '23000'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Feedback has already been submitted for this order.',
                ], 422);
            }

            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Feedback submitted successfully',
            'data' => $feedback,
        ]);
    }

    /**
     * Get aggregate rating averages and sanitized public customer feedback comments.
     * Public route — omits order_id, order_uuid, and masks full customer names (M-02).
     */
    public function summary(Request $request): JsonResponse
    {
        $stats = CanteenCache::getFeedbackStats();
        $perPage = min(50, max(1, $request->integer('per_page', 10)));
        $rating = $request->query('rating');

        $query = Feedback::with(['user:id,name'])->latest('id');

        if ($rating !== null && $rating !== '' && ctype_digit((string) $rating)) {
            $query->where('rating', (int) $rating);
        }

        $paginator = $query->paginate($perPage);

        $formattedComments = $paginator->getCollection()->map(function ($item) {
            return [
                'id' => $item->id,
                'user_name' => $this->maskCustomerName($item->user?->name),
                'rating' => (int) $item->rating,
                'comments' => $item->comments,
                'created_at' => $item->created_at ? $item->created_at->toISOString() : null,
                'formatted_date' => $item->created_at ? $item->created_at->format('M d, Y • h:i A') : '',
            ];
        });

        return ApiResponse::success([
            'average_rating' => $stats['average_rating'],
            'total_reviews' => $stats['total_reviews'],
            'total_feedback' => $stats['total_reviews'],
            'rating_breakdown' => $stats['rating_breakdown'],
            'comments' => $formattedComments,
            'feedbacks' => $formattedComments,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Feedback summary retrieved successfully');
    }

    /**
     * Detailed feedback listing for Admin Reviews dashboard (M-02).
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $stats = CanteenCache::getFeedbackStats();
        $perPage = min(50, max(1, $request->integer('per_page', 15)));
        $rating = $request->query('rating');
        $search = trim((string) $request->query('search', ''));

        $query = Feedback::with(['user:id,name', 'order:id,uuid,daily_queue_number'])
            ->latest('id');

        if ($rating !== null && $rating !== '' && ctype_digit((string) $rating)) {
            $query->where('rating', (int) $rating);
        }

        if ($search !== '') {
            $digits = ltrim($search, '#');
            $needle = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($needle, $digits) {
                $q->whereRaw("LOWER(COALESCE(comments, '')) like ?", [$needle])
                    ->orWhereHas('user', fn ($uq) => $uq->whereRaw('LOWER(name) like ?', [$needle]))
                    ->orWhereHas('order', function ($oq) use ($needle, $digits) {
                        $oq->whereRaw('LOWER(CAST(uuid AS TEXT)) like ?', [$needle]);
                        if (ctype_digit($digits)) {
                            $oq->orWhere('daily_queue_number', (int) $digits);
                        }
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        $formattedComments = $paginator->getCollection()->map(function ($item) {
            return [
                'id' => $item->id,
                'order_id' => $item->order_id,
                'order_uuid' => $item->order?->uuid,
                'queue_number' => $item->order?->formatted_queue_number,
                'user_name' => $item->user?->name ?? 'Guest Customer',
                'rating' => (int) $item->rating,
                'comments' => $item->comments,
                'created_at' => $item->created_at ? $item->created_at->toISOString() : null,
                'formatted_date' => $item->created_at ? $item->created_at->format('M d, Y • h:i A') : '',
            ];
        });

        return ApiResponse::success([
            'average_rating' => $stats['average_rating'],
            'total_reviews' => $stats['total_reviews'],
            'total_feedback' => $stats['total_reviews'],
            'rating_breakdown' => $stats['rating_breakdown'],
            'comments' => $formattedComments,
            'feedbacks' => $formattedComments,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Admin feedback list retrieved successfully');
    }

    private function maskCustomerName(?string $name): string
    {
        $trimmed = trim((string) $name);
        if ($trimmed === '') {
            return 'Guest Customer';
        }

        $parts = preg_split('/\s+/', $trimmed);
        if (! is_array($parts) || count($parts) === 1) {
            return $parts[0];
        }

        $first = $parts[0];
        $lastInitial = mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1));

        return "{$first} {$lastInitial}.";
    }
}
