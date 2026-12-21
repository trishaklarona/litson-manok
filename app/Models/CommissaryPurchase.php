<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Stock bought from a supplier and received at the commissary. */
class CommissaryPurchase extends Model
{
    protected $table = 'commissary_purchases';
    protected $primaryKey = 'purchase_id';
    public $timestamps = false;

    protected $fillable = ['purchase_date', 'supplier', 'item_name', 'qty', 'unit_cost', 'total_cost', 'notes', 'recorded_by', 'recorded_at'];

    protected $casts = ['purchase_date' => 'date', 'recorded_at' => 'datetime', 'unit_cost' => 'float', 'total_cost' => 'float'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
