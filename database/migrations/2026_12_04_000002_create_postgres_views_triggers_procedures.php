<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Deploy PostgreSQL Views, Triggers, Column Defaults, and Stored Procedures on Neon/PostgreSQL.
     * Guarded by driver check so PHPUnit SQLite (:memory:) tests remain unaffected.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // 1. Column Defaults (UUID & Order Date)
        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF to_regclass('public.orders') IS NOT NULL THEN
        ALTER TABLE orders ALTER COLUMN uuid SET DEFAULT gen_random_uuid();
        ALTER TABLE orders ALTER COLUMN order_date SET DEFAULT CURRENT_DATE;
    END IF;
    IF to_regclass('public.users') IS NOT NULL THEN
        ALTER TABLE users ALTER COLUMN uuid SET DEFAULT gen_random_uuid();
    END IF;
END $$;
SQL);

        // 2. Database Views (Read-Only Reporting, Catalog & Queue Projections)
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE VIEW v_public_menu_catalog AS
SELECT
    m.id,
    m.category_id,
    COALESCE(c.slug, 'meals') AS category_slug,
    COALESCE(c.name, 'Meals') AS category_name,
    m.name,
    m.description,
    m.price,
    m.image_url,
    m.daily_stock_limit,
    m.current_stock,
    m.is_active,
    m.active_date,
    m.is_sold_out
FROM menu_items m
LEFT JOIN categories c ON c.id = m.category_id
WHERE m.is_active = TRUE
ORDER BY m.id;

CREATE OR REPLACE VIEW v_admin_menu_today AS
SELECT
    m.id,
    m.category_id,
    COALESCE(c.name, 'Meals') AS category_name,
    COALESCE(c.slug, 'meals') AS category_slug,
    m.name,
    m.description,
    m.price,
    m.image_url,
    m.daily_stock_limit,
    m.current_stock,
    m.is_sold_out,
    m.is_active,
    m.active_date,
    COALESCE(SUM(CASE WHEN o.order_date = CURRENT_DATE AND o.status <> 'cancelled' THEN oi.quantity ELSE 0 END), 0)::INTEGER AS ordered_count
FROM menu_items m
LEFT JOIN categories c ON c.id = m.category_id
LEFT JOIN order_items oi ON oi.menu_item_id = m.id
LEFT JOIN orders o ON o.id = oi.order_id
GROUP BY m.id, c.name, c.slug;

CREATE OR REPLACE VIEW v_staff_kitchen_queue AS
SELECT
    o.id,
    o.uuid AS order_uuid,
    o.daily_queue_number,
    '#' || LPAD(o.daily_queue_number::TEXT, 3, '0') AS queue_number,
    o.order_date,
    o.customer_name,
    o.customer_phone,
    o.status,
    o.total_amount,
    o.created_at,
    pr.method AS payment_method,
    pr.status AS payment_status,
    pr.amount AS payment_amount,
    pr.cash_received,
    pr.change_amount,
    pr.reference_number,
    pr.proof_image_url,
    GREATEST(0, COALESCE(FLOOR(EXTRACT(EPOCH FROM (MIN(sh.expires_at) - NOW()))), 0))::INTEGER AS hold_seconds_remaining,
    (
        o.status = 'pending' AND (
            (MIN(sh.expires_at) IS NOT NULL AND MIN(sh.expires_at) <= NOW())
            OR (MIN(sh.expires_at) IS NULL AND o.created_at <= NOW() - INTERVAL '10 minutes')
        )
    ) AS is_hold_expired
FROM orders o
LEFT JOIN payment_records pr ON pr.order_id = o.id
LEFT JOIN stock_holds sh ON sh.order_id = o.id AND sh.status = 'active'
GROUP BY o.id, pr.id;

CREATE OR REPLACE VIEW v_daily_sales_summary AS
SELECT
    o.order_date,
    COUNT(*) FILTER (WHERE o.status = 'completed')::INTEGER AS total_orders_completed,
    COUNT(*) FILTER (WHERE o.status = 'cancelled')::INTEGER AS total_orders_cancelled,
    COALESCE(SUM(o.total_amount) FILTER (WHERE o.status = 'completed'), 0)::NUMERIC(12,2) AS total_revenue,
    CASE
        WHEN COUNT(*) FILTER (WHERE o.status = 'completed') > 0
        THEN ROUND(SUM(o.total_amount) FILTER (WHERE o.status = 'completed') / COUNT(*) FILTER (WHERE o.status = 'completed'), 2)
        ELSE 0.00
    END::NUMERIC(10,2) AS average_order_value
FROM orders o
GROUP BY o.order_date
ORDER BY o.order_date DESC;

CREATE OR REPLACE VIEW v_daily_payment_split AS
SELECT
    o.order_date,
    pr.method,
    COUNT(*)::INTEGER AS order_count,
    COALESCE(SUM(pr.amount), 0)::NUMERIC(12,2) AS total_amount
FROM orders o
INNER JOIN payment_records pr ON pr.order_id = o.id
WHERE o.status = 'completed'
GROUP BY o.order_date, pr.method
ORDER BY o.order_date DESC, pr.method;

CREATE OR REPLACE VIEW v_item_sales_summary AS
SELECT
    oi.menu_item_id,
    MAX(COALESCE(oi.item_name, m.name, 'Item')) AS item_name,
    SUM(oi.quantity)::INTEGER AS quantity_sold,
    COALESCE(SUM(oi.subtotal), 0)::NUMERIC(12,2) AS total_sales
FROM order_items oi
INNER JOIN orders o ON o.id = oi.order_id
LEFT JOIN menu_items m ON m.id = oi.menu_item_id
WHERE o.status = 'completed'
GROUP BY oi.menu_item_id
ORDER BY quantity_sold DESC;

CREATE OR REPLACE VIEW v_feedback_rating_stats AS
SELECT
    COUNT(*)::INTEGER AS total_reviews,
    COALESCE(ROUND(AVG(rating)::NUMERIC, 2), 0.00) AS average_rating,
    COUNT(*) FILTER (WHERE rating = 5)::INTEGER AS star_5,
    COUNT(*) FILTER (WHERE rating = 4)::INTEGER AS star_4,
    COUNT(*) FILTER (WHERE rating = 3)::INTEGER AS star_3,
    COUNT(*) FILTER (WHERE rating = 2)::INTEGER AS star_2,
    COUNT(*) FILTER (WHERE rating = 1)::INTEGER AS star_1
FROM feedback;

CREATE OR REPLACE VIEW v_feedback_public_list AS
SELECT
    f.id,
    CASE
        WHEN u.name IS NULL OR BTRIM(u.name) = '' THEN 'Guest Customer'
        WHEN STRPOS(BTRIM(u.name), ' ') > 0 THEN SPLIT_PART(BTRIM(u.name), ' ', 1) || ' ' || UPPER(LEFT(REVERSE(SPLIT_PART(REVERSE(BTRIM(u.name)), ' ', 1)), 1)) || '.'
        ELSE BTRIM(u.name)
    END AS display_name,
    f.rating,
    f.comments,
    f.created_at
FROM feedback f
LEFT JOIN users u ON u.id = f.user_id
ORDER BY f.id DESC;

CREATE OR REPLACE VIEW v_admin_audit_logs AS
SELECT
    a.id,
    a.action,
    a.entity_type,
    a.entity_id,
    a.details,
    a.created_at,
    COALESCE(u.name || ' (' || INITCAP(u.role) || ')', 'System / Guest') AS actor_label
FROM audit_logs a
LEFT JOIN users u ON u.id = a.user_id
ORDER BY a.id DESC;
SQL);

        // 3. Triggers (Automatic Data Invariants)
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION fn_menu_items_sync_sold_out()
RETURNS TRIGGER AS $$
BEGIN
    IF NEW.current_stock < 0 THEN
        RAISE EXCEPTION 'Insufficient stock for menu item %', NEW.id
            USING ERRCODE = 'P0001', DETAIL = 'INSUFFICIENT_STOCK';
    END IF;

    IF NEW.current_stock = 0 THEN
        NEW.is_sold_out := TRUE;
    ELSIF TG_OP = 'UPDATE' AND OLD.current_stock = 0 AND NEW.current_stock > 0 THEN
        NEW.is_sold_out := FALSE;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_menu_items_sync_sold_out ON menu_items;
CREATE TRIGGER trg_menu_items_sync_sold_out
BEFORE INSERT OR UPDATE OF current_stock ON menu_items
FOR EACH ROW EXECUTE FUNCTION fn_menu_items_sync_sold_out();

CREATE OR REPLACE FUNCTION fn_menu_items_sync_active_date()
RETURNS TRIGGER AS $$
BEGIN
    IF NEW.is_active = TRUE THEN
        NEW.active_date := COALESCE(NEW.active_date, CURRENT_DATE);
    ELSE
        NEW.active_date := NULL;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_menu_items_sync_active_date ON menu_items;
CREATE TRIGGER trg_menu_items_sync_active_date
BEFORE INSERT OR UPDATE OF is_active ON menu_items
FOR EACH ROW EXECUTE FUNCTION fn_menu_items_sync_active_date();

CREATE OR REPLACE FUNCTION fn_orders_status_guard()
RETURNS TRIGGER AS $$
BEGIN
    IF OLD.status IS DISTINCT FROM NEW.status THEN
        IF (OLD.status = 'completed' OR OLD.status = 'cancelled')
           OR (OLD.status = 'pending' AND NEW.status NOT IN ('preparing', 'cancelled'))
           OR (OLD.status = 'preparing' AND NEW.status NOT IN ('ready', 'cancelled'))
           OR (OLD.status = 'ready' AND NEW.status NOT IN ('completed', 'cancelled')) THEN
            RAISE EXCEPTION 'Invalid order status transition from % to %', OLD.status, NEW.status
                USING ERRCODE = 'P0002', DETAIL = 'INVALID_STATUS_TRANSITION';
        END IF;

        IF NEW.status = 'completed' THEN
            NEW.completed_at := COALESCE(NEW.completed_at, NOW());
        END IF;
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_orders_status_guard ON orders;
CREATE TRIGGER trg_orders_status_guard
BEFORE UPDATE OF status ON orders
FOR EACH ROW EXECUTE FUNCTION fn_orders_status_guard();
SQL);

        // 4. Stored Procedures (Atomic Multi-Table Operations & Maintenance)
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE PROCEDURE sp_release_expired_holds(
    p_grace_minutes INT DEFAULT 5,
    p_cash_only BOOLEAN DEFAULT TRUE
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_cutoff TIMESTAMPTZ := NOW() - MAKE_INTERVAL(mins => GREATEST(p_grace_minutes, 0));
BEGIN
    WITH expired_holds AS (
        UPDATE stock_holds sh
        SET status = 'released'
        FROM orders o
        LEFT JOIN payment_records pr ON pr.order_id = o.id
        WHERE sh.order_id = o.id
          AND sh.status = 'active'
          AND sh.expires_at <= v_cutoff
          AND o.status = 'pending'
          AND (NOT p_cash_only OR COALESCE(pr.method, 'counter_cash') = 'counter_cash')
        RETURNING sh.order_id, sh.menu_item_id, sh.quantity
    ),
    stock_restore AS (
        SELECT menu_item_id, SUM(quantity)::INTEGER AS restore_qty
        FROM expired_holds
        GROUP BY menu_item_id
    ),
    updated_menu AS (
        UPDATE menu_items m
        SET current_stock = m.current_stock + sr.restore_qty,
            updated_at = NOW()
        FROM stock_restore sr
        WHERE m.id = sr.menu_item_id
        RETURNING m.id
    )
    UPDATE orders o
    SET status = 'cancelled',
        cancellation_reason = COALESCE(o.cancellation_reason, 'Stock reservation expired before payment verification'),
        updated_at = NOW()
    WHERE o.id IN (SELECT DISTINCT order_id FROM expired_holds)
      AND o.status = 'pending';
END;
$$;

CREATE OR REPLACE PROCEDURE sp_verify_order_payment(
    p_order_id BIGINT,
    p_staff_id BIGINT,
    p_action TEXT,
    p_reason TEXT DEFAULT NULL,
    p_cash_received NUMERIC DEFAULT NULL
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_order RECORD;
    v_change NUMERIC(10,2);
BEGIN
    SELECT id, status, total_amount
    INTO v_order
    FROM orders
    WHERE id = p_order_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Order % not found', p_order_id USING ERRCODE = 'P0001';
    END IF;

    IF v_order.status <> 'pending' THEN
        RAISE EXCEPTION 'Order % is already %', p_order_id, v_order.status
            USING ERRCODE = 'P0002', DETAIL = 'INVALID_STATUS_TRANSITION';
    END IF;

    IF p_action = 'verify' THEN
        IF p_cash_received IS NOT NULL AND p_cash_received < v_order.total_amount THEN
            RAISE EXCEPTION 'Cash received (%) is less than total (%)', p_cash_received, v_order.total_amount
                USING ERRCODE = 'P0004', DETAIL = 'INSUFFICIENT_CASH';
        END IF;

        v_change := CASE WHEN p_cash_received IS NOT NULL THEN ROUND(p_cash_received - v_order.total_amount, 2) ELSE NULL END;

        UPDATE payment_records
        SET status = 'verified',
            verified_by_user_id = p_staff_id,
            verified_at = NOW(),
            cash_received = COALESCE(p_cash_received, cash_received),
            change_amount = COALESCE(v_change, change_amount)
        WHERE order_id = p_order_id;

        UPDATE orders
        SET status = 'preparing',
            updated_at = NOW()
        WHERE id = p_order_id;

        UPDATE stock_holds
        SET status = 'committed'
        WHERE order_id = p_order_id AND status = 'active';
    ELSIF p_action = 'reject' THEN
        UPDATE payment_records
        SET status = 'rejected',
            rejection_reason = COALESCE(p_reason, 'Payment rejected by staff')
        WHERE order_id = p_order_id;

        WITH released AS (
            UPDATE stock_holds
            SET status = 'released'
            WHERE order_id = p_order_id AND status = 'active'
            RETURNING menu_item_id, quantity
        )
        UPDATE menu_items m
        SET current_stock = m.current_stock + r.qty,
            updated_at = NOW()
        FROM (SELECT menu_item_id, SUM(quantity)::INTEGER AS qty FROM released GROUP BY menu_item_id) r
        WHERE m.id = r.menu_item_id;

        UPDATE orders
        SET status = 'cancelled',
            cancellation_reason = COALESCE(p_reason, 'Payment rejected'),
            updated_at = NOW()
        WHERE id = p_order_id;

        INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, created_at)
        VALUES (
            p_staff_id,
            'reject_payment',
            'orders',
            p_order_id,
            jsonb_build_object('reason', COALESCE(p_reason, 'Payment rejected')),
            NOW()
        );
    ELSE
        RAISE EXCEPTION 'Unsupported action: %', p_action USING ERRCODE = 'P0002';
    END IF;
END;
$$;

CREATE OR REPLACE PROCEDURE sp_reset_daily_stock(p_admin_id BIGINT)
LANGUAGE plpgsql
AS $$
DECLARE
    v_updated_count INT := 0;
    v_first_id BIGINT := 0;
BEGIN
    SELECT COALESCE(MIN(id), 0) INTO v_first_id FROM menu_items WHERE is_active = TRUE;

    UPDATE menu_items
    SET current_stock = GREATEST(daily_stock_limit, 0),
        is_sold_out = (GREATEST(daily_stock_limit, 0) = 0),
        active_date = CURRENT_DATE,
        updated_at = NOW()
    WHERE is_active = TRUE;

    GET DIAGNOSTICS v_updated_count = ROW_COUNT;

    IF v_updated_count > 0 THEN
        INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, created_at)
        VALUES (
            p_admin_id,
            'reset_daily_stock',
            'menu_items',
            v_first_id,
            jsonb_build_object('scope', 'bulk_active_items', 'updated_count', v_updated_count),
            NOW()
        );
    END IF;
END;
$$;

CREATE OR REPLACE PROCEDURE sp_cleanup_expired_auth_tokens()
LANGUAGE plpgsql
AS $$
BEGIN
    DELETE FROM email_otps WHERE expires_at < NOW();
    DELETE FROM password_reset_tokens WHERE created_at < NOW() - INTERVAL '60 minutes';
    DELETE FROM personal_access_tokens WHERE expires_at IS NOT NULL AND expires_at < NOW();
END;
$$;
SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
DROP PROCEDURE IF EXISTS sp_cleanup_expired_auth_tokens();
DROP PROCEDURE IF EXISTS sp_reset_daily_stock(BIGINT);
DROP PROCEDURE IF EXISTS sp_verify_order_payment(BIGINT, BIGINT, TEXT, TEXT, NUMERIC);
DROP PROCEDURE IF EXISTS sp_release_expired_holds(INT, BOOLEAN);

DROP TRIGGER IF EXISTS trg_orders_status_guard ON orders;
DROP FUNCTION IF EXISTS fn_orders_status_guard();
DROP TRIGGER IF EXISTS trg_menu_items_sync_active_date ON menu_items;
DROP FUNCTION IF EXISTS fn_menu_items_sync_active_date();
DROP TRIGGER IF EXISTS trg_menu_items_sync_sold_out ON menu_items;
DROP FUNCTION IF EXISTS fn_menu_items_sync_sold_out();

DROP VIEW IF EXISTS v_admin_audit_logs;
DROP VIEW IF EXISTS v_feedback_public_list;
DROP VIEW IF EXISTS v_feedback_rating_stats;
DROP VIEW IF EXISTS v_item_sales_summary;
DROP VIEW IF EXISTS v_daily_payment_split;
DROP VIEW IF EXISTS v_daily_sales_summary;
DROP VIEW IF EXISTS v_staff_kitchen_queue;
DROP VIEW IF EXISTS v_admin_menu_today;
DROP VIEW IF EXISTS v_public_menu_catalog;
SQL);
    }
};
