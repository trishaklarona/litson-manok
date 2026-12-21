<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One trip from the commissary to a branch. Staff mark it received. */
class Delivery extends Model
{
    protected $table = 'deliveries';
    protected $primaryKey = 'delivery_id';
    public $timestamps = false;

    protected $fillable = [
        'branch_id', 'delivery_date', 'status', 'notes',
        'dispatched_by', 'dispatched_at', 'received_by', 'received_at', 'cancelled_by', 'cancelled_at',
    ];

    protected $casts = ['delivery_date' => 'date', 'dispatched_at' => 'datetime', 'received_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(DeliveryItem::class, 'delivery_id', 'delivery_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by')->withTrashed();
    }
}
