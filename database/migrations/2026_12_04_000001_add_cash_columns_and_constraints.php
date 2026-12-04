<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add cash_received / change_amount columns, feedback uniqueness, and PostgreSQL CHECK constraints.
     */
    public function up(): void
    {
        if (Schema::hasTable('payment_records')) {
            Schema::table('payment_records', function (Blueprint $table) {
                if (! Schema::hasColumn('payment_records', 'cash_received')) {
                    $table->decimal('cash_received', 10, 2)->nullable()->after('amount');
                }
                if (! Schema::hasColumn('payment_records', 'change_amount')) {
                    $table->decimal('change_amount', 10, 2)->nullable()->after('cash_received');
                }
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF to_regclass('public.menu_items') IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_menu_items_stock_nonneg') THEN
            ALTER TABLE menu_items ADD CONSTRAINT chk_menu_items_stock_nonneg CHECK (current_stock >= 0);
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_menu_items_price_nonneg') THEN
            ALTER TABLE menu_items ADD CONSTRAINT chk_menu_items_price_nonneg CHECK (price >= 0);
        END IF;
    END IF;

    IF to_regclass('public.order_items') IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_order_items_qty_pos') THEN
            ALTER TABLE order_items ADD CONSTRAINT chk_order_items_qty_pos CHECK (quantity >= 1);
        END IF;
    END IF;

    IF to_regclass('public.cart_items') IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_cart_items_qty_pos') THEN
            ALTER TABLE cart_items ADD CONSTRAINT chk_cart_items_qty_pos CHECK (quantity >= 1);
        END IF;
    END IF;

    IF to_regclass('public.feedback') IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_feedback_rating_range') THEN
            ALTER TABLE feedback ADD CONSTRAINT chk_feedback_rating_range CHECK (rating BETWEEN 1 AND 5);
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM pg_indexes
            WHERE schemaname = 'public' AND tablename = 'feedback' AND indexdef ILIKE '%UNIQUE%(order_id)%'
        ) AND NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'uq_feedback_order_id') THEN
            ALTER TABLE feedback ADD CONSTRAINT uq_feedback_order_id UNIQUE (order_id);
        END IF;
    END IF;

    IF to_regclass('public.payment_records') IS NOT NULL THEN
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_payment_cash_received_gte_amount') THEN
            ALTER TABLE payment_records ADD CONSTRAINT chk_payment_cash_received_gte_amount
                CHECK (cash_received IS NULL OR cash_received >= amount);
        END IF;
    END IF;
END $$;
SQL);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
ALTER TABLE IF EXISTS payment_records DROP CONSTRAINT IF EXISTS chk_payment_cash_received_gte_amount;
ALTER TABLE IF EXISTS feedback DROP CONSTRAINT IF EXISTS chk_feedback_rating_range;
ALTER TABLE IF EXISTS feedback DROP CONSTRAINT IF EXISTS uq_feedback_order_id;
ALTER TABLE IF EXISTS cart_items DROP CONSTRAINT IF EXISTS chk_cart_items_qty_pos;
ALTER TABLE IF EXISTS order_items DROP CONSTRAINT IF EXISTS chk_order_items_qty_pos;
ALTER TABLE IF EXISTS menu_items DROP CONSTRAINT IF EXISTS chk_menu_items_stock_nonneg;
ALTER TABLE IF EXISTS menu_items DROP CONSTRAINT IF EXISTS chk_menu_items_price_nonneg;
SQL);
        }

        if (Schema::hasTable('payment_records')) {
            Schema::table('payment_records', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('payment_records', 'change_amount')) {
                    $cols[] = 'change_amount';
                }
                if (Schema::hasColumn('payment_records', 'cash_received')) {
                    $cols[] = 'cash_received';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
