<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Owner correction after a physical count. branch_id NULL = commissary stock. */
class StockAdjustment extends Model
{
    protected $table = 'stock_adjustments';
    protected $primaryKey = 'adjustment_id';
    public $timestamps = false;

    protected $fillable = ['branch_id', 'item_name', 'old_qty', 'new_qty', 'reason', 'adjusted_by', 'adjusted_at'];

    protected $casts = ['adjusted_at' => 'datetime'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by')->withTrashed();
    }
}
