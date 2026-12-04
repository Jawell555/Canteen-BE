<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CloudinaryException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\CloudinaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PaymentSettingController extends Controller
{
    public const GCASH_QR_KEY = 'gcash_qr_url';

    public function __construct(
        protected CloudinaryService $cloudinaryService
    ) {}

    /**
     * Publicly retrieve the active GCash QR code URL for customer checkout.
     */
    public function showGcashQr(): JsonResponse
    {
        $setting = AppSetting::find(self::GCASH_QR_KEY);

        return ApiResponse::success([
            'gcash_qr_url' => $setting?->value,
        ], 'GCash QR retrieved');
    }

    /**
     * Upload or replace the GCash QR code image (Admin only).
     */
    public function updateGcashQr(Request $request): JsonResponse
    {
        $request->validate([
            'qr_image' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        $file = $request->file('qr_image');
        $imageInfo = @getimagesize($file->getRealPath());
        $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

        if ($imageInfo === false || ! in_array($imageInfo[2], $allowedImageTypes, true)) {
            return ApiResponse::error(
                'GCash QR code must be a valid JPEG, PNG, or WebP image.',
                422,
                ['qr_image' => ['GCash QR code must be a valid JPEG, PNG, or WebP image.']]
            );
        }

        $existing = AppSetting::find(self::GCASH_QR_KEY);
        $previousValue = $existing?->value;
        $previousPublicId = $existing?->public_id;

        if ($this->cloudinaryService->isConfigured()) {
            try {
                $uploaded = $this->cloudinaryService->uploadPaymentImage($file, 'payment-qr', 'GCash QR code');
            } catch (CloudinaryException $e) {
                return ApiResponse::error($e->getMessage(), $e->statusCode);
            }
            $url = $uploaded['url'];
            $publicId = $uploaded['public_id'];
        } else {
            $path = $file->store('payment', 'public');
            $url = $request->getSchemeAndHttpHost().'/api/v1/media/payment/'.basename($path);
            $publicId = null;
        }

        AppSetting::updateOrCreate(
            ['key' => self::GCASH_QR_KEY],
            [
                'value' => $url,
                'public_id' => $publicId,
            ]
        );

        if ($previousPublicId && $this->cloudinaryService->isConfigured()) {
            $this->cloudinaryService->deletePaymentImage($previousPublicId, 'payment-qr', 'GCash QR code');
        } elseif ($previousValue && str_contains($previousValue, '/api/v1/media/payment/')) {
            $oldFilename = basename((string) parse_url($previousValue, PHP_URL_PATH));
            if ($oldFilename !== '') {
                Storage::disk('public')->delete('payment/'.$oldFilename);
            }
        }

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'update_gcash_qr',
            'entity_type' => 'AppSetting',
            'entity_id' => 0,
            'details' => [
                'key' => self::GCASH_QR_KEY,
                'gcash_qr_url' => $url,
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success([
            'gcash_qr_url' => $url,
        ], 'GCash QR code updated successfully');
    }
}
