<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportTicketController extends Controller
{
    /**
     * List the authenticated user's own support tickets (customer, staff, admin).
     */
    public function myTickets(Request $request): JsonResponse
    {
        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (SupportTicket $t) => $this->formatTicket($t))
            ->values();

        return ApiResponse::success([
            'tickets' => $tickets,
        ], 'Your support tickets retrieved successfully');
    }

    /**
     * Submit a new Help & Support inquiry (available to all authenticated roles).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category' => 'required|in:order_issue,payment,account,menu,general',
            'subject' => 'required|string|max:160',
            'message' => 'required|string|max:2000',
        ]);

        $user = $request->user();

        $ticket = SupportTicket::create([
            'user_id' => $user->id,
            'sender_name' => $user->name,
            'sender_email' => $user->email,
            'sender_role' => $user->role,
            'category' => $validated['category'],
            'subject' => trim($validated['subject']),
            'message' => trim($validated['message']),
            'status' => 'open',
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'create_support_ticket',
            'entity_type' => 'support_tickets',
            'entity_id' => (string) $ticket->id,
            'details' => [
                'category' => $ticket->category,
                'subject' => $ticket->subject,
                'sender_role' => $user->role,
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success(
            $this->formatTicket($ticket),
            'Your support request has been sent to the canteen administrator.',
            201
        );
    }

    /**
     * Admin: list and filter all submitted Help & Support tickets.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $category = trim((string) $request->query('category', ''));
        $search = trim((string) $request->query('search', ''));
        $perPage = min(50, max(1, $request->integer('per_page', 15)));

        $query = SupportTicket::with('resolver:id,name')->latest('id');

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($category !== '') {
            $query->where('category', $category);
        }

        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(subject) like ?', [$needle])
                    ->orWhereRaw('LOWER(message) like ?', [$needle])
                    ->orWhereRaw('LOWER(sender_name) like ?', [$needle])
                    ->orWhereRaw('LOWER(COALESCE(sender_email, \'\')) like ?', [$needle]);
            });
        }

        $paginator = $query->paginate($perPage);

        return ApiResponse::success([
            'tickets' => $paginator->getCollection()->map(fn (SupportTicket $t) => $this->formatTicket($t))->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ], 'Admin support tickets retrieved successfully');
    }

    /**
     * Admin: update status or reply to a support ticket.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $ticket = SupportTicket::find($id);
        if (! $ticket) {
            return ApiResponse::error('Support ticket not found.', 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:open,in_progress,resolved',
            'admin_reply' => 'nullable|string|max:2000',
        ]);

        $ticket->status = $validated['status'];
        if (array_key_exists('admin_reply', $validated)) {
            $reply = trim((string) ($validated['admin_reply'] ?? ''));
            $ticket->admin_reply = $reply !== '' ? $reply : null;
        }
        if ($validated['status'] === 'resolved') {
            $ticket->resolved_by = $request->user()->id;
            $ticket->resolved_at = now();
        }
        $ticket->save();
        $ticket->load('resolver:id,name');

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'update_support_ticket',
            'entity_type' => 'support_tickets',
            'entity_id' => (string) $ticket->id,
            'details' => [
                'status' => $ticket->status,
                'has_reply' => ! empty($ticket->admin_reply),
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success(
            $this->formatTicket($ticket),
            'Support ticket updated successfully'
        );
    }

    private function formatTicket(SupportTicket $ticket): array
    {
        return [
            'id' => $ticket->id,
            'sender_name' => $ticket->sender_name,
            'sender_email' => $ticket->sender_email,
            'sender_role' => $ticket->sender_role,
            'category' => $ticket->category,
            'subject' => $ticket->subject,
            'message' => $ticket->message,
            'status' => $ticket->status,
            'admin_reply' => $ticket->admin_reply,
            'resolved_by' => $ticket->resolver?->name,
            'resolved_at' => $ticket->resolved_at?->format('M d, Y • h:i A'),
            'created_at' => $ticket->created_at?->format('M d, Y • h:i A') ?? '',
        ];
    }
}
