<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $table = 'branches';
    protected $primaryKey = 'branch_id';
    public $timestamps = false;

    protected $fillable = ['branch_name', 'location', 'description', 'photo', 'is_commissary'];

    protected $casts = ['is_commissary' => 'boolean'];

    /** The branch that is also the commissary (Calauan Plaza): buys from the supplier, marinates, sends to the others. */
    public static function commissary(): ?self
    {
        return static::where('is_commissary', true)->orderBy('branch_id')->first();
    }

    public static function commissaryId(): ?int
    {
        $id = static::where('is_commissary', true)->orderBy('branch_id')->value('branch_id');

        return $id !== null ? (int) $id : null;
    }

    public function production(): HasMany
    {
        return $this->hasMany(Production::class, 'branch_id', 'branch_id');
    }

    public function inventory(): HasMany
    {
        return $this->hasMany(Inventory::class, 'branch_id', 'branch_id');
    }

    public function inventoryLogs(): HasMany
    {
        return $this->hasMany(InventoryLog::class, 'branch_id', 'branch_id');
    }

    public function deliverySchedules(): HasMany
    {
        return $this->hasMany(DeliverySchedule::class, 'branch_id', 'branch_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'branch_id', 'branch_id');
    }

    public function staff(): HasMany
    {
        return $this->hasMany(User::class, 'branch_id', 'branch_id');
    }
}
