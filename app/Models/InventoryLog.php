<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One use of stock at a branch: who used it, how much, and why. */
class InventoryLog extends Model
{
    /** Reasons staff can pick when they use stock by hand. Production writes "Production". */
    public const REASONS = ['Used in cooking', 'Used for packaging', 'Spoiled', 'Damaged', 'Other'];
    public const LOSS_REASONS = ['Spoiled', 'Damaged'];
    /** Stock that moved or changed form, not used up: not counted as cost of goods. */
    public const TRANSFER_REASONS = ['Marinated', 'Sent to branch'];

    protected $table = 'inventory_log';
    protected $primaryKey = 'log_id';
    public $timestamps = false;

    protected $fillable = ['branch_id', 'item_name', 'qty_used', 'log_date', 'used_by', 'reason', 'production_id', 'delivery_id'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by')->withTrashed();
    }
}
