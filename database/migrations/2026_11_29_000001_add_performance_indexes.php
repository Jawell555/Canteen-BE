<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add composite indexes matching hot query filters and sort orders.
     */
    public function up(): void
    {
        if (Schema::hasTable('stock_holds')) {
            Schema::table('stock_holds', function (Blueprint $table) {
                $table->index(['status', 'expires_at'], 'stock_holds_status_expires_at_idx');
                $table->index(['order_id', 'status'], 'stock_holds_order_id_status_idx');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->index(['order_date', 'daily_queue_number'], 'orders_date_queue_idx');
                $table->index(['user_id', 'id'], 'orders_user_id_id_idx');
                $table->index(['status', 'order_date'], 'orders_status_date_idx');
            });
        }

        if (Schema::hasTable('payment_records')) {
            Schema::table('payment_records', function (Blueprint $table) {
                $table->index(['order_id', 'method'], 'payment_records_order_method_idx');
            });
        }

        if (Schema::hasTable('cart_items')) {
            Schema::table('cart_items', function (Blueprint $table) {
                $table->index(['user_id', 'menu_item_id'], 'cart_items_user_menu_idx');
            });
        }

        if (Schema::hasTable('menu_items')) {
            Schema::table('menu_items', function (Blueprint $table) {
                $table->index(['is_active', 'is_sold_out', 'current_stock'], 'menu_items_available_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('menu_items')) {
            Schema::table('menu_items', function (Blueprint $table) {
                $table->dropIndex('menu_items_available_idx');
            });
        }

        if (Schema::hasTable('cart_items')) {
            Schema::table('cart_items', function (Blueprint $table) {
                $table->dropIndex('cart_items_user_menu_idx');
            });
        }

        if (Schema::hasTable('payment_records')) {
            Schema::table('payment_records', function (Blueprint $table) {
                $table->dropIndex('payment_records_order_method_idx');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex('orders_status_date_idx');
                $table->dropIndex('orders_user_id_id_idx');
                $table->dropIndex('orders_date_queue_idx');
            });
        }

        if (Schema::hasTable('stock_holds')) {
            Schema::table('stock_holds', function (Blueprint $table) {
                $table->dropIndex('stock_holds_order_id_status_idx');
                $table->dropIndex('stock_holds_status_expires_at_idx');
            });
        }
    }
};
