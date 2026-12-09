<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CloudinaryException;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\OrderItem;
use App\Services\CanteenCache;
use App\Services\CloudinaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminMenuController extends Controller
{
    public function __construct(
        protected CloudinaryService $cloudinary
    ) {}

    /**
     * List all menu items for admin management with live today's ordered counts.
     */
    public function index(): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        $orderedTodayMap = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereDate('orders.order_date', $today)
            ->where('orders.status', '!=', 'cancelled')
            ->selectRaw('order_items.menu_item_id, COALESCE(SUM(order_items.quantity), 0) as ordered_qty')
            ->groupBy('order_items.menu_item_id')
            ->pluck('ordered_qty', 'order_items.menu_item_id');

        $items = MenuItem::with('category:id,name,slug')
            ->orderBy('id')
            ->get()
            ->map(function (MenuItem $item) use ($orderedTodayMap) {
                return $this->formatAdminItem($item, (int) ($orderedTodayMap->get($item->id) ?? 0));
            });

        return ApiResponse::success([
            'items' => $items,
            'today_date' => $today,
        ], 'Admin menu items retrieved successfully');
    }

    /**
     * Create a new menu item with optional photo upload.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category_id' => 'nullable|integer|exists:categories,id',
            'category' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'quantity' => 'nullable|integer|min:0',
            'daily_stock_limit' => 'nullable|integer|min:0',
            'current_stock' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
            'description' => 'nullable|string|max:1000',
            'desc' => 'nullable|string|max:1000',
            'image' => $this->menuImageValidationRules(),
        ], $this->menuImageValidationMessages());

        $uploadedImage = null;
        if ($request->hasFile('image')) {
            $file = $request->file('image');
            if ($invalidResponse = $this->validateImageSignature($file)) {
                return $invalidResponse;
            }

            try {
                $uploadedImage = $this->cloudinary->uploadMenuImage($file);
            } catch (CloudinaryException $e) {
                return ApiResponse::error($e->getMessage(), $e->statusCode);
            }
        }

        $categoryId = $this->resolveCategoryId($validated['category_id'] ?? null, $validated['category'] ?? null);
        $quantity = (int) ($validated['quantity'] ?? $validated['current_stock'] ?? $validated['daily_stock_limit'] ?? 50);
        $stockLimit = (int) ($validated['daily_stock_limit'] ?? $quantity);
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        try {
            $menuItem = DB::transaction(function () use ($validated, $categoryId, $quantity, $stockLimit, $isActive, $uploadedImage, $request) {
                $item = new MenuItem([
                    'category_id' => $categoryId,
                    'name' => trim($validated['name']),
                    'description' => $validated['description'] ?? $validated['desc'] ?? null,
                    'price' => $validated['price'],
                    'daily_stock_limit' => $stockLimit,
                    'current_stock' => $quantity,
                    'is_sold_out' => $quantity <= 0,
                    'is_active' => $isActive,
                    'active_date' => $isActive ? Carbon::today()->toDateString() : null,
                    'image_url' => $uploadedImage['url'] ?? null,
                ]);
                $item->image_public_id = $uploadedImage['public_id'] ?? null;
                $item->save();

                AuditLog::create([
                    'user_id' => $request->user()?->id,
                    'action' => 'create_menu_item',
                    'entity_type' => 'menu_items',
                    'entity_id' => (string) $item->id,
                    'details' => ['name' => $item->name, 'price' => $item->price, 'quantity' => $quantity],
                    'ip_address' => $request->ip(),
                ]);

                return $item;
            });
        } catch (Throwable $e) {
            Log::error('Failed to persist new menu item after Cloudinary upload.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if (! empty($uploadedImage['public_id'])) {
                $this->cloudinary->deleteMenuImage($uploadedImage['public_id']);
            }

            return ApiResponse::error('Failed to save menu item to the database. Please try again.', 500);
        }

        $menuItem->load('category:id,name,slug');

        return ApiResponse::success(
            $this->formatAdminItem($menuItem, 0),
            'Menu item created successfully',
            201
        );
    }

    /**
     * Update an existing menu item, its quantity, status, or uploaded picture.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $menuItem = MenuItem::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'category_id' => 'nullable|integer|exists:categories,id',
            'category' => 'nullable|string',
            'price' => 'sometimes|required|numeric|min:0',
            'quantity' => 'nullable|integer|min:0',
            'daily_stock_limit' => 'nullable|integer|min:0',
            'current_stock' => 'nullable|integer|min:0',
            'is_sold_out' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
            'description' => 'nullable|string|max:1000',
            'desc' => 'nullable|string|max:1000',
            'remove_image' => 'nullable|boolean',
            'image' => $this->menuImageValidationRules(),
        ], $this->menuImageValidationMessages());

        $previousPublicId = $menuItem->image_public_id;
        $uploadedImage = null;
        $shouldRemoveOldImage = false;

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            if ($invalidResponse = $this->validateImageSignature($file)) {
                return $invalidResponse;
            }

            try {
                $uploadedImage = $this->cloudinary->uploadMenuImage($file, $menuItem->id);
            } catch (CloudinaryException $e) {
                return ApiResponse::error($e->getMessage(), $e->statusCode);
            }

            $menuItem->image_url = $uploadedImage['url'];
            $menuItem->image_public_id = $uploadedImage['public_id'];
            $shouldRemoveOldImage = ! empty($previousPublicId) && $previousPublicId !== $uploadedImage['public_id'];
        } elseif (! empty($validated['remove_image'])) {
            $menuItem->image_url = null;
            $menuItem->image_public_id = null;
            $shouldRemoveOldImage = ! empty($previousPublicId);
        }

        if (! empty($validated['category']) || isset($validated['category_id'])) {
            $menuItem->category_id = $this->resolveCategoryId($validated['category_id'] ?? null, $validated['category'] ?? null);
        }

        if (isset($validated['name'])) {
            $menuItem->name = trim($validated['name']);
        }
        if (isset($validated['price'])) {
            $menuItem->price = $validated['price'];
        }

        $hasExplicitDailyLimit = array_key_exists('daily_stock_limit', $validated) && $validated['daily_stock_limit'] !== null;
        if ($hasExplicitDailyLimit) {
            $menuItem->daily_stock_limit = (int) $validated['daily_stock_limit'];
        }

        if (array_key_exists('quantity', $validated) && $validated['quantity'] !== null) {
            $newQty = (int) $validated['quantity'];
            $menuItem->current_stock = $newQty;
            if (! $hasExplicitDailyLimit) {
                $menuItem->daily_stock_limit = max($newQty, (int) $menuItem->daily_stock_limit);
            }
            if (! array_key_exists('is_sold_out', $validated)) {
                $menuItem->is_sold_out = $newQty <= 0;
            }
        } elseif (array_key_exists('current_stock', $validated) && $validated['current_stock'] !== null) {
            $menuItem->current_stock = (int) $validated['current_stock'];
        }

        if (array_key_exists('is_sold_out', $validated) && $validated['is_sold_out'] !== null) {
            $menuItem->is_sold_out = (bool) $validated['is_sold_out'];
        }
        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $menuItem->is_active = (bool) $validated['is_active'];
            $menuItem->active_date = $menuItem->is_active ? Carbon::today()->toDateString() : null;
        }
        if (array_key_exists('description', $validated) || array_key_exists('desc', $validated)) {
            $menuItem->description = $validated['description'] ?? $validated['desc'];
        }

        try {
            DB::transaction(function () use ($menuItem, $validated, $request) {
                $menuItem->save();

                AuditLog::create([
                    'user_id' => $request->user()?->id,
                    'action' => 'update_menu_item',
                    'entity_type' => 'menu_items',
                    'entity_id' => (string) $menuItem->id,
                    'details' => collect($validated)->except(['image'])->all(),
                    'ip_address' => $request->ip(),
                ]);
            });
        } catch (Throwable $e) {
            Log::error('Failed to persist updated menu item metadata.', [
                'menu_item_id' => $menuItem->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            if (! empty($uploadedImage['public_id'])) {
                $this->cloudinary->deleteMenuImage($uploadedImage['public_id'], $menuItem->id);
            }

            return ApiResponse::error('Failed to save menu item updates to the database. Please try again.', 500);
        }

        if ($shouldRemoveOldImage && ! empty($previousPublicId)) {
            $this->cloudinary->deleteMenuImage($previousPublicId, $menuItem->id);
        }

        $menuItem->load('category:id,name,slug');

        $orderedToday = (int) OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereDate('orders.order_date', Carbon::today()->toDateString())
            ->where('orders.status', '!=', 'cancelled')
            ->where('order_items.menu_item_id', $menuItem->id)
            ->sum('order_items.quantity');

        return ApiResponse::success(
            $this->formatAdminItem($menuItem, $orderedToday),
            'Menu item updated successfully'
        );
    }

    /**
     * Activate or deactivate a meal on today's customer menu without deleting it.
     */
    public function toggleActive(Request $request, int $id): JsonResponse
    {
        $menuItem = MenuItem::findOrFail($id);

        if ($request->has('is_active')) {
            $menuItem->is_active = (bool) $request->input('is_active');
        } else {
            $menuItem->is_active = ! ($menuItem->is_active ?? true);
        }

        $menuItem->active_date = $menuItem->is_active ? Carbon::today()->toDateString() : null;
        $menuItem->save();

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'toggle_menu_active',
            'entity_type' => 'menu_items',
            'entity_id' => (string) $menuItem->id,
            'details' => [
                'item_name' => $menuItem->name,
                'is_active' => $menuItem->is_active,
                'active_date' => $menuItem->active_date?->toDateString(),
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success([
            'id' => $menuItem->id,
            'is_active' => (bool) $menuItem->is_active,
            'active_date' => $menuItem->active_date?->toDateString(),
        ], $menuItem->is_active ? 'Meal activated for today\'s menu' : 'Meal deactivated from today\'s menu');
    }

    /**
     * Reset current_stock to daily_stock_limit for all active menu items.
     */
    public function resetDailyStock(Request $request): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        $updatedCount = DB::transaction(function () use ($today, $request) {
            $firstActiveId = MenuItem::where('is_active', true)->orderBy('id')->value('id') ?? 0;

            $count = MenuItem::where('is_active', true)->update([
                'current_stock' => DB::raw('CASE WHEN daily_stock_limit > 0 THEN daily_stock_limit ELSE 0 END'),
                'is_sold_out' => DB::raw('CASE WHEN daily_stock_limit <= 0 THEN true ELSE false END'),
                'active_date' => $today,
                'updated_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'reset_daily_stock',
                'entity_type' => 'menu_items',
                'entity_id' => $firstActiveId,
                'details' => [
                    'scope' => 'bulk_active_items',
                    'updated_count' => $count,
                    'active_date' => $today,
                ],
                'ip_address' => $request->ip(),
            ]);

            DB::afterCommit(fn () => CanteenCache::forgetMenu());

            return $count;
        });

        return ApiResponse::success([
            'updated_count' => $updatedCount,
            'today_date' => $today,
        ], "Reset daily stock for {$updatedCount} active menu items");
    }

    /**
     * Delete a menu item and clean up its managed Cloudinary image if present.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $menuItem = MenuItem::findOrFail($id);
        $itemName = $menuItem->name;
        $imagePublicId = $menuItem->image_public_id;

        DB::transaction(function () use ($menuItem, $id, $itemName, $request) {
            $menuItem->delete();

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'action' => 'delete_menu_item',
                'entity_type' => 'menu_items',
                'entity_id' => (string) $id,
                'details' => ['name' => $itemName],
                'ip_address' => $request->ip(),
            ]);
        });

        if (! empty($imagePublicId)) {
            $this->cloudinary->deleteMenuImage($imagePublicId, $id);
        }

        return ApiResponse::success(null, 'Menu item deleted successfully');
    }

    /**
     * Validation rules for optional menu item image uploads.
     *
     * @return list<string>
     */
    protected function menuImageValidationRules(): array
    {
        return [
            'nullable',
            'file',
            'image',
            'mimetypes:image/jpeg,image/png,image/webp',
            'max:5120',
        ];
    }

    /**
     * Custom validation messages for menu item image uploads.
     *
     * @return array<string, string>
     */
    protected function menuImageValidationMessages(): array
    {
        return [
            'image.uploaded' => 'Menu image failed to upload. Please ensure it is 5MB or smaller.',
            'image.image' => 'The selected file must be a valid image.',
            'image.mimetypes' => 'Menu image must be a JPG, JPEG, PNG, or WebP image.',
            'image.max' => 'Menu image must not exceed 5MB.',
        ];
    }

    /**
     * Verify actual raster image headers rather than trusting file extension or MIME string alone.
     */
    protected function validateImageSignature(UploadedFile $file): ?JsonResponse
    {
        $imageInfo = @getimagesize($file->getRealPath());
        $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

        if ($imageInfo === false || ! in_array($imageInfo[2], $allowedImageTypes, true)) {
            return ApiResponse::error(
                'Menu image must be a valid JPG, JPEG, PNG, or WebP image.',
                422,
                ['image' => ['Menu image must be a valid JPG, JPEG, PNG, or WebP image.']]
            );
        }

        return null;
    }

    protected function resolveCategoryId(?int $categoryId, ?string $categoryName): int
    {
        if ($categoryId) {
            return $categoryId;
        }

        if ($categoryName) {
            $cat = Category::where('name', $categoryName)
                ->orWhere('slug', strtolower($categoryName))
                ->first();
            if ($cat) {
                return $cat->id;
            }
        }

        return Category::first()?->id ?? 1;
    }

    /**
     * Format menu item consistently for the Admin Management Portal.
     *
     * @return array<string, mixed>
     */
    protected function formatAdminItem(MenuItem $item, int $orderedToday): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'category_id' => $item->category_id,
            'category' => $item->category?->name ?? 'Meals',
            'category_slug' => $item->category?->slug ?? 'meals',
            'price' => number_format((float) $item->price, 2, '.', ''),
            'daily_stock_limit' => (int) $item->daily_stock_limit,
            'current_stock' => (int) $item->current_stock,
            'quantity' => (int) $item->current_stock,
            'ordered_count' => $orderedToday,
            'is_active' => (bool) ($item->is_active ?? true),
            'active_date' => $item->active_date?->toDateString(),
            'is_sold_out' => (bool) $item->is_sold_out,
            'description' => $item->description,
            'desc' => $item->description,
            'image_url' => $item->image_url,
            'emoji' => MenuItem::resolveEmoji($item->name, $item->image_url),
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }
}
