<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Calauan Plaza is the commissary.
 *
 *  - branches.is_commissary: Calauan Plaza (the branch whose name starts with "Calauan", else the first branch).
 *  - One stock: the separate commissary storeroom (commissary_stock) is merged into the commissary branch's
 *    own inventory, keeping the quantities and average purchase costs (inventory.avg_unit_cost).
 *  - The commissary buys Fresh Chicken and Marinade from the supplier, marinates them (marinations),
 *    and grills / sends "Marinated Chicken". So the chicken every branch grills from is renamed
 *    "Fresh Chicken" -> "Marinated Chicken" in branch stock and its history.
 *  - inventory_log.delivery_id: stock that left the commissary for a delivery (removed if the delivery is cancelled).
 * Existing data is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('branches', 'is_commissary')) {
            Schema::table('branches', fn (Blueprint $t) => $t->boolean('is_commissary')->default(false));
        }
        if (!Schema::hasColumn('inventory', 'avg_unit_cost')) {
            Schema::table('inventory', fn (Blueprint $t) => $t->decimal('avg_unit_cost', 10, 2)->default(0));
            DB::statement('ALTER TABLE inventory ADD CONSTRAINT chk_inventory_cost CHECK (avg_unit_cost >= 0)');
        }
        if (!Schema::hasColumn('inventory_log', 'delivery_id')) {
            Schema::table('inventory_log', function (Blueprint $t) {
                $t->integer('delivery_id')->nullable();
                $t->foreign('delivery_id')->references('delivery_id')->on('deliveries')->nullOnDelete();
            });
        }
        if (!Schema::hasTable('marinations')) {
            Schema::create('marinations', function (Blueprint $t) {
                $t->increments('marination_id');
                $t->integer('branch_id');
                $t->date('marination_date');
                $t->integer('chickens');                       // Fresh Chicken in = Marinated Chicken out
                $t->integer('marinade_used');
                $t->decimal('unit_cost', 10, 2)->default(0);   // cost of one marinated chicken
                $t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('recorded_at')->useCurrent();
                $t->foreign('branch_id')->references('branch_id')->on('branches');
            });
            DB::statement('ALTER TABLE marinations ADD CONSTRAINT chk_marinations CHECK (chickens > 0 AND marinade_used >= 0)');
        }

        // Which branch is the commissary
        if (!DB::table('branches')->where('is_commissary', true)->exists()) {
            $id = DB::table('branches')->where('branch_name', 'ilike', 'calauan%')->orderBy('branch_id')->value('branch_id')
                ?? DB::table('branches')->min('branch_id');
            if ($id) {
                DB::table('branches')->where('branch_id', $id)->update(['is_commissary' => true]);
            }
        }
        $commissary = DB::table('branches')->where('is_commissary', true)->value('branch_id');

        // Branches grill from marinated chicken: rename their "Fresh Chicken" (and its history)
        $old = 'Fresh Chicken';
        $new = 'Marinated Chicken';
        if (!DB::table('inventory')->where('item_name', $new)->exists()) {
            DB::table('inventory')->where('item_name', $old)->update(['item_name' => $new]);
            DB::table('inventory_log')->where('item_name', $old)->update(['item_name' => $new]);
            DB::table('inventory_requests')->where('item_name', $old)->update(['item_name' => $new]);
            DB::table('stock_adjustments')->whereNotNull('branch_id')->where('item_name', $old)->update(['item_name' => $new]);
            DB::table('delivery_items')->where('item_name', $old)->update(['item_name' => $new]);
        }

        // One stock: move the storeroom into the commissary branch's inventory
        if ($commissary && Schema::hasTable('commissary_stock')) {
            foreach (DB::table('commissary_stock')->get() as $row) {
                $existing = DB::table('inventory')->where('branch_id', $commissary)->where('item_name', $row->item_name)->first();
                if ($existing) {
                    DB::table('inventory')->where('inventory_id', $existing->inventory_id)->update([
                        'stock_qty' => (int) $existing->stock_qty + (int) $row->stock_qty,
                        // the branch's own stock had no cost recorded: use the purchase cost
                        'avg_unit_cost' => (float) $row->avg_unit_cost > 0 ? $row->avg_unit_cost : $existing->avg_unit_cost,
                        'reorder_level' => max((int) $existing->reorder_level, (int) $row->reorder_level),
                        'update_date' => now()->toDateString(),
                    ]);
                } else {
                    DB::table('inventory')->insert([
                        'branch_id' => $commissary, 'item_name' => $row->item_name, 'stock_qty' => $row->stock_qty,
                        'reorder_level' => $row->reorder_level, 'avg_unit_cost' => $row->avg_unit_cost,
                        'update_date' => now()->toDateString(),
                    ]);
                }
            }
            DB::table('stock_adjustments')->whereNull('branch_id')->update(['branch_id' => $commissary]);
            Schema::drop('commissary_stock');
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('commissary_stock')) {
            Schema::create('commissary_stock', function (Blueprint $t) {
                $t->increments('item_id');
                $t->string('item_name', 100)->unique();
                $t->integer('stock_qty')->default(0);
                $t->integer('reorder_level')->default(20);
                $t->decimal('avg_unit_cost', 10, 2)->default(0);
                $t->date('update_date')->nullable();
            });
        }
        $commissary = DB::table('branches')->where('is_commissary', true)->value('branch_id');
        if ($commissary) {
            // Raw materials go back to the storeroom; marinated chicken stays at the branch
            foreach (DB::table('inventory')->where('branch_id', $commissary)->whereIn('item_name', ['Fresh Chicken', 'Marinade'])->get() as $row) {
                DB::table('commissary_stock')->insert([
                    'item_name' => $row->item_name, 'stock_qty' => $row->stock_qty, 'reorder_level' => $row->reorder_level,
                    'avg_unit_cost' => $row->avg_unit_cost, 'update_date' => $row->update_date,
                ]);
                DB::table('inventory')->where('inventory_id', $row->inventory_id)->delete();
            }
        }
        foreach (['inventory', 'inventory_log', 'inventory_requests', 'delivery_items'] as $t) {
            DB::table($t)->where('item_name', 'Marinated Chicken')->update(['item_name' => 'Fresh Chicken']);
        }
        DB::table('stock_adjustments')->whereNotNull('branch_id')->where('item_name', 'Marinated Chicken')->update(['item_name' => 'Fresh Chicken']);

        Schema::dropIfExists('marinations');
        Schema::table('inventory_log', function (Blueprint $t) {
            $t->dropForeign(['delivery_id']);
            $t->dropColumn('delivery_id');
        });
        DB::statement('ALTER TABLE inventory DROP CONSTRAINT IF EXISTS chk_inventory_cost');
        Schema::table('inventory', fn (Blueprint $t) => $t->dropColumn('avg_unit_cost'));
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('is_commissary'));
    }
};
