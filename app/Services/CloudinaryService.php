<?php

namespace App\Services;

use App\Exceptions\CloudinaryException;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Throwable;

class CloudinaryService
{
    /**
     * Determine whether required Cloudinary credentials are configured.
     */
    public function isConfigured(): bool
    {
        return class_exists(Cloudinary::class)
            && $this->cloudName() !== ''
            && $this->apiKey() !== ''
            && $this->apiSecret() !== '';
    }

    /**
     * Build the per-user Cloudinary folder path for profile photos.
     */
    public function profileFolder(int $userId): string
    {
        return $this->baseProfileFolder().'/user_'.$userId;
    }

    /**
     * Verify whether a public ID belongs to this user's managed profile photo folder.
     */
    public function isManagedProfileAsset(string $publicId, int $userId): bool
    {
        return $publicId !== '' && str_starts_with($publicId, $this->profileFolder($userId).'/');
    }

    /**
     * Build the Cloudinary folder path for menu item images.
     */
    public function menuFolder(): string
    {
        return trim((string) config('cloudinary.menu_folder', 'canteena/menu-items'), '/');
    }

    /**
     * Verify whether a public ID belongs to Canteena's managed menu items folder.
     */
    public function isManagedMenuAsset(string $publicId): bool
    {
        return $publicId !== '' && str_starts_with($publicId, $this->menuFolder().'/');
    }

    /**
     * Upload a validated profile photo to Cloudinary and return its HTTPS URL and public ID.
     *
     * @return array{url: string, public_id: string}
     */
    public function uploadProfilePhoto(UploadedFile $file, int $userId): array
    {
        return $this->uploadImageToFolder(
            $file,
            $this->profileFolder($userId),
            [
                [
                    'width' => 512,
                    'height' => 512,
                    'crop' => 'limit',
                    'quality' => 'auto',
                    'fetch_format' => 'auto',
                ],
            ],
            'profile photo',
            ['user_id' => $userId]
        );
    }

    /**
     * Delete a user's managed profile photo from Cloudinary.
     */
    public function deleteProfilePhoto(string $publicId, int $userId): bool
    {
        if (! $this->isManagedProfileAsset($publicId, $userId)) {
            return false;
        }

        return $this->deleteManagedAsset($publicId, 'profile photo', ['user_id' => $userId]);
    }

    /**
     * Upload a validated menu item image to Cloudinary and return its HTTPS URL and public ID.
     *
     * @return array{url: string, public_id: string}
     */
    public function uploadMenuImage(UploadedFile $file, ?int $menuItemId = null): array
    {
        return $this->uploadImageToFolder(
            $file,
            $this->menuFolder(),
            [
                [
                    'width' => 1024,
                    'height' => 1024,
                    'crop' => 'limit',
                    'quality' => 'auto',
                    'fetch_format' => 'auto',
                ],
            ],
            'menu image',
            ['menu_item_id' => $menuItemId]
        );
    }

    /**
     * Delete a managed menu item image from Cloudinary.
     */
    public function deleteMenuImage(string $publicId, ?int $menuItemId = null): bool
    {
        if (! $this->isManagedMenuAsset($publicId)) {
            return false;
        }

        return $this->deleteManagedAsset($publicId, 'menu image', ['menu_item_id' => $menuItemId]);
    }

    /**
     * Upload a payment-related image (GCash QR or payment proof) to Cloudinary.
     *
     * @return array{url: string, public_id: string}
     */
    public function uploadPaymentImage(UploadedFile $file, string $subFolder, string $assetLabel): array
    {
        $folder = 'canteena/'.trim($subFolder, '/');

        return $this->uploadImageToFolder(
            $file,
            $folder,
            [
                [
                    'width' => 1400,
                    'height' => 1400,
                    'crop' => 'limit',
                    'quality' => 'auto',
                    'fetch_format' => 'auto',
                ],
            ],
            $assetLabel
        );
    }

    /**
     * Delete a payment-related image from Cloudinary.
     */
    public function deletePaymentImage(string $publicId, string $subFolder, string $assetLabel): bool
    {
        $prefix = 'canteena/'.trim($subFolder, '/').'/';
        if ($publicId === '' || ! str_starts_with($publicId, $prefix)) {
            return false;
        }

        return $this->deleteManagedAsset($publicId, $assetLabel);
    }

    /**
     * Shared upload pipeline enforcing folder isolation, allowed formats, HTTPS URLs, and safe logging.
     *
     * @param  array<int, array<string, mixed>>  $transformation
     * @param  array<string, mixed>  $logContext
     * @return array{url: string, public_id: string}
     */
    protected function uploadImageToFolder(
        UploadedFile $file,
        string $folder,
        array $transformation,
        string $assetLabel,
        array $logContext = []
    ): array {
        $client = $this->createClient($assetLabel);

        try {
            $result = $client->uploadApi()->upload($file->getRealPath(), [
                'folder' => $folder,
                'resource_type' => 'image',
                'allowed_formats' => ['jpg', 'jpeg', 'png', 'webp'],
                'unique_filename' => true,
                'overwrite' => false,
                'transformation' => $transformation,
            ]);
        } catch (Throwable $e) {
            Log::error("Cloudinary {$assetLabel} upload failed.", array_merge($logContext, [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]));

            throw new CloudinaryException(
                "Unable to upload {$assetLabel} right now. Please try again later.",
                502,
                $e
            );
        }

        $secureUrl = isset($result['secure_url']) ? (string) $result['secure_url'] : '';
        $publicId = isset($result['public_id']) ? (string) $result['public_id'] : '';

        if ($secureUrl === '' || ! str_starts_with($secureUrl, 'https://') || $publicId === '') {
            Log::error("Cloudinary {$assetLabel} upload returned incomplete or non-HTTPS metadata.", array_merge($logContext, [
                'has_secure_url' => $secureUrl !== '',
                'has_public_id' => $publicId !== '',
            ]));

            throw new CloudinaryException(
                'Image storage returned an invalid response. Please try again.',
                502
            );
        }

        return [
            'url' => $secureUrl,
            'public_id' => $publicId,
        ];
    }

    /**
     * Shared Cloudinary asset deletion helper after caller verifies asset ownership/prefix.
     *
     * @param  array<string, mixed>  $logContext
     */
    protected function deleteManagedAsset(string $publicId, string $assetLabel, array $logContext = []): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        try {
            $this->createClient($assetLabel)->uploadApi()->destroy($publicId, [
                'resource_type' => 'image',
                'invalidate' => true,
            ]);

            return true;
        } catch (Throwable $e) {
            Log::warning("Cloudinary previous {$assetLabel} cleanup failed.", array_merge($logContext, [
                'public_id' => $publicId,
                'message' => $e->getMessage(),
            ]));

            return false;
        }
    }

    /**
     * Instantiate the official Cloudinary SDK client using backend-only configuration.
     */
    protected function createClient(string $assetLabel = 'image'): Cloudinary
    {
        if (! $this->isConfigured()) {
            Log::error("Cloudinary {$assetLabel} operation attempted without required environment credentials.");

            throw new CloudinaryException(
                'Image upload is not configured. Missing Cloudinary credentials on the server.',
                503
            );
        }

        return new Cloudinary([
            'cloud' => [
                'cloud_name' => $this->cloudName(),
                'api_key' => $this->apiKey(),
                'api_secret' => $this->apiSecret(),
            ],
            'url' => [
                'secure' => true,
            ],
        ]);
    }

    protected function baseProfileFolder(): string
    {
        return trim((string) config('cloudinary.profile_folder', 'canteena/profile-photos'), '/');
    }

    protected function cloudName(): string
    {
        return trim((string) config('cloudinary.cloud_name', ''));
    }

    protected function apiKey(): string
    {
        return trim((string) config('cloudinary.api_key', ''));
    }

    protected function apiSecret(): string
    {
        return trim((string) config('cloudinary.api_secret', ''));
    }
}
