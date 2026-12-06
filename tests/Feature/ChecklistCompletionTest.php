<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChecklistCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected User $staffUser;

    protected User $customerUser;

    protected Category $category;

    protected MenuItem $menuItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::create([
            'name' => 'Admin Manager',
            'email' => 'admin.check@test.local',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->staffUser = User::create([
            'name' => 'Staff Cashier',
            'email' => 'staff.check@test.local',
            'password' => bcrypt('secret123'),
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->customerUser = User::create([
            'name' => 'Customer Maria',
            'email' => 'maria@test.local',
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
            'name' => 'Beef Tapa Bowl',
            'description' => 'Savory beef tapa',
            'price' => 120.00,
            'daily_stock_limit' => 30,
            'current_stock' => 30,
            'is_sold_out' => false,
            'is_active' => true,
        ]);
    }

    public function test_user_can_update_profile_with_phone_number(): void
    {
        $res = $this->actingAs($this->customerUser)->patchJson('/api/v1/profile', [
            'name' => 'Maria Clara',
            'phone_number' => '0917-555-0199',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.user.name', 'Maria Clara')
            ->assertJsonPath('data.user.phone_number', '0917-555-0199');

        $this->assertDatabaseHas('users', [
            'id' => $this->customerUser->id,
            'name' => 'Maria Clara',
            'phone_number' => '0917-555-0199',
        ]);
    }

    public function test_admin_can_crud_categories_and_cannot_delete_category_with_items(): void
    {
        $this->actingAs($this->staffUser)
            ->getJson('/api/v1/admin/categories')
            ->assertStatus(403);

        $createRes = $this->actingAs($this->adminUser)->postJson('/api/v1/admin/categories', [
            'name' => 'Cold Beverages',
            'display_order' => 4,
            'is_active' => true,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.name', 'Cold Beverages')
            ->assertJsonPath('data.slug', 'cold-beverages');

        $createdId = $createRes->json('data.id');

        $this->actingAs($this->adminUser)->getJson('/api/v1/admin/categories')
            ->assertStatus(200)
            ->assertJsonFragment(['name' => 'Meals', 'menu_items_count' => 1])
            ->assertJsonFragment(['name' => 'Cold Beverages', 'menu_items_count' => 0]);

        $this->actingAs($this->adminUser)->putJson("/api/v1/admin/categories/{$createdId}", [
            'name' => 'Drinks & Smoothies',
            'display_order' => 2,
            'is_active' => false,
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Drinks & Smoothies')
            ->assertJsonPath('data.is_active', false);

        // Blocking deletion when menu items exist
        $this->actingAs($this->adminUser)
            ->deleteJson("/api/v1/admin/categories/{$this->category->id}")
            ->assertStatus(409);

        // Succeeds when empty
        $this->actingAs($this->adminUser)
            ->deleteJson("/api/v1/admin/categories/{$createdId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('categories', ['id' => $createdId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'create_category']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'update_category']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'delete_category']);
    }

    public function test_admin_can_edit_staff_account_and_reset_password_revoking_tokens(): void
    {
        $this->staffUser->createToken('staff-session');
        $this->assertSame(1, $this->staffUser->tokens()->count());

        $res = $this->actingAs($this->adminUser)->putJson("/api/v1/admin/staff/{$this->staffUser->id}", [
            'name' => 'Staff Updated',
            'email' => 'staff.updated@test.local',
            'phone_number' => '09998887777',
            'password' => 'NewPass123!',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('data.name', 'Staff Updated')
            ->assertJsonPath('data.email', 'staff.updated@test.local')
            ->assertJsonPath('data.phone_number', '09998887777');

        $this->staffUser->refresh();
        $this->assertTrue(Hash::check('NewPass123!', $this->staffUser->password));
        $this->assertSame(0, $this->staffUser->tokens()->count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'reset_staff_password',
            'entity_id' => (string) $this->staffUser->id,
        ]);

        // Cannot edit customer via staff endpoint
        $this->actingAs($this->adminUser)
            ->putJson("/api/v1/admin/staff/{$this->customerUser->id}", [
                'name' => 'Hack',
                'email' => 'hack@test.local',
            ])
            ->assertStatus(404);
    }

    public function test_sales_report_supports_custom_date_range_and_all_selling_items(): void
    {
        $items = [$this->menuItem];
        for ($i = 2; $i <= 7; $i++) {
            $items[] = MenuItem::create([
                'category_id' => $this->category->id,
                'name' => "Combo Meal {$i}",
                'price' => 50.00 + $i,
                'daily_stock_limit' => 20,
                'current_stock' => 20,
                'is_active' => true,
            ]);
        }

        // Order inside custom range (2026-03-10)
        $inRangeOrder = Order::create([
            'user_id' => $this->customerUser->id,
            'customer_name' => $this->customerUser->name,
            'daily_queue_number' => 101,
            'order_date' => '2026-03-10',
            'status' => 'completed',
            'subtotal' => 500.00,
            'total_amount' => 500.00,
        ]);

        foreach ($items as $idx => $item) {
            OrderItem::create([
                'order_id' => $inRangeOrder->id,
                'menu_item_id' => $item->id,
                'item_name' => $item->name,
                'quantity' => 7 - $idx,
                'unit_price' => $item->price,
                'subtotal' => (7 - $idx) * $item->price,
            ]);
        }

        PaymentRecord::create([
            'order_id' => $inRangeOrder->id,
            'method' => 'gcash',
            'amount' => 500.00,
            'status' => 'verified',
            'reference_number' => 'GC-991122',
        ]);

        // Order outside custom range (2026-02-01)
        $outRangeOrder = Order::create([
            'user_id' => $this->customerUser->id,
            'customer_name' => $this->customerUser->name,
            'daily_queue_number' => 99,
            'order_date' => '2026-02-01',
            'status' => 'completed',
            'subtotal' => 999.00,
            'total_amount' => 999.00,
        ]);

        OrderItem::create([
            'order_id' => $outRangeOrder->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => $this->menuItem->name,
            'quantity' => 5,
            'unit_price' => 120.00,
            'subtotal' => 600.00,
        ]);

        $res = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/reports/sales?period=custom&start_date=2026-03-01&end_date=2026-03-15');

        $res->assertStatus(200)
            ->assertJsonPath('data.period', 'custom')
            ->assertJsonPath('data.metrics.total_revenue', 500)
            ->assertJsonPath('data.metrics.total_orders_completed', 1)
            ->assertJsonCount(5, 'data.top_selling_items')
            ->assertJsonCount(7, 'data.all_selling_items');
    }

    public function test_admin_transactions_and_audit_logs_endpoints_support_filtering_and_checkout_audit(): void
    {
        // Place order via checkout endpoint -> should write place_order AuditLog
        $checkoutRes = $this->actingAs($this->customerUser)->postJson('/api/v1/orders/checkout', [
            'customer_name' => $this->customerUser->name,
            'payment_method' => 'counter_cash',
            'items' => [
                ['menu_item_id' => $this->menuItem->id, 'quantity' => 2],
            ],
        ]);

        $checkoutRes->assertStatus(201);
        $orderId = $checkoutRes->json('data.order.id');
        $orderUuid = $checkoutRes->json('data.order_uuid');

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'place_order',
            'entity_type' => 'orders',
            'entity_id' => (string) $orderId,
        ]);

        // Verify counter cash payment + advance status -> should write verify_payment and update_order_status
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->staffUser)->postJson("/api/v1/staff/orders/{$orderId}/verify-payment", [
            'action' => 'verify',
            'cash_received' => 300,
        ])->assertStatus(200);

        $this->actingAs($this->staffUser)->patchJson("/api/v1/staff/orders/{$orderId}/status", [
            'status' => 'ready',
        ])->assertStatus(200);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'verify_payment',
            'entity_id' => (string) $orderId,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'update_order_status',
            'entity_id' => (string) $orderId,
        ]);

        // Add another GCash order for search/filter check
        $gcashOrder = Order::create([
            'user_id' => null,
            'customer_name' => 'Walk-in Pedro',
            'daily_queue_number' => 222,
            'order_date' => Carbon::today()->toDateString(),
            'status' => 'completed',
            'subtotal' => 120.00,
            'total_amount' => 120.00,
        ]);

        OrderItem::create([
            'order_id' => $gcashOrder->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => $this->menuItem->name,
            'quantity' => 1,
            'unit_price' => 120.00,
            'subtotal' => 120.00,
        ]);

        PaymentRecord::create([
            'order_id' => $gcashOrder->id,
            'method' => 'gcash',
            'amount' => 120.00,
            'status' => 'verified',
            'reference_number' => 'GCASH778899',
            'verified_by_user_id' => $this->staffUser->id,
            'verified_at' => now(),
        ]);

        // Query /admin/transactions filtered by GCash ref search
        $this->app['auth']->forgetGuards();
        $txRes = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/transactions?search=GCASH778899&payment_method=gcash');

        $txRes->assertStatus(200)
            ->assertJsonCount(1, 'data.transactions')
            ->assertJsonPath('data.transactions.0.queue_number', '#222')
            ->assertJsonPath('data.transactions.0.reference_number', 'GCASH778899')
            ->assertJsonPath('data.transactions.0.verified_by', $this->staffUser->name);

        // Query /admin/transactions by order UUID for counter cash order
        $cashTxRes = $this->actingAs($this->adminUser)
            ->getJson("/api/v1/admin/transactions?search={$orderUuid}");

        $cashTxRes->assertStatus(200)
            ->assertJsonCount(1, 'data.transactions')
            ->assertJsonPath('data.transactions.0.cash_received', 300)
            ->assertJsonPath('data.transactions.0.change_amount', 60);

        // Query /admin/audit-logs filtered by action
        $auditRes = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/audit-logs?action=verify_payment');

        $auditRes->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, AuditLog::where('action', 'verify_payment')->count());
        $this->assertNotEmpty($auditRes->json('data.logs'));
    }

    public function test_preferences_and_notifications_respect_toggles_across_all_roles(): void
    {
        // All roles can save preferences
        foreach ([$this->customerUser, $this->staffUser, $this->adminUser] as $account) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($account)->patchJson('/api/v1/profile/preferences', [
                'notify_order_updates' => true,
                'notify_promotions' => true,
                'dark_mode' => true,
            ])->assertStatus(200)
                ->assertJsonPath('data.preferences.dark_mode', true);
        }

        // Create a customer order and an admin announcement
        Order::create([
            'user_id' => $this->customerUser->id,
            'customer_name' => $this->customerUser->name,
            'daily_queue_number' => 7,
            'order_date' => Carbon::today()->toDateString(),
            'status' => 'ready',
            'subtotal' => 120.00,
            'total_amount' => 120.00,
        ]);

        $this->app['auth']->forgetGuards();
        $annRes = $this->actingAs($this->adminUser)->postJson('/api/v1/admin/announcements', [
            'title' => 'Snack Discount Promo',
            'message' => '20% off Turon today!',
            'type' => 'promotion',
            'is_active' => true,
        ])->assertStatus(201);

        $annId = $annRes->json('data.id');

        // Customer receives both order updates and promotions
        $this->app['auth']->forgetGuards();
        $notifRes = $this->actingAs($this->customerUser)->getJson('/api/v1/notifications');
        $notifRes->assertStatus(200);
        $items = collect($notifRes->json('data.notifications'));
        $this->assertTrue($items->contains(fn ($n) => $n['category'] === 'order_update'));
        $this->assertTrue($items->contains(fn ($n) => $n['title'] === 'Snack Discount Promo'));

        // Mark first notification read
        $firstKey = $items->first()['key'];
        $this->actingAs($this->customerUser)->postJson('/api/v1/notifications/read', [
            'key' => $firstKey,
        ])->assertStatus(200);

        // Turn OFF promotions -> only order updates remain
        $this->actingAs($this->customerUser)->patchJson('/api/v1/profile/preferences', [
            'notify_promotions' => false,
        ])->assertStatus(200);

        $afterMutePromo = collect($this->actingAs($this->customerUser)->getJson('/api/v1/notifications')->json('data.notifications'));
        $this->assertFalse($afterMutePromo->contains(fn ($n) => $n['category'] === 'promotion'));
        $this->assertTrue($afterMutePromo->contains(fn ($n) => $n['category'] === 'order_update'));

        // Turn OFF order updates -> empty notifications
        $this->actingAs($this->customerUser)->patchJson('/api/v1/profile/preferences', [
            'notify_order_updates' => false,
        ])->assertStatus(200);

        $this->actingAs($this->customerUser)->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.notifications');

        // Staff notifications endpoint works
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->staffUser)->getJson('/api/v1/notifications')->assertStatus(200);

        // Admin can delete announcement
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->adminUser)->deleteJson("/api/v1/admin/announcements/{$annId}")->assertStatus(200);
    }

    public function test_support_tickets_and_all_audit_review_order_filters(): void
    {
        // Customer submits support ticket
        $ticketRes = $this->actingAs($this->customerUser)->postJson('/api/v1/support/tickets', [
            'category' => 'payment',
            'subject' => 'GCash Ref inquiry',
            'message' => 'Can you confirm my payment reference?',
        ]);
        $ticketRes->assertStatus(201);
        $ticketId = $ticketRes->json('data.id');

        $this->actingAs($this->customerUser)->getJson('/api/v1/support/tickets')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.tickets');

        // Admin filters and replies to ticket
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->adminUser)->getJson('/api/v1/admin/support/tickets?status=open&search=gcash')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.tickets');

        $this->actingAs($this->adminUser)->patchJson("/api/v1/admin/support/tickets/{$ticketId}", [
            'status' => 'resolved',
            'admin_reply' => 'Verified and approved!',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'resolved');

        // Audit logs filter by details JSON text + role + date range
        $today = Carbon::today()->toDateString();
        $this->actingAs($this->adminUser)
            ->getJson("/api/v1/admin/audit-logs?role=admin&search=verified%20and%20approved&start_date={$today}&end_date={$today}")
            ->assertStatus(200);

        $this->actingAs($this->adminUser)
            ->getJson("/api/v1/admin/audit-logs?role=customer&action=create_support_ticket&search=payment&start_date={$today}&end_date={$today}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.logs');

        // Customer order history + Admin reviews filters
        $completedOrder = Order::create([
            'user_id' => $this->customerUser->id,
            'customer_name' => $this->customerUser->name,
            'daily_queue_number' => 15,
            'order_date' => $today,
            'status' => 'completed',
            'subtotal' => 120.00,
            'total_amount' => 120.00,
        ]);
        OrderItem::create([
            'order_id' => $completedOrder->id,
            'menu_item_id' => $this->menuItem->id,
            'item_name' => 'Beef Tapa Bowl',
            'quantity' => 1,
            'unit_price' => 120.00,
            'subtotal' => 120.00,
        ]);
        Feedback::create([
            'order_id' => $completedOrder->id,
            'user_id' => $this->customerUser->id,
            'rating' => 5,
            'comments' => 'Super delicious tapa!',
        ]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->customerUser)
            ->getJson('/api/v1/customer/orders?status=completed&search=tapa')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.orders');

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->adminUser)
            ->getJson('/api/v1/admin/feedback?rating=5&search=delicious')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.comments');

        $this->getJson('/api/v1/feedback/summary?rating=5')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.comments')
            ->assertJsonPath('data.rating_breakdown.5', 1);

        $this->getJson('/api/v1/feedback/summary?rating=1')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.comments')
            ->assertJsonPath('data.rating_breakdown.5', 1);
    }
}
