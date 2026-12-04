<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PaymentRecord;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $staff;

    protected User $customer;

    protected MenuItem $menuItem;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('feedback')) {
            Schema::create('feedback', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_id')->unique();
                $table->foreignId('user_id')->nullable();
                $table->smallInteger('rating');
                $table->text('comments')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        $this->admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin.sec@canteen.local',
            'password' => 'password123',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->staff = User::create([
            'name' => 'Staff User',
            'email' => 'staff.sec@canteen.local',
            'password' => 'password123',
            'role' => 'staff',
            'is_active' => true,
        ]);

        $this->customer = User::create([
            'name' => 'Maria Clara',
            'email' => 'maria.sec@canteen.local',
            'password' => 'password123',
            'role' => 'customer',
            'is_active' => true,
        ]);

        $cat = Category::create([
            'name' => 'Meals',
            'slug' => 'meals',
            'display_order' => 1,
            'is_active' => true,
        ]);

        $this->menuItem = MenuItem::create([
            'category_id' => $cat->id,
            'name' => 'Chicken Adobo',
            'price' => 85.00,
            'daily_stock_limit' => 10,
            'current_stock' => 0,
            'is_sold_out' => true,
            'is_active' => true,
        ]);
    }

    public function test_sold_out_items_remain_visible_in_menu_catalog(): void
    {
        $res = $this->getJson('/api/v1/menu/items');

        $res->assertStatus(200)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.is_sold_out', true);
    }

    public function test_proof_media_route_requires_authentication(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('proofs/sample.png', 'fake');

        $this->get('/api/v1/media/proofs/sample.png')->assertStatus(401);

        $staffToken = $this->staff->createToken('staff')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->get('/api/v1/media/proofs/sample.png')
            ->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_feedback_enforces_ownership_and_sanitizes_public_summary(): void
    {
        $order = Order::create([
            'daily_queue_number' => 1,
            'order_date' => now()->toDateString(),
            'user_id' => $this->customer->id,
            'customer_name' => 'Maria Clara',
            'status' => 'completed',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
            'completed_at' => now(),
        ]);

        // Unauthenticated attacker cannot spoof feedback
        $this->postJson('/api/v1/feedback', [
            'order_id' => $order->uuid,
            'rating' => 1,
            'comments' => 'Spoofed',
            'user_id' => $this->admin->id,
        ])->assertStatus(403);

        // Owning customer can submit feedback
        $token = $this->customer->createToken('cust')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/feedback', [
                'order_id' => $order->uuid,
                'rating' => 5,
                'comments' => 'Delicious!',
                'user_id' => $this->admin->id, // ignored
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.user_id', $this->customer->id);

        // Public summary omits order_id/order_uuid and masks full name
        $publicSummary = $this->getJson('/api/v1/feedback/summary');
        $publicSummary->assertStatus(200)
            ->assertJsonPath('data.comments.0.user_name', 'Maria C.')
            ->assertJsonMissingPath('data.comments.0.order_id')
            ->assertJsonMissingPath('data.comments.0.order_uuid');

        // Admin endpoint exposes full details
        $this->app['auth']->forgetGuards();
        $adminToken = $this->admin->createToken('adm')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->getJson('/api/v1/admin/feedback')
            ->assertStatus(200)
            ->assertJsonPath('data.comments.0.user_name', 'Maria Clara')
            ->assertJsonPath('data.comments.0.order_uuid', $order->uuid);
    }

    public function test_staff_cash_validation_and_strict_status_transitions(): void
    {
        $order = Order::create([
            'daily_queue_number' => 2,
            'order_date' => now()->toDateString(),
            'customer_name' => 'Walk-in Guest',
            'status' => 'pending',
            'subtotal' => 85.00,
            'total_amount' => 85.00,
        ]);

        PaymentRecord::create([
            'order_id' => $order->id,
            'method' => 'counter_cash',
            'amount' => 85.00,
            'status' => 'unverified',
        ]);

        // Cannot skip directly from pending -> completed
        $this->actingAs($this->staff)
            ->patchJson("/api/v1/staff/orders/{$order->uuid}/status", ['status' => 'completed'])
            ->assertStatus(409);

        // Cash received less than total is rejected
        $this->actingAs($this->staff)
            ->postJson("/api/v1/staff/orders/{$order->uuid}/verify-payment", [
                'action' => 'verify',
                'cash_received' => 50,
            ])
            ->assertStatus(422);

        // Valid cash received persists cash_received and change_amount
        $this->actingAs($this->staff)
            ->postJson("/api/v1/staff/orders/{$order->uuid}/verify-payment", [
                'action' => 'verify',
                'cash_received' => 100,
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('payment_records', [
            'order_id' => $order->id,
            'cash_received' => 100.00,
            'change_amount' => 15.00,
            'status' => 'verified',
        ]);

        // Double verification returns 409 Conflict
        $this->actingAs($this->staff)
            ->postJson("/api/v1/staff/orders/{$order->uuid}/verify-payment", [
                'action' => 'verify',
                'cash_received' => 100,
            ])
            ->assertStatus(409);
    }

    public function test_authenticated_user_can_change_password(): void
    {
        $token = $this->customer->createToken('cust')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/profile/change-password', [
                'current_password' => 'wrongpass',
                'password' => 'newpass123',
                'password_confirmation' => 'newpass123',
            ])
            ->assertStatus(422);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/profile/change-password', [
                'current_password' => 'password123',
                'password' => 'newpass123',
                'password_confirmation' => 'newpass123',
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }
}
