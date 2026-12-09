<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminStaffController extends Controller
{
    /**
     * List all staff accounts (excluding admin and customer accounts).
     */
    public function index(): JsonResponse
    {
        $staff = User::where('role', 'staff')
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'email', 'phone_number', 'role', 'is_active', 'created_at']);

        return ApiResponse::success([
            'staff' => $staff,
        ], 'Staff accounts retrieved successfully');
    }

    /**
     * Create a new staff account.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
            'phone_number' => 'nullable|string|max:30',
        ]);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'phone_number' => $validated['phone_number'] ?? null,
            'password' => Hash::make($validated['password']),
            'role' => 'staff',
            'is_active' => true,
        ]);

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'create_staff_account',
            'entity_type' => 'users',
            'entity_id' => (string) $user->id,
            'details' => ['name' => $user->name, 'email' => $user->email, 'role' => $user->role],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success([
            'id' => $user->id,
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone_number' => $user->phone_number,
            'role' => $user->role,
            'is_active' => (bool) $user->is_active,
            'created_at' => $user->created_at?->toIso8601String(),
        ], 'Staff account created successfully', 201);
    }

    /**
     * Update a staff account's info and/or reset their password.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $user = User::where('role', 'staff')->findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone_number' => 'nullable|string|max:30',
            'password' => 'nullable|string|min:8',
        ]);

        $user->name = trim($validated['name']);
        $user->email = strtolower(trim($validated['email']));
        $phone = trim((string) ($validated['phone_number'] ?? ''));
        $user->phone_number = $phone !== '' ? $phone : null;

        $passwordReset = false;
        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
            $passwordReset = true;
        }

        $user->save();

        if ($passwordReset) {
            $user->tokens()->delete();
        }

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => $passwordReset ? 'reset_staff_password' : 'update_staff_account',
            'entity_type' => 'users',
            'entity_id' => (string) $user->id,
            'details' => [
                'name' => $user->name,
                'email' => $user->email,
                'password_reset' => $passwordReset,
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success([
            'id' => $user->id,
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone_number' => $user->phone_number,
            'role' => $user->role,
            'is_active' => (bool) $user->is_active,
            'created_at' => $user->created_at?->toIso8601String(),
        ], $passwordReset ? 'Staff account & password updated successfully' : 'Staff account updated successfully');
    }

    /**
     * Toggle active status of a staff user. Revoke all tokens if deactivated.
     */
    public function toggleActive(Request $request, int $id): JsonResponse
    {
        $user = User::where('role', 'staff')->findOrFail($id);
        $user->is_active = ! $user->is_active;
        $user->save();

        if (! $user->is_active) {
            $user->tokens()->delete();
        }

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'toggle_staff_active',
            'entity_type' => 'users',
            'entity_id' => (string) $user->id,
            'details' => ['is_active' => $user->is_active],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success([
            'user' => $user,
            'is_active' => $user->is_active,
        ], 'Staff account status updated');
    }
}
