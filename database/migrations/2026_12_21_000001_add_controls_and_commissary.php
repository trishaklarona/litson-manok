<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fixes from the system review (Dec 2026):
 *   users.is_active                 -> owner can switch off a staff account
 *   branches.description / photo    -> branch details are no longer hard-coded
 *   production.recorded_by, raw_used-> who recorded it, and how much raw chicken it used
 *   inventory_log.used_by, reason   -> who used stock and why (cooking, spoiled, ...)
 *   stock_adjustments               -> owner corrections after a physical count
 *   eod_reports.wasted, carried_in  -> leftovers carried over and chickens thrown away
 *   cash_reports.opening_cash, ewallet_sales, discounts -> a fair cash comparison
 *   commissary_stock / commissary_purchases -> the commissary's own stock and supplier costs
 *   deliveries: 'cancelled' status
 * Only adds tables/columns; existing data is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', fn (Blueprint $t) => $t->boolean('is_active')->default(true));
        }

        if (!Schema::hasColumn('branches', 'description')) {
            Schema::table('branches', function (Blueprint $t) {
                $t->string('description', 255)->nullable();
                $t->string('photo', 150)->nullable();
            });
            // Details that used to be hard-coded in BranchController
            $info = [
                'Calauan Plaza' => ['images/ccalauan.jpg', 'Main hub at Calauan Plaza, the highest production of the three.'],
                'Dayap Palengke' => ['images/dayap.jpg', 'Community branch at Dayap Palengke with steady, loyal customers.'],
                'San Pablo City' => ['images/sanpablo.jpg', 'Newest branch, serving San Pablo City.'],
            ];
            foreach ($info as $name => [$photo, $about]) {
                DB::table('branches')->where('branch_name', $name)->update(['photo' => $photo, 'description' => $about]);
            }
        }

        if (!Schema::hasColumn('production', 'recorded_by')) {
            Schema::table('production', function (Blueprint $t) {
                $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('recorded_at')->nullable();
                $t->integer('raw_used')->default(0);
            });
        }

        if (!Schema::hasColumn('inventory_log', 'used_by')) {
            Schema::table('inventory_log', function (Blueprint $t) {
                $t->foreignId('used_by')->nullable()->constrained('users')->nullOnDelete();
                $t->string('reason', 30)->nullable();
                $t->integer('production_id')->nullable();
                $t->foreign('production_id')->references('production_id')->on('production')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('stock_adjustments')) {
            Schema::create('stock_adjustments', function (Blueprint $t) {
                $t->increments('adjustment_id');
                $t->integer('branch_id')->nullable();          // NULL = commissary
                $t->string('item_name', 100);
                $t->integer('old_qty');
                $t->integer('new_qty');
                $t->string('reason', 255);
                $t->foreignId('adjusted_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('adjusted_at')->useCurrent();
                $t->foreign('branch_id')->references('branch_id')->on('branches');
            });
        }

        if (!Schema::hasColumn('eod_reports', 'wasted')) {
            Schema::table('eod_reports', function (Blueprint $t) {
                $t->decimal('wasted', 7, 1)->default(0);       // unsold chickens thrown away / given away
                $t->decimal('carried_in', 7, 1)->default(0);   // leftover from the day before
            });
            DB::statement('ALTER TABLE eod_reports ADD CONSTRAINT chk_eod_wasted CHECK (wasted >= 0 AND carried_in >= 0)');
        }

        if (!Schema::hasColumn('cash_reports', 'opening_cash')) {
            Schema::table('cash_reports', function (Blueprint $t) {
                $t->decimal('opening_cash', 10, 2)->default(0);  // change fund put in the drawer in the morning
                $t->decimal('ewallet_sales', 10, 2)->default(0); // GCash / Maya payments
                $t->decimal('discounts', 10, 2)->default(0);     // senior citizen / PWD and other discounts
            });
            DB::statement('ALTER TABLE cash_reports ADD CONSTRAINT chk_cash_extra_nonneg CHECK (opening_cash >= 0 AND ewallet_sales >= 0 AND discounts >= 0)');
        }

        if (!Schema::hasTable('commissary_stock')) {
            Schema::create('commissary_stock', function (Blueprint $t) {
                $t->increments('item_id');
                $t->string('item_name', 100)->unique();
                $t->integer('stock_qty')->default(0);
                $t->integer('reorder_level')->default(20);
                $t->decimal('avg_unit_cost', 10, 2)->default(0);   // weighted average purchase cost
                $t->date('update_date')->nullable();
            });
            DB::statement('ALTER TABLE commissary_stock ADD CONSTRAINT chk_commissary_stock CHECK (stock_qty >= 0 AND reorder_level >= 0 AND avg_unit_cost >= 0)');
        }

        if (!Schema::hasTable('commissary_purchases')) {
            Schema::create('commissary_purchases', function (Blueprint $t) {
                $t->increments('purchase_id');
                $t->date('purchase_date');
                $t->string('supplier', 100)->nullable();
                $t->string('item_name', 100);
                $t->integer('qty');
                $t->decimal('unit_cost', 10, 2);
                $t->decimal('total_cost', 12, 2);
                $t->string('notes', 255)->nullable();
                $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('recorded_at')->useCurrent();
                $t->index(['item_name', 'purchase_date'], 'idx_purchases_item_date');
            });
            DB::statement('ALTER TABLE commissary_purchases ADD CONSTRAINT chk_purchases CHECK (qty > 0 AND unit_cost >= 0 AND total_cost >= 0)');
        }

        if (!Schema::hasColumn('deliveries', 'cancelled_at')) {
            Schema::table('deliveries', function (Blueprint $t) {
                $t->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('cancelled_at')->nullable();
            });
            DB::statement('ALTER TABLE deliveries DROP CONSTRAINT IF EXISTS chk_deliveries_status');
            DB::statement("ALTER TABLE deliveries ADD CONSTRAINT chk_deliveries_status CHECK (status IN ('in_transit', 'received', 'cancelled'))");
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE deliveries DROP CONSTRAINT IF EXISTS chk_deliveries_status');
        DB::statement("DELETE FROM delivery_items WHERE delivery_id IN (SELECT delivery_id FROM deliveries WHERE status = 'cancelled')");
        DB::statement("DELETE FROM deliveries WHERE status = 'cancelled'");
        DB::statement("ALTER TABLE deliveries ADD CONSTRAINT chk_deliveries_status CHECK (status IN ('in_transit', 'received'))");

        $drop = [
            'deliveries' => ['cancelled_by', 'cancelled_at'],
            'cash_reports' => ['opening_cash', 'ewallet_sales', 'discounts'],
            'eod_reports' => ['wasted', 'carried_in'],
            'inventory_log' => ['used_by', 'reason', 'production_id'],
            'production' => ['recorded_by', 'recorded_at', 'raw_used'],
            'branches' => ['description', 'photo'],
            'users' => ['is_active'],
        ];
        DB::statement('ALTER TABLE cash_reports DROP CONSTRAINT IF EXISTS chk_cash_extra_nonneg');
        DB::statement('ALTER TABLE eod_reports DROP CONSTRAINT IF EXISTS chk_eod_wasted');
        foreach ($drop as $table => $cols) {
            Schema::table($table, function (Blueprint $t) use ($table, $cols) {
                foreach (['cancelled_by', 'used_by', 'recorded_by', 'production_id'] as $fk) {
                    if (in_array($fk, $cols, true)) {
                        $t->dropForeign([$fk]);
                    }
                }
                $t->dropColumn($cols);
            });
        }

        Schema::dropIfExists('commissary_purchases');
        Schema::dropIfExists('commissary_stock');
        Schema::dropIfExists('stock_adjustments');
    }
};
