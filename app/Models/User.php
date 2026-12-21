<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    // A deleted account cannot log in and is hidden from lists, but old records keep its name
    use SoftDeletes;

    /** Every [table, column] that remembers which user did something. */
    public const RECORD_COLUMNS = [
        ['production', 'recorded_by'], ['inventory_log', 'used_by'], ['inventory_requests', 'requested_by'],
        ['inventory_requests', 'reviewed_by'], ['eod_reports', 'submitted_by'], ['cash_reports', 'submitted_by'],
        ['deliveries', 'dispatched_by'], ['deliveries', 'received_by'], ['deliveries', 'cancelled_by'],
        ['stock_adjustments', 'adjusted_by'], ['commissary_purchases', 'recorded_by'], ['price_history', 'changed_by'],
        ['products', 'updated_by'],
    ];

    protected $fillable = ['name', 'username', 'password', 'role', 'branch_id', 'is_active', 'last_login_at', 'last_seen_at', 'access_reviewed_at'];

    protected $hidden = ['password', 'remember_token'];

    /** New accounts are active unless the owner switches them off. */
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'password' => 'hashed', 'is_active' => 'boolean',
            'last_login_at' => 'datetime', 'last_seen_at' => 'datetime', 'access_reviewed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id', 'branch_id');
    }

    public function activity(): HasMany
    {
        return $this->hasMany(LoginActivity::class, 'user_id');
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    /** Owners can work on every branch. Staff only on the branch the owner assigned to them. */
    public function canAccessBranch(int $branchId): bool
    {
        return $this->isOwner() || ($this->branch_id !== null && (int) $this->branch_id === $branchId);
    }

    /** True if any production, stock, EOD, cash, delivery or price record was made by this account. */
    public function hasRecords(): bool
    {
        foreach (self::RECORD_COLUMNS as [$table, $column]) {
            if (DB::table($table)->where($column, $this->id)->exists()) {
                return true;
            }
        }

        return false;
    }
}
