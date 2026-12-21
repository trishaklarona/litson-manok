<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CommissaryPurchase;
use App\Models\Inventory;
use App\Models\InventoryLog;
use App\Models\Marination;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The commissary is a branch (Calauan Plaza): its stock is the commissary stock.
 *   purchase()  supplier -> commissary (Fresh Chicken, Marinade, supplies), with cost
 *   marinate()  Fresh Chicken + Marinade -> Marinated Chicken, at the commissary
 *   take()      commissary -> a delivery to another branch
 *   giveBack()  a cancelled delivery goes back to the commissary
 */
class CommissaryService
{
    public function __construct(private InventoryService $stock)
    {
    }

    public function branchId(): int
    {
        $id = Branch::commissaryId();
        if (!$id) {
            throw new RuntimeException('No branch is set as the commissary.');
        }

        return $id;
    }

    /** Records a supplier purchase and adds it to the commissary stock with its cost. */
    public function purchase(array $data, ?int $userId): CommissaryPurchase
    {
        return DB::transaction(function () use ($data, $userId) {
            $item = InventoryService::normalize($data['item_name']);
            $qty = (int) $data['qty'];
            $unit = round((float) $data['unit_cost'], 2);

            $this->stock->add($this->branchId(), $item, $qty, $unit);

            return CommissaryPurchase::create([
                'purchase_date' => $data['purchase_date'],
                'supplier' => $data['supplier'] ?? null,
                'item_name' => $item,
                'qty' => $qty,
                'unit_cost' => $unit,
                'total_cost' => round($qty * $unit, 2),
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $userId,
                'recorded_at' => now(),
            ]);
        });
    }

    /**
     * Marinates $chickens Fresh Chicken with $marinade units of Marinade.
     * The marinated chickens cost (chicken cost x n + marinade cost x m) / n each.
     * @return string|null error message, or null when done
     */
    public function marinate(int $chickens, int $marinade, ?int $userId): ?string
    {
        return DB::transaction(function () use ($chickens, $marinade, $userId) {
            $branch = $this->branchId();
            $rows = Inventory::where('branch_id', $branch)
                ->whereIn('item_name', [InventoryService::RAW_CHICKEN, InventoryService::MARINADE])
                ->lockForUpdate()->get()->keyBy('item_name');

            $fresh = $rows->get(InventoryService::RAW_CHICKEN);
            $mar = $rows->get(InventoryService::MARINADE);
            if (!$fresh || $fresh->stock_qty < $chickens) {
                return __('Not enough Fresh Chicken: only :n in the commissary.', ['n' => (int) ($fresh->stock_qty ?? 0)]);
            }
            if ($marinade > 0 && (!$mar || $mar->stock_qty < $marinade)) {
                return __('Not enough Marinade: only :n in the commissary.', ['n' => (int) ($mar->stock_qty ?? 0)]);
            }

            $unit = round(((float) $fresh->avg_unit_cost * $chickens + (float) ($mar->avg_unit_cost ?? 0) * $marinade) / $chickens, 2);

            $this->stock->use($branch, InventoryService::RAW_CHICKEN, $chickens, $userId, 'Marinated');
            if ($marinade > 0) {
                $this->stock->use($branch, InventoryService::MARINADE, $marinade, $userId, 'Marinated');
            }
            $this->stock->add($branch, InventoryService::MARINATED_CHICKEN, $chickens, $unit > 0 ? $unit : null);

            Marination::create([
                'branch_id' => $branch,
                'marination_date' => now()->toDateString(),
                'chickens' => $chickens,
                'marinade_used' => $marinade,
                'unit_cost' => $unit,
                'recorded_by' => $userId,
                'recorded_at' => now(),
            ]);

            return null;
        });
    }

    /**
     * Takes items out of the commissary for a delivery. All-or-nothing.
     * @param  array<int, array{item_name:string, qty_sent:int}> $items
     * @return string|null error message, or null when everything was taken
     */
    public function take(array $items, int $deliveryId, ?int $userId): ?string
    {
        return DB::transaction(function () use ($items, $deliveryId, $userId) {
            $branch = $this->branchId();
            $need = [];
            foreach ($items as $it) {
                $name = InventoryService::normalize($it['item_name']);
                $need[$name] = ($need[$name] ?? 0) + (int) $it['qty_sent'];
            }

            $rows = Inventory::where('branch_id', $branch)->whereIn('item_name', array_keys($need))
                ->lockForUpdate()->get()->keyBy('item_name');
            foreach ($need as $name => $qty) {
                $row = $rows->get($name);
                if (!$row) {
                    return "The commissary has no {$name}."
                        . ($name === InventoryService::MARINATED_CHICKEN ? ' Marinate chickens first (Commissary page).' : ' Record the purchase on the Commissary page first.');
                }
                if ($row->stock_qty < $qty) {
                    return "The commissary only has {$row->stock_qty} {$name} (you are sending {$qty})."
                        . ($name === InventoryService::MARINATED_CHICKEN ? ' Marinate more first.' : '');
                }
            }

            foreach ($need as $name => $qty) {
                $this->stock->use($branch, $name, $qty, $userId, 'Sent to branch', null, $deliveryId);
            }

            return null;
        });
    }

    /** A cancelled delivery: its items go back to the commissary and its "sent" records are removed. */
    public function giveBack(int $deliveryId, array $items): void
    {
        DB::transaction(function () use ($deliveryId, $items) {
            foreach ($items as $it) {
                $this->stock->add($this->branchId(), $it['item_name'], (int) $it['qty_sent']);
            }
            InventoryLog::where('delivery_id', $deliveryId)->where('reason', 'Sent to branch')->delete();
        });
    }
}
