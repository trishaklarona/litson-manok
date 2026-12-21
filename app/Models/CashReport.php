<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cash counted by staff at the end of the day. */
class CashReport extends Model
{
    protected $table = 'cash_reports';
    protected $primaryKey = 'cash_id';
    public $timestamps = false;

    protected $fillable = [
        'branch_id', 'report_date', 'cash_on_hand', 'expenses', 'notes', 'submitted_by', 'submitted_at',
        'opening_cash', 'ewallet_sales', 'discounts',
    ];

    protected $casts = [
        'report_date' => 'date', 'submitted_at' => 'datetime', 'cash_on_hand' => 'float', 'expenses' => 'float',
        'opening_cash' => 'float', 'ewallet_sales' => 'float', 'discounts' => 'float',
    ];

    /**
     * Money collected vs money that should have been collected. Negative = short.
     *   collected = cash in drawer - change fund + cash paid out + GCash/Maya
     *   due       = expected sales (EOD count x price) - senior/PWD/other discounts
     */
    public static function variance(?EodReport $eod, ?self $cash): ?float
    {
        if (!$eod || !$cash) {
            return null;
        }

        return round($cash->collected() - ($eod->expected_sales - $cash->discounts), 2);
    }

    public function collected(): float
    {
        return $this->cash_on_hand - $this->opening_cash + $this->expenses + $this->ewallet_sales;
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by')->withTrashed();
    }
}
