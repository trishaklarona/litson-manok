<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A batch marinated at the commissary: Fresh Chicken + Marinade -> Marinated Chicken. */
class Marination extends Model
{
    protected $table = 'marinations';
    protected $primaryKey = 'marination_id';
    public $timestamps = false;

    protected $fillable = ['branch_id', 'marination_date', 'chickens', 'marinade_used', 'unit_cost', 'recorded_by', 'recorded_at'];

    protected $casts = ['marination_date' => 'date', 'recorded_at' => 'datetime', 'unit_cost' => 'float'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
