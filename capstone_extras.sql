
-- ---------------------------------------------------------------------
-- 1. TRIGGER + FUNCTION: audit every stock change in inventory
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS inventory_audit (
    audit_id     SERIAL PRIMARY KEY,
    inventory_id INTEGER      NOT NULL,
    branch_id    INTEGER      NOT NULL REFERENCES branches(branch_id),
    item_name    VARCHAR(100) NOT NULL,
    old_qty      INTEGER,
    new_qty      INTEGER      NOT NULL,
    changed_at   TIMESTAMP    NOT NULL DEFAULT now(),
    changed_by   TEXT         NOT NULL DEFAULT session_user
);

-- SECURITY DEFINER lets staff trigger the audit insert without direct rights on the audit table
CREATE OR REPLACE FUNCTION fn_audit_inventory()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public
AS $$
BEGIN
    -- The app sets app.username for every request (EnsureAccountActive middleware), so the audit
    -- shows the person who made the change. Changes made directly in pgAdmin show the database login.
    IF TG_OP = 'INSERT' THEN
        INSERT INTO inventory_audit (inventory_id, branch_id, item_name, old_qty, new_qty, changed_by)
        VALUES (NEW.inventory_id, NEW.branch_id, NEW.item_name, NULL, NEW.stock_qty,
                COALESCE(NULLIF(current_setting('app.username', true), ''), session_user));
    ELSIF NEW.stock_qty IS DISTINCT FROM OLD.stock_qty THEN
        INSERT INTO inventory_audit (inventory_id, branch_id, item_name, old_qty, new_qty, changed_by)
        VALUES (NEW.inventory_id, NEW.branch_id, NEW.item_name, OLD.stock_qty, NEW.stock_qty,
                COALESCE(NULLIF(current_setting('app.username', true), ''), session_user));
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_inventory_audit ON inventory;
CREATE TRIGGER trg_inventory_audit
    AFTER INSERT OR UPDATE ON inventory
    FOR EACH ROW EXECUTE FUNCTION fn_audit_inventory();

-- ---------------------------------------------------------------------
-- 2. FUNCTION: items at or below their reorder level (decision support)
--    Usage: SELECT * FROM fn_low_stock(1);
-- ---------------------------------------------------------------------
CREATE OR REPLACE FUNCTION fn_low_stock(p_branch INTEGER)
RETURNS TABLE (item_name VARCHAR, stock_qty INTEGER, reorder_level INTEGER)
LANGUAGE sql
STABLE
AS $$
    SELECT i.item_name, i.stock_qty, i.reorder_level
    FROM inventory i
    WHERE i.branch_id = p_branch
      AND i.stock_qty <= i.reorder_level
    ORDER BY i.stock_qty;
$$;

-- ---------------------------------------------------------------------
-- 3. ROLES AND PRIVILEGES: two roles with different privileges
-- ---------------------------------------------------------------------
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'litson_owner_role') THEN
        CREATE ROLE litson_owner_role NOLOGIN;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'litson_staff_role') THEN
        CREATE ROLE litson_staff_role NOLOGIN;
    END IF;
END
$$;

GRANT USAGE ON SCHEMA public TO litson_owner_role, litson_staff_role;

-- Owner: read, add, change and delete everything
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO litson_owner_role;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO litson_owner_role;

-- Staff: read everything, but only add/update inventory, production and logs. No DELETE.
GRANT SELECT ON ALL TABLES IN SCHEMA public TO litson_staff_role;
GRANT INSERT, UPDATE ON inventory, production, inventory_log TO litson_staff_role;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO litson_staff_role;

-- IMPORTANT: the web app uses ONE database login (DB_USERNAME in .env) for both the owner and
-- the staff. Who may do what inside the app is enforced by Laravel (login, RequireRole middleware,
-- branch checks). These two roles show database-level privilege separation for direct access
-- (pgAdmin, reports, a future second app). Do NOT grant litson_staff_role to the app's login:
-- the owner's actions in the app (prices, approvals, deliveries) would then be refused.
-- GRANT litson_staff_role TO some_report_user;

-- Check who owns the tables:
SELECT tablename, tableowner FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename;

-- PROOF (run these by hand and screenshot the results):
--   SET ROLE litson_staff_role;
--   SELECT count(*) FROM inventory;          -- works
--   DELETE FROM inventory WHERE false;       -- ERROR: permission denied for table inventory
--   RESET ROLE;
--   SET ROLE litson_owner_role;
--   DELETE FROM inventory WHERE false;       -- works (0 rows)
--   RESET ROLE;

-- ---------------------------------------------------------------------
-- 4. EXPLAIN: show that the indexes are used
-- ---------------------------------------------------------------------
-- The tables are small, so PostgreSQL normally picks a Seq Scan.
-- Turning seqscan off for this session shows that the index is usable.
SET enable_seqscan = off;

-- Uses idx_production_branch_date
EXPLAIN ANALYZE
SELECT * FROM production
WHERE branch_id = 1 AND production_date >= CURRENT_DATE - 30;

-- Uses the unique index inventory_branch_id_item_name_key (the lookup in useInventory)
EXPLAIN ANALYZE
SELECT * FROM inventory
WHERE branch_id = 1 AND item_name = 'Pouch';

RESET enable_seqscan;

-- ---------------------------------------------------------------------
-- 5. PRIVILEGES FOR THE NEW TABLES (panel recommendations, Dec 2026)
--    Run after `php artisan migrate`.
--    Staff may submit inventory entries, EOD and cash counts and confirm
--    deliveries, but cannot change prices, schedules, or approve entries.
-- ---------------------------------------------------------------------
GRANT SELECT, INSERT, UPDATE, DELETE ON products, price_history, inventory_requests,
      delivery_schedules, deliveries, delivery_items, eod_reports, cash_reports
      TO litson_owner_role;

GRANT SELECT ON products, price_history, inventory_requests, delivery_schedules,
      deliveries, delivery_items, eod_reports, cash_reports TO litson_staff_role;
GRANT INSERT ON inventory_requests, eod_reports, cash_reports, sales TO litson_staff_role;
GRANT UPDATE (whole_sold, half_sold, whole_price, half_price, expected_sales, submitted_by, submitted_at)
      ON eod_reports TO litson_staff_role;
GRANT UPDATE (cash_on_hand, expenses, notes, submitted_by, submitted_at) ON cash_reports TO litson_staff_role;
GRANT UPDATE (status, received_by, received_at) ON deliveries TO litson_staff_role;
GRANT UPDATE (qty_received) ON delivery_items TO litson_staff_role;
GRANT DELETE ON sales TO litson_staff_role;   -- a corrected EOD replaces its own sales rows
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO litson_owner_role, litson_staff_role;

-- PROOF: staff cannot change prices or approve their own entries
--   SET ROLE litson_staff_role;
--   UPDATE products SET price = 1 WHERE code = 'whole';             -- ERROR: permission denied
--   UPDATE inventory_requests SET status = 'approved' WHERE false;  -- ERROR: permission denied
--   RESET ROLE;

-- ---------------------------------------------------------------------
-- 6. PRIVILEGES FOR THE REVIEW FIXES (Dec 21, 2026)
--    Run after `php artisan migrate`.
--    Commissary stock, supplier purchases and stock corrections are owner-only.
-- ---------------------------------------------------------------------
GRANT SELECT, INSERT, UPDATE, DELETE ON commissary_purchases, marinations, stock_adjustments TO litson_owner_role;
GRANT SELECT, INSERT ON marinations TO litson_staff_role;                    -- commissary staff record marinated batches
GRANT SELECT ON stock_adjustments TO litson_staff_role;                       -- no purchase costs for staff
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO litson_owner_role, litson_staff_role;

-- PROOF: staff cannot see supplier costs or correct stock
--   SET ROLE litson_staff_role;
--   SELECT * FROM commissary_purchases;                       -- ERROR: permission denied
--   INSERT INTO stock_adjustments (item_name, old_qty, new_qty, reason) VALUES ('x', 1, 0, 'x');  -- ERROR
--   RESET ROLE;

-- ---------------------------------------------------------------------
-- 7. ACCESS LOG (Dec 21, 2026): owner only
-- ---------------------------------------------------------------------
GRANT SELECT, INSERT, UPDATE, DELETE ON login_activity TO litson_owner_role;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO litson_owner_role, litson_staff_role;

-- ---------------------------------------------------------------------
-- 8. ROW-LEVEL SECURITY (Dec 22, 2026)
--    Owner role sees all branches; staff role sees only the branch in app.branch_id.
--    The app's login (table owner / postgres) is not affected by RLS.
-- ---------------------------------------------------------------------
DO $$
DECLARE t TEXT;
BEGIN
    FOREACH t IN ARRAY ARRAY['inventory', 'production', 'deliveries', 'inventory_requests'] LOOP
        EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
        EXECUTE format('DROP POLICY IF EXISTS owner_all_branches ON %I', t);
        EXECUTE format('CREATE POLICY owner_all_branches ON %I FOR ALL TO litson_owner_role USING (true) WITH CHECK (true)', t);
        EXECUTE format('DROP POLICY IF EXISTS staff_own_branch ON %I', t);
        EXECUTE format('CREATE POLICY staff_own_branch ON %I FOR ALL TO litson_staff_role
                        USING (branch_id = NULLIF(current_setting(''app.branch_id'', true), '''')::int)
                        WITH CHECK (branch_id = NULLIF(current_setting(''app.branch_id'', true), '''')::int)', t);
    END LOOP;
END
$$;
