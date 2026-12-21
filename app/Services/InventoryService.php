<?php

namespace App\Services;

use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\StockAdjustment;
use Illuminate\Support\Facades\DB;

/** The only place branch stock is added, removed or corrected, so every path behaves the same. */
class InventoryService
{
    /** Bought from the supplier by the commissary (raw). */
    public const RAW_CHICKEN = 'Fresh Chicken';
    public const MARINADE = 'Marinade';
    /** Made at the commissary from Fresh Chicken + Marinade; what every branch grills and what is delivered. */
    public const MARINATED_CHICKEN = 'Marinated Chicken';

    /** "fresh chicken " -> "Fresh Chicken" */
    public static function normalize(string $name): string
    {
        return trim(ucwords(strtolower(trim(preg_replace('/\s+/', ' ', $name)))));
    }

    /**
     * Adds stock and returns the new quantity. Call inside a transaction when combined with other writes.
     * With $unitCost, the item's average cost is updated (weighted by quantity); without it, the cost stays.
     */
    public function add(int $branchId, string $item, int $qty, ?float $unitCost = null): int
    {
        return DB::transaction(function () use ($branchId, $item, $qty, $unitCost) {
            $item = self::normalize($item);
            $row = Inventory::where('branch_id', $branchId)->where('item_name', $item)->lockForUpdate()->first()
                ?? new Inventory(['branch_id' => $branchId, 'item_name' => $item, 'stock_qty' => 0, 'avg_unit_cost' => 0]);

            if ($unitCost !== null) {
                $old = max(0, (int) $row->stock_qty);
                $oldCost = (float) $row->avg_unit_cost;
                // Stock that had no cost recorded is valued at the new cost
                $row->avg_unit_cost = ($old > 0 && $oldCost > 0)
                    ? round(($old * $oldCost + $qty * $unitCost) / ($old + $qty), 2)
                    : round($unitCost, 2);
            }
            $row->stock_qty = (int) $row->stock_qty + $qty;
            $row->update_date = now()->toDateString();
            $row->save();

            return $row->stock_qty;
        });
    }

    /**
     * Removes stock and writes an inventory_log row with who used it and why.
     * @return array{0:string,1:int} ['ok', remaining] | ['missing', 0] | ['insufficient', available]
     */
    public function use(int $branchId, string $item, int $qty, ?int $userId = null, ?string $reason = null, ?int $productionId = null, ?int $deliveryId = null): array
    {
        return DB::transaction(function () use ($branchId, $item, $qty, $userId, $reason, $productionId, $deliveryId) {
            $item = self::normalize($item);

            // Lock the row so two users cannot use the same stock at once
            $row = Inventory::where('branch_id', $branchId)->where('item_name', $item)->lockForUpdate()->first();

            if (!$row) {
                return ['missing', 0];
            }
            if ($row->stock_qty < $qty) {
                return ['insufficient', (int) $row->stock_qty];
            }

            $row->update([
                'stock_qty' => $row->stock_qty - $qty,
                'update_date' => now()->toDateString(),
            ]);

            InventoryLog::create([
                'branch_id' => $branchId,
                'item_name' => $item,
                'qty_used' => $qty,
                'log_date' => now()->toDateString(),
                'used_by' => $userId,
                'reason' => $reason,
                'production_id' => $productionId,
                'delivery_id' => $deliveryId,
            ]);

            return ['ok', (int) $row->stock_qty];
        });
    }

    /** Owner correction after a physical count: sets the stock to what was counted and keeps a record. */
    public function setCount(int $branchId, string $item, int $counted, string $reason, ?int $userId): ?int
    {
        return DB::transaction(function () use ($branchId, $item, $counted, $reason, $userId) {
            $item = self::normalize($item);
            $row = Inventory::where('branch_id', $branchId)->where('item_name', $item)->lockForUpdate()->first();
            if (!$row) {
                return null;
            }

            StockAdjustment::create([
                'branch_id' => $branchId,
                'item_name' => $item,
                'old_qty' => (int) $row->stock_qty,
                'new_qty' => $counted,
                'reason' => $reason,
                'adjusted_by' => $userId,
                'adjusted_at' => now(),
            ]);
            $row->update(['stock_qty' => $counted, 'update_date' => now()->toDateString()]);

            return $counted;
        });
    }
}
