<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Stock added by staff. It only reaches the inventory after the owner approves it. */
class InventoryRequest extends Model
{
    protected $table = 'inventory_requests';
    protected $primaryKey = 'request_id';
    public $timestamps = false;

    protected $fillable = [
        'branch_id', 'item_name', 'qty', 'note', 'status',
        'requested_by', 'requested_at', 'reviewed_by', 'reviewed_at', 'review_note',
    ];

    protected $casts = ['requested_at' => 'datetime', 'reviewed_at' => 'datetime'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
