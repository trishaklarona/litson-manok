<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tables for the panel's recommendations:
 *   products + price_history     -> pricing setup (whole / half)
 *   inventory_requests           -> staff inputs inventory, owner verifies
 *   delivery_schedules           -> when raw chicken is delivered to each branch
 *   deliveries + delivery_items  -> commissary dispatches, staff receives
 *   eod_reports                  -> end-of-day count of whole / half sold
 *   cash_reports                 -> staff inputs cash on hand
 * Only adds new tables/columns; existing data is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('products')) {
            Schema::create('products', function (Blueprint $t) {
                $t->increments('product_id');
                $t->string('code', 10)->unique();            // whole | half
                $t->string('product_name', 50);
                $t->decimal('chicken_equiv', 3, 2);          // 1.00 whole, 0.50 half
                $t->decimal('price', 10, 2);
                $t->timestamp('updated_at')->nullable();
                $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            });
            DB::statement("ALTER TABLE products ADD CONSTRAINT chk_products_price_nonneg CHECK (price >= 0)");
            DB::statement("ALTER TABLE products ADD CONSTRAINT chk_products_code CHECK (code IN ('whole', 'half'))");

            DB::table('products')->insert([
                ['code' => 'whole', 'product_name' => 'Whole Litson Manok', 'chicken_equiv' => 1.00, 'price' => 350, 'updated_at' => now()],
                ['code' => 'half',  'product_name' => 'Half Litson Manok',  'chicken_equiv' => 0.50, 'price' => 180, 'updated_at' => now()],
            ]);
        }

        if (!Schema::hasTable('price_history')) {
            Schema::create('price_history', function (Blueprint $t) {
                $t->increments('history_id');
                $t->integer('product_id');
                $t->decimal('old_price', 10, 2)->nullable();
                $t->decimal('new_price', 10, 2);
                $t->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('changed_at')->useCurrent();
                $t->foreign('product_id')->references('product_id')->on('products')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('inventory_requests')) {
            Schema::create('inventory_requests', function (Blueprint $t) {
                $t->increments('request_id');
                $t->integer('branch_id');
                $t->string('item_name', 100);
                $t->integer('qty');
                $t->string('note', 255)->nullable();
                $t->string('status', 10)->default('pending');
                $t->foreignId('requested_by')->constrained('users');
                $t->timestamp('requested_at')->useCurrent();
                $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('reviewed_at')->nullable();
                $t->string('review_note', 255)->nullable();
                $t->foreign('branch_id')->references('branch_id')->on('branches');
                $t->index(['status', 'branch_id'], 'idx_inv_requests_status_branch');
            });
            DB::statement("ALTER TABLE inventory_requests ADD CONSTRAINT chk_inv_requests_qty CHECK (qty > 0)");
            DB::statement("ALTER TABLE inventory_requests ADD CONSTRAINT chk_inv_requests_status CHECK (status IN ('pending', 'approved', 'rejected'))");
        }

        if (!Schema::hasTable('delivery_schedules')) {
            Schema::create('delivery_schedules', function (Blueprint $t) {
                $t->increments('schedule_id');
                $t->integer('branch_id');
                $t->smallInteger('day_of_week');             // 0 = Sunday ... 6 = Saturday
                $t->time('delivery_time')->default('06:00');
                $t->unique(['branch_id', 'day_of_week'], 'uq_delivery_schedule_branch_day');
                $t->foreign('branch_id')->references('branch_id')->on('branches')->cascadeOnDelete();
            });
            DB::statement("ALTER TABLE delivery_schedules ADD CONSTRAINT chk_schedule_dow CHECK (day_of_week BETWEEN 0 AND 6)");
        }

        if (!Schema::hasTable('deliveries')) {
            Schema::create('deliveries', function (Blueprint $t) {
                $t->increments('delivery_id');
                $t->integer('branch_id');
                $t->date('delivery_date');
                $t->string('status', 12)->default('in_transit');
                $t->string('notes', 255)->nullable();
                $t->foreignId('dispatched_by')->constrained('users');
                $t->timestamp('dispatched_at')->useCurrent();
                $t->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('received_at')->nullable();
                $t->foreign('branch_id')->references('branch_id')->on('branches');
                $t->index(['branch_id', 'status'], 'idx_deliveries_branch_status');
            });
            DB::statement("ALTER TABLE deliveries ADD CONSTRAINT chk_deliveries_status CHECK (status IN ('in_transit', 'received'))");
        }

        if (!Schema::hasTable('delivery_items')) {
            Schema::create('delivery_items', function (Blueprint $t) {
                $t->increments('delivery_item_id');
                $t->integer('delivery_id');
                $t->string('item_name', 100);
                $t->integer('qty_sent');
                $t->integer('qty_received')->nullable();
                $t->foreign('delivery_id')->references('delivery_id')->on('deliveries')->cascadeOnDelete();
            });
            DB::statement("ALTER TABLE delivery_items ADD CONSTRAINT chk_delivery_items_sent CHECK (qty_sent > 0)");
            DB::statement("ALTER TABLE delivery_items ADD CONSTRAINT chk_delivery_items_recv CHECK (qty_received IS NULL OR qty_received >= 0)");
        }

        if (!Schema::hasTable('eod_reports')) {
            Schema::create('eod_reports', function (Blueprint $t) {
                $t->increments('eod_id');
                $t->integer('branch_id');
                $t->date('report_date');
                $t->integer('whole_sold')->default(0);
                $t->integer('half_sold')->default(0);
                $t->decimal('whole_price', 10, 2);           // price at the time of the report
                $t->decimal('half_price', 10, 2);
                $t->decimal('expected_sales', 10, 2);
                $t->foreignId('submitted_by')->constrained('users');
                $t->timestamp('submitted_at')->useCurrent();
                $t->unique(['branch_id', 'report_date'], 'uq_eod_branch_date');
                $t->foreign('branch_id')->references('branch_id')->on('branches');
            });
            DB::statement("ALTER TABLE eod_reports ADD CONSTRAINT chk_eod_nonneg CHECK (whole_sold >= 0 AND half_sold >= 0)");
        }

        if (!Schema::hasTable('cash_reports')) {
            Schema::create('cash_reports', function (Blueprint $t) {
                $t->increments('cash_id');
                $t->integer('branch_id');
                $t->date('report_date');
                $t->decimal('cash_on_hand', 10, 2);
                $t->decimal('expenses', 10, 2)->default(0);  // paid out of the drawer (ice, LPG, etc.)
                $t->string('notes', 255)->nullable();
                $t->foreignId('submitted_by')->constrained('users');
                $t->timestamp('submitted_at')->useCurrent();
                $t->unique(['branch_id', 'report_date'], 'uq_cash_branch_date');
                $t->foreign('branch_id')->references('branch_id')->on('branches');
            });
            DB::statement("ALTER TABLE cash_reports ADD CONSTRAINT chk_cash_nonneg CHECK (cash_on_hand >= 0 AND expenses >= 0)");
        }

        // EOD reports write their sales rows here; deleting/redoing an EOD replaces them.
        if (!Schema::hasColumn('sales', 'eod_id')) {
            Schema::table('sales', function (Blueprint $t) {
                $t->integer('eod_id')->nullable();
                $t->foreign('eod_id')->references('eod_id')->on('eod_reports')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sales', 'eod_id')) {
            Schema::table('sales', function (Blueprint $t) {
                $t->dropForeign(['eod_id']);
                $t->dropColumn('eod_id');
            });
        }

        foreach (['cash_reports', 'eod_reports', 'delivery_items', 'deliveries',
                  'delivery_schedules', 'inventory_requests', 'price_history', 'products'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
