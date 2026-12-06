<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentRecord;
use App\Models\StockHold;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class StaffAndAdminTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected User $staffUser;

    protected User $customerUser;

    protected MenuItem $menuItem;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::create([
            'name' => 'Admin Boss',
            'email' => 'admin@test.local',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->staffUser = User::create([
            'name' => 'Staff Cook',
            'email' => 'staff@test.local',
            'password' => bcrypt('secret123'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->customerUser = User::create([
            'name' => 'Student Juan',
            'email' => 'student@test.local',
            'password' => bcrypt('secret123'),
            'role' => 'customer',
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'name' => 'Meals',
            'slug' => 'meals',
            'display_order' => 1,
            'is_active' => true,
        ]);

        $this->menuItem = MenuItem::create([
            'category_id' => $this->category->id,
            'name' => 'Chicken Adobo with Rice',
            'description' => 'Classic savory chicken',
            'price' => 85.00,
            'daily_stock_limit' => 20,
            'current_stock' => 15,
            'is_sold_out' => false,
        ]);
    }

    public function test_unauthenticated_user_cannot_access_staff_or_admin_routes(): void
    {
        $this->getJson('/api/v1/staff/orders')->assertStatus(401);
        $this->getJson('/api/v1/admin/menu')->assertStatus(401);
    }

    public function test_customer_cannot_access_staff_or_admin_routes(): void
    {
        $this->actingAs($this->customerUser)
            ->getJson('/api/v1/staff/orders')
            ->assertStatus(403);

        $this->actingAs($this->customerUser)
            ->getJson('/api/v1/admin/menu')
            ->assertStatus(403);
    }

    public function test_staff_cannot_access_admin_routes(): void
    {
        $this->actingAs($this->staffUser)
            ->getJson('/api/v1/admin/menu')
            ->assertStatus(403);

        $this->actingAs($this->staffUser)
            ->getJson('/api/v1/admin/staff')
            ->assertStatus(403);
    }

    public function test_staff_can_view_orders_queue(): void
    {
        $order = Order::create([
            'daily_queue_number' => 1,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Maria Santos',
            'customer_phone' => '09123456789',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => $this->menuItem->name,
            'quantity' => 1,
            'unit_price' => 85.00,
            'subtotal' => 85.00,
        ]);

        PaymentRecord::create([
            'order_id' => $order->id,
            'method' => 'gcash',
            'amount' => 85.00,
            'status' => 'unverified',
            'reference_number' => '123456789012',
        ]);

        $response = $this->actingAs($this->staffUser)
            ->getJson('/api/v1/staff/orders');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.orders');
    }

    public function test_staff_can_update_order_status_progression(): void
    {
        $order = Order::create([
            'daily_queue_number' => 2,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Pedro Penduko',
            'customer_phone' => '09123456789',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);

        // Advance to preparing
        $response = $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/orders/{$order->uuid}/status", [
                'status' => 'preparing',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'preparing');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'preparing',
        ]);

        // Advance to ready
        $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/orders/{$order->uuid}/status", [
                'status' => 'ready',
            ])->assertStatus(200);

        // Advance to completed
        $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/orders/{$order->uuid}/status", [
                'status' => 'completed',
            ])->assertStatus(200);

        $this->assertNotNull($order->fresh()->completed_at);
    }

    public function test_staff_can_verify_payment_and_commit_stock(): void
    {
        $order = Order::create([
            'daily_queue_number' => 3,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Ana Reyes',
            'customer_phone' => '09123456789',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);

        $payment = PaymentRecord::create([
            'order_id' => $order->id,
            'method' => 'gcash',
            'amount' => 85.00,
            'status' => 'unverified',
            'reference_number' => '987654321098',
        ]);

        StockHold::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 1,
            'status' => 'active',
            'expires_at' => now()->addMinutes(10),
        ]);

        $response = $this->actingAs($this->staffUser)
            ->postJson("/api/v1/staff/orders/{$order->uuid}/verify-payment", [
                'action' => 'verify',
            ]);

        $response->assertStatus(200);

        $this->assertEquals('verified', $payment->fresh()->status);
        $this->assertEquals('preparing', $order->fresh()->status);
        $this->assertDatabaseHas('stock_holds', [
            'order_id' => $order->id,
            'status' => 'committed',
        ]);
    }

    public function test_staff_can_cancel_order_and_release_stock(): void
    {
        $initialStock = $this->menuItem->current_stock;

        $order = Order::create([
            'daily_queue_number' => 4,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Mark Cruz',
            'customer_phone' => '09123456789',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);

        StockHold::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 2,
            'status' => 'active',
            'expires_at' => now()->addMinutes(10),
        ]);

        $response = $this->actingAs($this->staffUser)
            ->postJson("/api/v1/staff/orders/{$order->uuid}/cancel", [
                'reason' => 'Customer requested cancellation at counter',
            ]);

        $response->assertStatus(200);

        $this->assertEquals('cancelled', $order->fresh()->status);
        $this->assertEquals('Customer requested cancellation at counter', $order->fresh()->cancellation_reason);
        $this->assertEquals($initialStock + 2, $this->menuItem->fresh()->current_stock);
    }

    public function test_staff_cancel_preparing_order_restores_committed_stock(): void
    {
        $initialStock = $this->menuItem->current_stock;

        $order = Order::create([
            'daily_queue_number' => 5,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Elena Gomez',
            'customer_phone' => '09123456789',
            'status' => 'preparing',
            'subtotal' => 170.00,
            'total_amount' => 170.00,
        ]);

        StockHold::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 2,
            'status' => 'committed',
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->actingAs($this->staffUser)
            ->postJson("/api/v1/staff/orders/{$order->uuid}/cancel", [
                'reason' => 'Kitchen ran out of ingredients',
            ])
            ->assertStatus(200);

        $this->assertEquals('cancelled', $order->fresh()->status);
        $this->assertEquals($initialStock + 2, $this->menuItem->fresh()->current_stock);
        $this->assertDatabaseHas('stock_holds', [
            'order_id' => $order->id,
            'status' => 'released',
        ]);
    }

    public function test_staff_can_edit_order_items_and_adjust_stock(): void
    {
        $secondItem = MenuItem::create([
            'category_id' => $this->category->id,
            'name' => 'Iced Calamansi Juice',
            'description' => 'Fresh calamansi juice',
            'price' => 30.00,
            'daily_stock_limit' => 20,
            'current_stock' => 10,
            'is_sold_out' => false,
        ]);

        $order = Order::create([
            'daily_queue_number' => 6,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Carlo Mendoza',
            'customer_phone' => '09123456789',
            'status' => 'pending',
            'subtotal' => 170.00,
            'total_amount' => 170.00,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => $this->menuItem->name,
            'quantity' => 2,
            'unit_price' => 85.00,
            'subtotal' => 170.00,
        ]);

        PaymentRecord::create([
            'order_id' => $order->id,
            'method' => 'counter_cash',
            'amount' => 170.00,
            'status' => 'unverified',
        ]);

        StockHold::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 2,
            'status' => 'active',
            'expires_at' => now()->addMinutes(10),
        ]);

        $initialAdoboStock = $this->menuItem->current_stock;

        $response = $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/orders/{$order->uuid}/items", [
                'items' => [
                    [
                        'menu_item_id' => $this->menuItem->id,
                        'quantity' => 1,
                        'custom_notes' => 'Less rice',
                    ],
                    [
                        'menu_item_id' => $secondItem->id,
                        'quantity' => 2,
                        'custom_notes' => '',
                    ],
                ],
                'reason' => 'Customer swapped 1 adobo for 2 juices',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.order.total_amount', 145);

        $this->assertEquals(145.00, (float) $order->fresh()->total_amount);
        $this->assertEquals($initialAdoboStock + 1, $this->menuItem->fresh()->current_stock);
        $this->assertEquals(8, $secondItem->fresh()->current_stock);
    }

    public function test_staff_can_toggle_menu_sold_out(): void
    {
        $this->assertFalse((bool) $this->menuItem->is_sold_out);

        $response = $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/menu/{$this->menuItem->id}/toggle-sold-out", [
                'is_sold_out' => true,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.is_sold_out', true);

        $this->assertTrue((bool) $this->menuItem->fresh()->is_sold_out);
    }

    public function test_admin_can_crud_menu_items(): void
    {
        // 1. List menu items
        $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/menu')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // 2. Create menu item
        $createResponse = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/admin/menu', [
                'name' => 'Crispy Sisig with Egg',
                'category' => 'Meals',
                'price' => 110.00,
                'daily_stock_limit' => 30,
                'description' => 'Sizzling pork sisig',
            ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('data.name', 'Crispy Sisig with Egg');

        $itemId = $createResponse->json('data.id');

        // 3. Update menu item
        $this->actingAs($this->adminUser)
            ->putJson("/api/v1/admin/menu/{$itemId}", [
                'name' => 'Crispy Sisig with Egg (Special)',
                'price' => 120.00,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.price', '120.00');

        // 4. Delete menu item
        $this->actingAs($this->adminUser)
            ->deleteJson("/api/v1/admin/menu/{$itemId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('menu_items', ['id' => $itemId]);
    }

    public function test_admin_can_manage_staff_accounts(): void
    {
        // 1. List staff (only role = 'staff'; admin and customer accounts excluded)
        $listResponse = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/staff')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.staff')
            ->assertJsonPath('data.staff.0.id', $this->staffUser->id)
            ->assertJsonPath('data.staff.0.role', 'staff');

        $returnedIds = collect($listResponse->json('data.staff'))->pluck('id')->all();
        $this->assertNotContains($this->adminUser->id, $returnedIds);
        $this->assertNotContains($this->customerUser->id, $returnedIds);

        // 2. Create staff
        $createResponse = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/admin/staff', [
                'name' => 'Kitchen Assistant Dan',
                'email' => 'dan.kitchen@test.local',
                'password' => 'secret123',
                'role' => 'staff',
            ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('data.name', 'Kitchen Assistant Dan');

        $staffId = $createResponse->json('data.id');

        // 3. Toggle active
        $this->actingAs($this->adminUser)
            ->patchJson("/api/v1/admin/staff/{$staffId}/toggle-active")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
    }

    public function test_admin_can_view_sales_report_and_audit_logs(): void
    {
        // Seed a completed order
        $order = Order::create([
            'daily_queue_number' => 5,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Sarah Geronimo',
            'customer_phone' => '09123456789',
            'status' => 'completed',
            'subtotal' => 170.00,
            'total_amount' => 170.00,
            'completed_at' => now(),
        ]);

        PaymentRecord::create([
            'order_id' => $order->id,
            'method' => 'counter_cash',
            'amount' => 170.00,
            'status' => 'verified',
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => $this->menuItem->name,
            'quantity' => 2,
            'unit_price' => 85.00,
            'subtotal' => 170.00,
        ]);

        // Sales report
        $reportResponse = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/reports/sales?period=daily');

        $reportResponse->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.metrics.total_orders_completed', 1)
            ->assertJsonPath('data.metrics.total_revenue', 170);

        // Audit logs
        $logsResponse = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/audit-logs');

        $logsResponse->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_admin_can_toggle_menu_active_upload_photo_and_track_ordered_count(): void
    {
        $order = Order::create([
            'daily_queue_number' => 9,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Order Counter Test',
            'status' => 'preparing',
            'subtotal' => 255.00,
            'total_amount' => 255.00,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => $this->menuItem->name,
            'quantity' => 3,
            'unit_price' => 85.00,
            'subtotal' => 255.00,
        ]);

        // Admin index reflects today's ordered_count
        $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/menu')
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.ordered_count', 3)
            ->assertJsonPath('data.items.0.is_active', true);

        // Admin deactivates meal for today's menu -> hidden from public catalog
        $this->actingAs($this->adminUser)
            ->patchJson("/api/v1/admin/menu/{$this->menuItem->id}/toggle-active")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);

        $this->getJson('/api/v1/menu/items')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.items');

        // Admin reactivates meal
        $this->actingAs($this->adminUser)
            ->patchJson("/api/v1/admin/menu/{$this->menuItem->id}/toggle-active")
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', true);

        $this->getJson('/api/v1/menu/items')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items');

        // H-02: Sold-out items remain visible in catalog with is_sold_out=true so filters & Staff Switchboard work
        $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/menu/{$this->menuItem->id}/toggle-sold-out", [
                'is_sold_out' => true,
            ])
            ->assertStatus(200);

        $this->getJson('/api/v1/menu/items')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.is_sold_out', true);

        // Marking available restores item to available state in customer catalog
        $this->actingAs($this->staffUser)
            ->patchJson("/api/v1/staff/menu/{$this->menuItem->id}/toggle-sold-out", [
                'is_sold_out' => false,
            ])
            ->assertStatus(200);

        $this->getJson('/api/v1/menu/items')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.is_sold_out', false);

        // Admin creates item with Cloudinary photo upload and quantity field
        $pngBinary = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        );
        $file = UploadedFile::fake()->createWithContent('caldereta.png', $pngBinary);
        $expectedCloudUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/menu-items/caldereta.png';

        $cloudinaryMock = Mockery::mock(CloudinaryService::class);
        $cloudinaryMock->shouldReceive('uploadMenuImage')
            ->once()
            ->with(Mockery::type(UploadedFile::class))
            ->andReturn([
                'url' => $expectedCloudUrl,
                'public_id' => 'canteena/menu-items/caldereta',
            ]);
        $this->app->instance(CloudinaryService::class, $cloudinaryMock);

        $uploadRes = $this->actingAs($this->adminUser)
            ->post('/api/v1/admin/menu', [
                'name' => 'Beef Caldereta',
                'category' => 'Meals',
                'price' => 115,
                'quantity' => 25,
                'image' => $file,
            ], ['Accept' => 'application/json']);

        $uploadRes->assertStatus(201)
            ->assertJsonPath('data.current_stock', 25)
            ->assertJsonPath('data.quantity', 25)
            ->assertJsonPath('data.image_url', $expectedCloudUrl);

        $this->assertDatabaseHas('menu_items', [
            'name' => 'Beef Caldereta',
            'image_url' => $expectedCloudUrl,
            'image_public_id' => 'canteena/menu-items/caldereta',
        ]);

        // Active items persist across calendar days unless manually deactivated by admin
        Carbon::setTestNow(now()->addDay());
        try {
            $nextDayRes = $this->actingAs($this->adminUser)->getJson('/api/v1/admin/menu');
            $nextDayRes->assertStatus(200)
                ->assertJsonPath('data.items.0.is_active', true)
                ->assertJsonPath('data.items.1.is_active', true);

            $this->getJson('/api/v1/menu/items')
                ->assertStatus(200)
                ->assertJsonCount(2, 'data.items');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_admin_can_update_daily_stock_limit_and_reset_active_items(): void
    {
        // Admin updates daily_stock_limit independently from current_stock
        $updateRes = $this->actingAs($this->adminUser)
            ->postJson("/api/v1/admin/menu/{$this->menuItem->id}", [
                'quantity' => 5,
                'daily_stock_limit' => 40,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.current_stock', 5)
            ->assertJsonPath('data.daily_stock_limit', 40);

        // Mark item sold out during the day
        $this->menuItem->update([
            'current_stock' => 0,
            'is_sold_out' => true,
        ]);

        // Create an inactive item that should not be reset
        $inactiveItem = MenuItem::create([
            'category_id' => $this->menuItem->category_id,
            'name' => 'Inactive Special',
            'price' => 95.00,
            'daily_stock_limit' => 20,
            'current_stock' => 0,
            'is_sold_out' => true,
            'is_active' => false,
            'active_date' => null,
        ]);

        // Reset Today's Stock restores active items to daily_stock_limit
        $resetRes = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/admin/menu/reset-daily-stock');

        $resetRes->assertStatus(200)
            ->assertJsonPath('data.updated_count', 1);

        $this->assertEquals(40, $this->menuItem->fresh()->current_stock);
        $this->assertFalse($this->menuItem->fresh()->is_sold_out);
        $this->assertEquals(0, $inactiveItem->fresh()->current_stock);
        $this->assertTrue($inactiveItem->fresh()->is_sold_out);
    }

    public function test_hybrid_expired_hold_grace_window_for_cash_vs_gcash_orders(): void
    {
        $startingStock = $this->menuItem->current_stock;

        // 1. Cash order expired 2 min ago (within 5-min grace window) -> stays pending & flagged expired
        $cashGraceOrder = Order::create([
            'daily_queue_number' => 10,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Grace Cash',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);
        PaymentRecord::create([
            'order_id' => $cashGraceOrder->id,
            'method' => 'counter_cash',
            'amount' => 85.00,
            'status' => 'unverified',
        ]);
        StockHold::create([
            'order_id' => $cashGraceOrder->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 2,
            'status' => 'active',
            'expires_at' => now()->subMinutes(2),
        ]);

        // 2. Cash order expired 8 min ago (past 5-min grace window) -> auto-cancelled & stock restored
        $cashExpiredOrder = Order::create([
            'daily_queue_number' => 11,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Past Grace Cash',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);
        PaymentRecord::create([
            'order_id' => $cashExpiredOrder->id,
            'method' => 'counter_cash',
            'amount' => 85.00,
            'status' => 'unverified',
        ]);
        StockHold::create([
            'order_id' => $cashExpiredOrder->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 3,
            'status' => 'active',
            'expires_at' => now()->subMinutes(8),
        ]);

        // 3. GCash order expired 20 min ago -> NOT auto-cancelled, stays pending & flagged expired
        $gcashExpiredOrder = Order::create([
            'daily_queue_number' => 12,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Late GCash',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);
        PaymentRecord::create([
            'order_id' => $gcashExpiredOrder->id,
            'method' => 'gcash',
            'amount' => 85.00,
            'status' => 'unverified',
            'reference_number' => '123456789012',
        ]);
        StockHold::create([
            'order_id' => $gcashExpiredOrder->id,
            'menu_item_id' => $this->menuItem->id,
            'quantity' => 1,
            'status' => 'active',
            'expires_at' => now()->subMinutes(20),
        ]);

        $res = $this->actingAs($this->staffUser)->getJson('/api/v1/staff/orders');
        $res->assertStatus(200);

        $orders = collect($res->json('data.orders'));
        $this->assertEquals('cancelled', $cashExpiredOrder->fresh()->status);
        $this->assertEquals($startingStock + 3, $this->menuItem->fresh()->current_stock);

        $graceEntry = $orders->firstWhere('order_uuid', $cashGraceOrder->uuid);
        $this->assertEquals('pending', $graceEntry['status']);
        $this->assertTrue($graceEntry['is_hold_expired']);
        $this->assertSame(0, $graceEntry['hold_seconds_remaining']);

        $gcashEntry = $orders->firstWhere('order_uuid', $gcashExpiredOrder->uuid);
        $this->assertEquals('pending', $gcashEntry['status']);
        $this->assertTrue($gcashEntry['is_hold_expired']);
    }
}
