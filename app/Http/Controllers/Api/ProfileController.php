<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CloudinaryException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\CloudinaryService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProfileController extends Controller
{
    public function __construct(
        protected CloudinaryService $cloudinary
    ) {}

    /**
     * Return the authenticated user's profile.
     */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success([
            'user' => $request->user(),
        ], 'User profile retrieved');
    }

    /**
     * Update the authenticated user's display name and phone number.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'phone_number' => 'nullable|string|max:30',
        ]);

        $user = $request->user();
        $user->name = trim($validated['name']);
        if (array_key_exists('phone_number', $validated)) {
            $phone = trim((string) ($validated['phone_number'] ?? ''));
            $user->phone_number = $phone !== '' ? $phone : null;
        }
        $user->save();

        return ApiResponse::success([
            'user' => $user->fresh(),
        ], 'Profile updated successfully');
    }

    /**
     * Update notification and UI preferences for the authenticated user (all roles).
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'notify_order_updates' => 'nullable|boolean',
            'notify_promotions' => 'nullable|boolean',
            'dark_mode' => 'nullable|boolean',
        ]);

        $user = $request->user();
        if (array_key_exists('notify_order_updates', $validated)) {
            $user->notify_order_updates = (bool) $validated['notify_order_updates'];
        }
        if (array_key_exists('notify_promotions', $validated)) {
            $user->notify_promotions = (bool) $validated['notify_promotions'];
        }
        if (array_key_exists('dark_mode', $validated)) {
            $user->dark_mode = (bool) $validated['dark_mode'];
        }
        $user->save();

        return ApiResponse::success([
            'user' => $user->fresh(),
            'preferences' => [
                'notify_order_updates' => (bool) $user->notify_order_updates,
                'notify_promotions' => (bool) $user->notify_promotions,
                'dark_mode' => (bool) $user->dark_mode,
            ],
        ], 'Preferences saved successfully');
    }

    /**
     * Change the authenticated user's password after verifying current password.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return ApiResponse::error(
                'Your current password is incorrect.',
                422,
                ['current_password' => ['Your current password is incorrect.']]
            );
        }

        $user->password = $validated['password'];
        $user->save();

        // Revoke other active tokens while preserving the current session token
        $currentTokenId = $user->currentAccessToken()?->id;
        if ($currentTokenId) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return ApiResponse::success(null, 'Password updated successfully.');
    }

    /**
     * Upload or replace the authenticated user's profile photo via Cloudinary.
     */
    public function uploadPhoto(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => [
                'required',
                'file',
                'image',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:5120',
            ],
        ], [
            'photo.required' => 'Please select a profile photo to upload.',
            'photo.image' => 'The selected file must be a valid image.',
            'photo.mimetypes' => 'Profile photo must be a JPEG, PNG, or WebP image.',
            'photo.max' => 'Profile photo must not exceed 5MB.',
        ]);

        $file = $request->file('photo');
        $imageInfo = @getimagesize($file->getRealPath());
        $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

        if ($imageInfo === false || ! in_array($imageInfo[2], $allowedImageTypes, true)) {
            return ApiResponse::error(
                'Profile photo must be a valid JPEG, PNG, or WebP image.',
                422,
                ['photo' => ['Profile photo must be a valid JPEG, PNG, or WebP image.']]
            );
        }

        $user = $request->user();
        $previousPublicId = $user->profile_photo_public_id;

        try {
            $uploaded = $this->cloudinary->uploadProfilePhoto($file, $user->id);
        } catch (CloudinaryException $e) {
            return ApiResponse::error($e->getMessage(), $e->statusCode);
        }

        try {
            $user->profile_photo_url = $uploaded['url'];
            $user->profile_photo_public_id = $uploaded['public_id'];
            $user->save();
        } catch (QueryException $e) {
            Log::error('Database error persisting profile photo metadata after Cloudinary upload.', [
                'user_id' => $user->id,
                'sqlstate' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);

            if (! empty($uploaded['public_id'])) {
                $this->cloudinary->deleteProfilePhoto($uploaded['public_id'], $user->id);
            }

            $message = in_array((string) $e->getCode(), ['42703', '42S22'], true)
                ? 'Profile photo database columns are missing. Please run pending database migrations.'
                : 'Failed to save profile photo to the database. Please try again.';

            return ApiResponse::error($message, 500);
        } catch (Throwable $e) {
            Log::error('Failed to persist profile photo metadata after Cloudinary upload.', [
                'user_id' => $user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if (! empty($uploaded['public_id'])) {
                $this->cloudinary->deleteProfilePhoto($uploaded['public_id'], $user->id);
            }

            return ApiResponse::error('Failed to save profile photo. Please try again.', 500);
        }

        if (! empty($previousPublicId) && $previousPublicId !== $uploaded['public_id']) {
            $this->cloudinary->deleteProfilePhoto($previousPublicId, $user->id);
        }

        return ApiResponse::success([
            'user' => $user->fresh(),
            'profile_photo_url' => $user->profile_photo_url,
        ], 'Profile photo updated successfully');
    }

    /**
     * Remove the authenticated user's profile photo and restore the default avatar.
     */
    public function deletePhoto(Request $request): JsonResponse
    {
        $user = $request->user();
        $previousPublicId = $user->profile_photo_public_id;

        try {
            $user->profile_photo_url = null;
            $user->profile_photo_public_id = null;
            $user->save();
        } catch (Throwable $e) {
            Log::error('Failed to remove profile photo metadata from database.', [
                'user_id' => $user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return ApiResponse::error('Failed to remove profile photo from the database. Please try again.', 500);
        }

        if (! empty($previousPublicId)) {
            $this->cloudinary->deleteProfilePhoto($previousPublicId, $user->id);
        }

        return ApiResponse::success([
            'user' => $user->fresh(),
            'profile_photo_url' => null,
        ], 'Profile photo removed successfully');
    }
}
