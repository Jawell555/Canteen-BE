<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (! Schema::hasColumn('users', 'notify_order_updates')) {
                    $table->boolean('notify_order_updates')->default(true);
                }
                if (! Schema::hasColumn('users', 'notify_promotions')) {
                    $table->boolean('notify_promotions')->default(true);
                }
                if (! Schema::hasColumn('users', 'dark_mode')) {
                    $table->boolean('dark_mode')->default(false);
                }
            });
        }

        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->text('message');
                $table->string('type')->default('announcement'); // announcement, promotion
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('announcements') && DB::table('announcements')->count() === 0) {
            $now = now();
            DB::table('announcements')->insert([
                [
                    'title' => 'Skip the Break-Time Line with Canteena',
                    'message' => 'Pre-order your lunch and snacks before break starts, pay via GCash or Counter Cash, and claim using your daily Queue Number.',
                    'type' => 'announcement',
                    'is_active' => true,
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'title' => 'Daily Fresh Meals & Snacks Available',
                    'message' => 'Check Today\'s Menu for freshly prepared Rice Meals, Snacks, and Cold Drinks — live stock updates automatically as orders arrive.',
                    'type' => 'promotion',
                    'is_active' => true,
                    'created_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        if (! Schema::hasTable('notification_reads')) {
            Schema::create('notification_reads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('notification_key', 120);
                $table->timestamp('read_at')->useCurrent();
                $table->unique(['user_id', 'notification_key']);
            });
        }

        if (! Schema::hasTable('support_tickets')) {
            Schema::create('support_tickets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('sender_name');
                $table->string('sender_email')->nullable();
                $table->string('sender_role')->default('customer');
                $table->string('category')->default('general'); // order_issue, payment, account, menu, general
                $table->string('subject');
                $table->text('message');
                $table->string('status')->default('open')->index(); // open, in_progress, resolved
                $table->text('admin_reply')->nullable();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('notification_reads');
        Schema::dropIfExists('announcements');

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                foreach (['notify_order_updates', 'notify_promotions', 'dark_mode'] as $col) {
                    if (Schema::hasColumn('users', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
