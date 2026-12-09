<?php

namespace Tests\Feature;

use App\Exceptions\CloudinaryException;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class AdminMenuImageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    private User $customer;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin_menu@canteen.local',
            'password' => 'secret123',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->staff = User::create([
            'name' => 'Staff User',
            'email' => 'staff_menu@canteen.local',
            'password' => 'secret123',
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->customer = User::create([
            'name' => 'Customer User',
            'email' => 'customer_menu@canteen.local',
            'password' => 'secret123',
            'role' => 'customer',
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'name' => 'Meals',
            'slug' => 'meals',
        ]);
    }

    private function fakePngFile(string $name = 'dish.png'): UploadedFile
    {
        $pngBinary = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        );

        return UploadedFile::fake()->createWithContent($name, $pngBinary);
    }

    public function test_admin_can_create_menu_item_with_cloudinary_image_and_display_on_admin_and_customer_menus(): void
    {
        $expectedUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/adobo.png';
        $expectedPublicId = 'canteena/menu-items/adobo';

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadMenuImage')
            ->once()
            ->with(Mockery::type(UploadedFile::class))
            ->andReturn([
                'url' => $expectedUrl,
                'public_id' => $expectedPublicId,
            ]);
        $mock->shouldNotReceive('deleteMenuImage');
        $this->app->instance(CloudinaryService::class, $mock);

        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/admin/menu', [
            'name' => 'Chicken Adobo',
            'category' => 'Meals',
            'price' => 95,
            'quantity' => 30,
            'is_active' => true,
            'image' => $this->fakePngFile('adobo.png'),
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.image_url', $expectedUrl)
            ->assertJsonPath('data.emoji', '🍛')
            ->assertJsonMissingPath('data.image_public_id');

        $itemId = $response->json('data.id');

        $this->assertDatabaseHas('menu_items', [
            'id' => $itemId,
            'image_url' => $expectedUrl,
            'image_public_id' => $expectedPublicId,
        ]);

        // Visible in Admin menu listing
        $this->getJson('/api/v1/admin/menu')
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.image_url', $expectedUrl)
            ->assertJsonMissingPath('data.items.0.image_public_id');

        // Visible in public Customer menu catalog
        $this->getJson('/api/v1/menu/items')
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.image_url', $expectedUrl)
            ->assertJsonPath('data.items.0.emoji', '🍛')
            ->assertJsonMissingPath('data.items.0.image_public_id');
    }

    public function test_admin_editing_item_without_new_image_preserves_existing_image(): void
    {
        $existingUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/existing.png';
        $existingPublicId = 'canteena/menu-items/existing';

        $item = new MenuItem([
            'category_id' => $this->category->id,
            'name' => 'Pork Sinigang',
            'price' => 110,
            'daily_stock_limit' => 25,
            'current_stock' => 25,
            'is_active' => true,
            'image_url' => $existingUrl,
        ]);
        $item->image_public_id = $existingPublicId;
        $item->save();

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldNotReceive('uploadMenuImage');
        $mock->shouldNotReceive('deleteMenuImage');
        $this->app->instance(CloudinaryService::class, $mock);

        Sanctum::actingAs($this->admin);

        $response = $this->postJson("/api/v1/admin/menu/{$item->id}", [
            'name' => 'Pork Sinigang Special',
            'price' => 125,
            'quantity' => 20,
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Pork Sinigang Special')
            ->assertJsonPath('data.image_url', $existingUrl);

        $this->assertDatabaseHas('menu_items', [
            'id' => $item->id,
            'image_url' => $existingUrl,
            'image_public_id' => $existingPublicId,
        ]);
    }

    public function test_admin_can_replace_image_and_deletes_old_cloudinary_asset_after_db_update(): void
    {
        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/old.png';
        $oldPublicId = 'canteena/menu-items/old';
        $newUrl = 'https://res.cloudinary.com/demo/image/upload/v2/canteena/menu-items/new.png';
        $newPublicId = 'canteena/menu-items/new';

        $item = new MenuItem([
            'category_id' => $this->category->id,
            'name' => 'Chicken Inasal',
            'price' => 120,
            'daily_stock_limit' => 30,
            'current_stock' => 30,
            'is_active' => true,
            'image_url' => $oldUrl,
        ]);
        $item->image_public_id = $oldPublicId;
        $item->save();

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadMenuImage')
            ->once()
            ->with(Mockery::type(UploadedFile::class), $item->id)
            ->andReturn([
                'url' => $newUrl,
                'public_id' => $newPublicId,
            ]);
        $mock->shouldReceive('deleteMenuImage')
            ->once()
            ->with($oldPublicId, $item->id)
            ->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);

        Sanctum::actingAs($this->admin);

        $response = $this->postJson("/api/v1/admin/menu/{$item->id}", [
            'image' => $this->fakePngFile('inasal.png'),
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.image_url', $newUrl)
            ->assertJsonMissingPath('data.image_public_id');

        $this->assertDatabaseHas('menu_items', [
            'id' => $item->id,
            'image_url' => $newUrl,
            'image_public_id' => $newPublicId,
        ]);
    }

    public function test_failed_replacement_preserves_existing_image_and_does_not_delete_old_asset(): void
    {
        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/keep.png';
        $oldPublicId = 'canteena/menu-items/keep';

        $item = new MenuItem([
            'category_id' => $this->category->id,
            'name' => 'Tapsilog',
            'price' => 99,
            'daily_stock_limit' => 20,
            'current_stock' => 20,
            'is_active' => true,
            'image_url' => $oldUrl,
        ]);
        $item->image_public_id = $oldPublicId;
        $item->save();

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadMenuImage')
            ->once()
            ->andThrow(new CloudinaryException('Unable to upload menu image right now. Please try again later.', 502));
        $mock->shouldNotReceive('deleteMenuImage');
        $this->app->instance(CloudinaryService::class, $mock);

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/admin/menu/{$item->id}", [
            'image' => $this->fakePngFile(),
        ])->assertStatus(502)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('menu_items', [
            'id' => $item->id,
            'image_url' => $oldUrl,
            'image_public_id' => $oldPublicId,
        ]);
    }

    public function test_admin_deleting_menu_item_cleans_up_cloudinary_image(): void
    {
        $publicId = 'canteena/menu-items/to-delete';
        $item = new MenuItem([
            'category_id' => $this->category->id,
            'name' => 'Lumpia Shanghai',
            'price' => 55,
            'daily_stock_limit' => 40,
            'current_stock' => 40,
            'is_active' => true,
            'image_url' => 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/to-delete.png',
        ]);
        $item->image_public_id = $publicId;
        $item->save();

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('deleteMenuImage')
            ->once()
            ->with($publicId, $item->id)
            ->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);

        Sanctum::actingAs($this->admin);

        $this->deleteJson("/api/v1/admin/menu/{$item->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('menu_items', ['id' => $item->id]);
    }

    public function test_items_without_images_and_role_permissions_and_file_validation_and_folder_guards(): void
    {
        // Existing menu item without image keeps fallback cleanly
        $plainItem = MenuItem::create([
            'category_id' => $this->category->id,
            'name' => 'Tapsilog Classic',
            'price' => 85,
            'daily_stock_limit' => 15,
            'current_stock' => 15,
            'is_active' => true,
            'image_url' => null,
        ]);

        $this->getJson('/api/v1/menu/items')
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.image_url', null)
            ->assertJsonPath('data.items.0.emoji', '🍳');

        // Unauthenticated, customer, and staff cannot manage menu images
        $this->postJson('/api/v1/admin/menu', [
            'name' => 'Unauthorized',
            'price' => 50,
            'image' => $this->fakePngFile(),
        ])->assertStatus(401);

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/v1/admin/menu', [
            'name' => 'Customer Blocked',
            'price' => 50,
            'image' => $this->fakePngFile(),
        ])->assertStatus(403);

        Sanctum::actingAs($this->staff);
        $this->postJson("/api/v1/admin/menu/{$plainItem->id}", [
            'image' => $this->fakePngFile(),
        ])->assertStatus(403);
        $this->deleteJson("/api/v1/admin/menu/{$plainItem->id}")->assertStatus(403);

        // Client-supplied image_url / image_public_id are ignored (not trusted)
        Sanctum::actingAs($this->admin);
        $spoofedUrlRes = $this->postJson('/api/v1/admin/menu', [
            'name' => 'No Direct Url Item',
            'category' => 'Meals',
            'price' => 60,
            'image_url' => 'https://evil.example/fake.png',
            'image_public_id' => 'unrelated/folder/evil',
        ]);
        $spoofedUrlRes->assertStatus(201)
            ->assertJsonPath('data.image_url', null);

        // Oversized (> 5120 KB) and unsupported/corrupted files rejected
        $oversized = UploadedFile::fake()->create('huge.png', 5200, 'image/png');
        $this->postJson('/api/v1/admin/menu', [
            'name' => 'Too Big',
            'price' => 50,
            'image' => $oversized,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        $spoofedImage = UploadedFile::fake()->createWithContent('fake.jpg', 'plain text bytes');
        $this->postJson('/api/v1/admin/menu', [
            'name' => 'Corrupted',
            'price' => 50,
            'image' => $spoofedImage,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        $gifBinary = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF!\xF9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
        $gifFile = UploadedFile::fake()->createWithContent('dish.gif', $gifBinary);
        $this->postJson('/api/v1/admin/menu', [
            'name' => 'Gif Unsupported',
            'price' => 50,
            'image' => $gifFile,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['image']);

        // Folder isolation check for menu assets
        $service = app(CloudinaryService::class);
        $this->assertTrue($service->isManagedMenuAsset('canteena/menu-items/adobo'));
        $this->assertFalse($service->isManagedMenuAsset('canteena/profile-photos/user_1/avatar'));
        $this->assertFalse($service->isManagedMenuAsset('other-folder/asset'));
    }

    public function test_database_save_failure_cleans_up_new_menu_image(): void
    {
        $newPublicId = 'canteena/menu-items/orphan';
        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadMenuImage')
            ->once()
            ->andReturn([
                'url' => 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/orphan.png',
                'public_id' => $newPublicId,
            ]);
        $mock->shouldReceive('deleteMenuImage')
            ->once()
            ->with($newPublicId)
            ->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);

        Schema::table('menu_items', function ($table) {
            $table->dropColumn('image_public_id');
        });

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/admin/menu', [
            'name' => 'Schema Fail Item',
            'category' => 'Meals',
            'price' => 70,
            'image' => $this->fakePngFile(),
        ])->assertStatus(500)
            ->assertJsonPath('success', false);
    }

    public function test_clear_local_media_urls_migration_removes_localhost_media_and_preserves_cloudinary(): void
    {
        $localItem = MenuItem::create([
            'category_id' => $this->category->id,
            'name' => 'Local Media Item',
            'price' => 65,
            'daily_stock_limit' => 20,
            'current_stock' => 20,
            'is_active' => true,
            'image_url' => 'http://localhost:8000/api/v1/media/menu/76VeduOZJbKi5.png',
        ]);

        $cloudinaryUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/adobo.png';
        $cloudItem = MenuItem::create([
            'category_id' => $this->category->id,
            'name' => 'Cloud Media Item',
            'price' => 85,
            'daily_stock_limit' => 20,
            'current_stock' => 20,
            'is_active' => true,
            'image_url' => $cloudinaryUrl,
        ]);

        $migration = require database_path('migrations/2026_12_09_000001_clear_local_media_urls.php');
        $migration->up();

        $this->assertDatabaseHas('menu_items', [
            'id' => $localItem->id,
            'image_url' => null,
        ]);

        $this->assertDatabaseHas('menu_items', [
            'id' => $cloudItem->id,
            'image_url' => $cloudinaryUrl,
        ]);
    }
}
