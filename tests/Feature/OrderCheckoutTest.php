<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $meals = Category::create([
            'name' => 'Meals',
            'slug' => 'meals',
            'display_order' => 1,
            'is_active' => true,
        ]);

        MenuItem::create([
            'category_id' => $meals->id,
            'name' => 'Chicken Adobo with Rice',
            'description' => 'Classic savory chicken',
            'price' => 85.00,
            'daily_stock_limit' => 10,
            'current_stock' => 10,
            'is_sold_out' => false,
        ]);
    }

    public function test_menu_catalog_returns_categories_and_items(): void
    {
        $response = $this->getJson('/api/v1/menu/items');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'items',
                    'grouped',
                ],
            ]);
    }

    public function test_guest_can_checkout_with_gcash_and_reserve_stock(): void
    {
        Storage::fake('public');
        $menuItem = MenuItem::first();

        $this->postJson('/api/v1/orders/checkout', [
            'customer_name' => 'Pedro Penduko',
            'payment_method' => 'gcash',
            'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors(['proof_image']);

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $response = $this->post('/api/v1/orders/checkout', [
            'customer_name' => 'Pedro Penduko',
            'customer_phone' => '09191234567',
            'payment_method' => 'gcash',
            'proof_image' => UploadedFile::fake()->createWithContent('gcash-proof.png', $tinyPng),
            'items' => [
                [
                    'menu_item_id' => $menuItem->id,
                    'quantity' => 3,
                    'custom_notes' => 'Extra spicy',
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.formatted_queue_number', '#001')
            ->assertJsonPath('data.daily_queue_number', 1)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'order',
                    'order_uuid',
                    'daily_queue_number',
                    'formatted_queue_number',
                    'hold_expires_at',
                    'hold_seconds_remaining',
                ],
            ]);

        // Stock should be decremented from 10 to 7
        $this->assertEquals(7, $menuItem->fresh()->current_stock);
    }

    public function test_checkout_fails_when_stock_insufficient(): void
    {
        $menuItem = MenuItem::first();

        $response = $this->postJson('/api/v1/orders/checkout', [
            'customer_name' => 'Greedy Buyer',
            'payment_method' => 'counter_cash',
            'items' => [
                [
                    'menu_item_id' => $menuItem->id,
                    'quantity' => 999, // Exceeds 10
                ],
            ],
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('success', false);
    }

    public function test_daily_queue_number_increments_sequentially(): void
    {
        $menuItem = MenuItem::first();

        $res1 = $this->postJson('/api/v1/orders/checkout', [
            'customer_name' => 'Customer One',
            'payment_method' => 'counter_cash',
            'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
        ]);
        $res1->assertStatus(201)->assertJsonPath('data.formatted_queue_number', '#001');

        $res2 = $this->postJson('/api/v1/orders/checkout', [
            'customer_name' => 'Customer Two',
            'payment_method' => 'counter_cash',
            'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
        ]);
        $res2->assertStatus(201)->assertJsonPath('data.formatted_queue_number', '#002');
    }

    public function test_authenticated_customer_checkout_links_order_and_appears_in_history(): void
    {
        if (! Schema::hasTable('feedback')) {
            Schema::create('feedback', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->smallInteger('rating');
                $table->text('comments')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        $customer = User::create([
            'name' => 'Maria Clara',
            'email' => 'maria@campus.edu.ph',
            'phone_number' => '09171112233',
            'password' => bcrypt('password123'),
            'role' => 'customer',
            'is_active' => true,
        ]);

        $token = $customer->createToken('auth_token')->plainTextToken;
        $menuItem = MenuItem::first();

        $checkoutRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/orders/checkout', [
                'customer_name' => $customer->name,
                'payment_method' => 'counter_cash',
                'items' => [
                    [
                        'menu_item_id' => $menuItem->id,
                        'quantity' => 2,
                        'custom_notes' => 'Less rice',
                    ],
                ],
            ]);

        $checkoutRes->assertStatus(201)
            ->assertJsonPath('data.order.user_id', $customer->id);

        $historyRes = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/customer/orders');

        $historyRes->assertStatus(200)
            ->assertJsonCount(1, 'data.orders')
            ->assertJsonPath('data.orders.0.items.0.menu_item_id', $menuItem->id)
            ->assertJsonPath('data.orders.0.items.0.current_stock', 8)
            ->assertJsonPath('data.orders.0.items.0.is_available', true);
    }

    public function test_tracking_enforces_order_ownership_for_customers_and_guests(): void
    {
        $customerA = User::create([
            'name' => 'Customer A',
            'email' => 'customera@campus.edu.ph',
            'password' => bcrypt('password123'),
            'role' => 'customer',
            'is_active' => true,
        ]);
        $customerC = User::create([
            'name' => 'Customer C',
            'email' => 'customerc@campus.edu.ph',
            'password' => bcrypt('password123'),
            'role' => 'customer',
            'is_active' => true,
        ]);

        $tokenA = $customerA->createToken('auth_token')->plainTextToken;
        $tokenC = $customerC->createToken('auth_token')->plainTextToken;
        $menuItem = MenuItem::first();

        // Queue #001: Guest Customer B
        $guestOrderRes = $this->postJson('/api/v1/orders/checkout', [
            'customer_name' => 'Guest B',
            'customer_phone' => '09179998888',
            'payment_method' => 'counter_cash',
            'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
        ]);
        $guestOrderRes->assertStatus(201);
        $guestUuid = $guestOrderRes->json('data.order_uuid');
        $guestId = $guestOrderRes->json('data.order.id');
        $guestToken = $guestOrderRes->json('data.guest_token');
        $this->assertNotEmpty($guestToken);

        // Queue #002: Logged-in Customer A
        $customerAOrderRes = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/api/v1/orders/checkout', [
                'customer_name' => 'Customer A',
                'payment_method' => 'counter_cash',
                'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
            ]);
        $customerAOrderRes->assertStatus(201);
        $customerAUuid = $customerAOrderRes->json('data.order_uuid');

        // Queue #003: Logged-in Customer C
        $this->app['auth']->forgetGuards();
        $customerCOrderRes = $this->withHeader('Authorization', "Bearer {$tokenC}")
            ->postJson('/api/v1/orders/checkout', [
                'customer_name' => 'Customer C',
                'payment_method' => 'counter_cash',
                'items' => [['menu_item_id' => $menuItem->id, 'quantity' => 1]],
            ]);
        $customerCOrderRes->assertStatus(201);
        $customerCUuid = $customerCOrderRes->json('data.order_uuid');

        // 1. Logged-in Customer A can track their own Queue #002 & UUID
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson('/api/v1/orders/lookup?queue_number=002')
            ->assertStatus(200)
            ->assertJsonPath('data.queue_number', '#002');
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson("/api/v1/orders/{$customerAUuid}")
            ->assertStatus(200);

        // 2. Logged-in Customer A CANNOT track Guest B's Queue #001 or UUID
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson('/api/v1/orders/lookup?queue_number=001')
            ->assertStatus(404);
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson("/api/v1/orders/{$guestUuid}")
            ->assertStatus(404);

        // 3. Logged-in Customer A CANNOT track Customer C's Queue #003 or UUID
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson('/api/v1/orders/lookup?queue_number=003')
            ->assertStatus(404);
        $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->getJson("/api/v1/orders/{$customerCUuid}")
            ->assertStatus(404);

        // 4. C-01: Guest WITHOUT X-Guest-Token CANNOT enumerate guest orders
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])
            ->getJson('/api/v1/orders/lookup?queue_number=001')
            ->assertStatus(404);
        $this->withHeaders(['Authorization' => ''])
            ->getJson("/api/v1/orders/{$guestUuid}")
            ->assertStatus(404);

        // 5. C-01: Guest WITH matching X-Guest-Token CAN track UUID & Queue #001 (without PII),
        //    CANNOT track by sequential numeric ID, and CANNOT track customer orders
        $this->withHeaders(['Authorization' => '', 'X-Guest-Token' => $guestToken])
            ->getJson('/api/v1/orders/lookup?queue_number=001')
            ->assertStatus(200)
            ->assertJsonPath('data.queue_number', '#001')
            ->assertJsonMissingPath('data.order.customer_phone')
            ->assertJsonMissingPath('data.order.guest_token');
        $this->withHeaders(['Authorization' => '', 'X-Guest-Token' => $guestToken])
            ->getJson("/api/v1/orders/{$guestUuid}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.order.customer_phone')
            ->assertJsonMissingPath('data.order.guest_token');
        $this->withHeaders(['Authorization' => '', 'X-Guest-Token' => $guestToken])
            ->getJson("/api/v1/orders/{$guestId}")
            ->assertStatus(404);
        $this->withHeaders(['Authorization' => '', 'X-Guest-Token' => $guestToken])
            ->getJson('/api/v1/orders/lookup?queue_number=002')
            ->assertStatus(404);
        $this->withHeaders(['Authorization' => '', 'X-Guest-Token' => $guestToken])
            ->getJson("/api/v1/orders/{$customerAUuid}")
            ->assertStatus(404);
    }

    public function test_admin_can_upload_gcash_qr_and_customers_can_fetch_it(): void
    {
        Storage::fake('public');

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin.qr@campus.edu.ph',
            'password' => bcrypt('password123'),
            'role' => 'admin',
            'is_active' => true,
        ]);
        $customer = User::create([
            'name' => 'Customer User',
            'email' => 'customer.qr@campus.edu.ph',
            'password' => bcrypt('password123'),
            'role' => 'customer',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/payment/gcash-qr')
            ->assertStatus(200)
            ->assertJsonPath('data.gcash_qr_url', null);

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $customerToken = $customer->createToken('auth_token')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$customerToken}")
            ->post('/api/v1/admin/payment/gcash-qr', [
                'qr_image' => UploadedFile::fake()->createWithContent('gcash-qr.png', $tinyPng),
            ])
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();
        $adminToken = $admin->createToken('auth_token')->plainTextToken;
        $uploadRes = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->post('/api/v1/admin/payment/gcash-qr', [
                'qr_image' => UploadedFile::fake()->createWithContent('gcash-qr.png', $tinyPng),
            ]);

        $uploadRes->assertStatus(200)->assertJsonPath('success', true);
        $qrUrl = $uploadRes->json('data.gcash_qr_url');
        $this->assertNotEmpty($qrUrl);

        $this->getJson('/api/v1/payment/gcash-qr')
            ->assertStatus(200)
            ->assertJsonPath('data.gcash_qr_url', $qrUrl);
    }
}
