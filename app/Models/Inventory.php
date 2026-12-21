<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Inventory extends Model
{
    protected $table = 'inventory';
    protected $primaryKey = 'inventory_id';
    public $timestamps = false;

    protected $fillable = ['branch_id', 'item_name', 'stock_qty', 'update_date', 'reorder_level', 'avg_unit_cost'];

    protected $casts = ['avg_unit_cost' => 'float'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    /**
     * Average cost per item name at the commissary (purchase cost; marinated chicken = chicken + marinade),
     * e.g. ['Fresh Chicken' => 185.0, 'Marinated Chicken' => 196.4]. Used for cost of goods and profit.
     */
    public static function costs(): array
    {
        $commissary = Branch::commissaryId();
        if (!$commissary) {
            return [];
        }

        $costs = static::where('branch_id', $commissary)->where('avg_unit_cost', '>', 0)
            ->pluck('avg_unit_cost', 'item_name')->map(fn ($c) => (float) $c)->all();

        // Nothing marinated yet (e.g. right after upgrading): a marinated chicken costs about a fresh one + its marinade
        if (!isset($costs['Marinated Chicken']) && isset($costs['Fresh Chicken'])) {
            $costs['Marinated Chicken'] = round($costs['Fresh Chicken'] + ($costs['Marinade'] ?? 0) / 9, 2);
        }

        return $costs;
    }
}
