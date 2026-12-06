<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Announcement;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAnnouncementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = trim((string) $request->query('type', ''));
        $search = trim((string) $request->query('search', ''));

        $query = Announcement::with('author:id,name')->latest('id');

        if ($type !== '') {
            $query->where('type', $type);
        }

        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(title) like ?', [$needle])
                    ->orWhereRaw('LOWER(message) like ?', [$needle]);
            });
        }

        $announcements = $query->get()->map(fn (Announcement $a) => $this->formatAnnouncement($a))->values();

        return ApiResponse::success([
            'announcements' => $announcements,
        ], 'Announcements retrieved successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|max:160',
            'message' => 'required|string|max:1500',
            'type' => 'required|in:announcement,promotion',
            'is_active' => 'nullable|boolean',
        ]);

        $announcement = Announcement::create([
            'title' => trim($validated['title']),
            'message' => trim($validated['message']),
            'type' => $validated['type'],
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            'created_by' => $request->user()->id,
        ]);

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'create_announcement',
            'entity_type' => 'announcements',
            'entity_id' => (string) $announcement->id,
            'details' => ['title' => $announcement->title, 'type' => $announcement->type],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success(
            $this->formatAnnouncement($announcement->load('author:id,name')),
            'Announcement published successfully',
            201
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $announcement = Announcement::find($id);
        if (! $announcement) {
            return ApiResponse::error('Announcement not found.', 404);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:160',
            'message' => 'required|string|max:1500',
            'type' => 'required|in:announcement,promotion',
            'is_active' => 'nullable|boolean',
        ]);

        $announcement->title = trim($validated['title']);
        $announcement->message = trim($validated['message']);
        $announcement->type = $validated['type'];
        if (array_key_exists('is_active', $validated)) {
            $announcement->is_active = (bool) $validated['is_active'];
        }
        $announcement->save();

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'update_announcement',
            'entity_type' => 'announcements',
            'entity_id' => (string) $announcement->id,
            'details' => [
                'title' => $announcement->title,
                'type' => $announcement->type,
                'is_active' => $announcement->is_active,
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success(
            $this->formatAnnouncement($announcement->load('author:id,name')),
            'Announcement updated successfully'
        );
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $announcement = Announcement::find($id);
        if (! $announcement) {
            return ApiResponse::error('Announcement not found.', 404);
        }

        $title = $announcement->title;
        $announcement->delete();

        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'delete_announcement',
            'entity_type' => 'announcements',
            'entity_id' => (string) $id,
            'details' => ['title' => $title],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success(null, 'Announcement deleted successfully');
    }

    private function formatAnnouncement(Announcement $a): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'message' => $a->message,
            'type' => $a->type,
            'is_active' => (bool) $a->is_active,
            'created_by' => $a->author?->name ?? 'System',
            'created_at' => $a->created_at?->format('M d, Y • h:i A') ?? '',
        ];
    }
}
