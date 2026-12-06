<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminCategoryController extends Controller
{
    /**
     * List all menu categories with item counts.
     */
    public function index(): JsonResponse
    {
        $categories = Category::withCount('menuItems')
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Category $cat) => [
                'id' => $cat->id,
                'name' => $cat->name,
                'slug' => $cat->slug,
                'display_order' => (int) $cat->display_order,
                'is_active' => (bool) $cat->is_active,
                'menu_items_count' => (int) $cat->menu_items_count,
            ]);

        return ApiResponse::success([
            'categories' => $categories,
        ], 'Categories retrieved successfully');
    }

    /**
     * Create a new menu category.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:categories,name',
            'slug' => 'nullable|string|max:120|unique:categories,slug',
            'display_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $slug = ! empty($validated['slug'])
            ? Str::slug($validated['slug'])
            : Str::slug($validated['name']);

        if (Category::where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(4));
        }

        $category = Category::create([
            'name' => trim($validated['name']),
            'slug' => $slug,
            'display_order' => (int) ($validated['display_order'] ?? (Category::max('display_order') + 1)),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'create_category',
            'entity_type' => 'categories',
            'entity_id' => (string) $category->id,
            'details' => ['name' => $category->name, 'slug' => $category->slug],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success($category, 'Category created successfully', 201);
    }

    /**
     * Update an existing menu category.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('categories', 'name')->ignore($category->id)],
            'slug' => ['nullable', 'string', 'max:120', Rule::unique('categories', 'slug')->ignore($category->id)],
            'display_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $category->name = trim($validated['name']);
        if (! empty($validated['slug'])) {
            $category->slug = Str::slug($validated['slug']);
        }
        if (array_key_exists('display_order', $validated) && $validated['display_order'] !== null) {
            $category->display_order = (int) $validated['display_order'];
        }
        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $category->is_active = (bool) $validated['is_active'];
        }

        $category->save();

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'update_category',
            'entity_type' => 'categories',
            'entity_id' => (string) $category->id,
            'details' => [
                'name' => $category->name,
                'slug' => $category->slug,
                'display_order' => $category->display_order,
                'is_active' => $category->is_active,
            ],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success($category, 'Category updated successfully');
    }

    /**
     * Delete a menu category if it has no linked menu items.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        if ($category->menuItems()->exists()) {
            return ApiResponse::error(
                'Cannot delete a category that still has menu items assigned. Reassign or remove its items first.',
                409
            );
        }

        $name = $category->name;
        $category->delete();

        AuditLog::create([
            'user_id' => $request->user()?->id,
            'action' => 'delete_category',
            'entity_type' => 'categories',
            'entity_id' => (string) $id,
            'details' => ['name' => $name],
            'ip_address' => $request->ip(),
        ]);

        return ApiResponse::success(null, 'Category deleted successfully');
    }
}
