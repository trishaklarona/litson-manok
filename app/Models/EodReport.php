<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** End-of-day count of whole and half chickens sold at a branch, plus leftovers. */
class EodReport extends Model
{
    protected $table = 'eod_reports';
    protected $primaryKey = 'eod_id';
    public $timestamps = false;

    protected $fillable = [
        'branch_id', 'report_date', 'whole_sold', 'half_sold',
        'whole_price', 'half_price', 'expected_sales', 'submitted_by', 'submitted_at',
        'wasted', 'carried_in',
    ];

    protected $casts = [
        'report_date' => 'date', 'submitted_at' => 'datetime', 'expected_sales' => 'float',
        'wasted' => 'float', 'carried_in' => 'float',
    ];

    /** Whole-chicken equivalent sold (a half counts as 0.5). */
    public function chickensSold(): float
    {
        return $this->whole_sold + $this->half_sold * 0.5;
    }

    /** Chickens left at closing that can be sold tomorrow. */
    public function leftover(int|float $producedThatDay): float
    {
        return max(0.0, round($producedThatDay + (float) $this->carried_in - $this->chickensSold() - (float) $this->wasted, 1));
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by')->withTrashed();
    }
}
