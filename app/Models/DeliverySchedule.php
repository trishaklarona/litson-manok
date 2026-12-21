<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The weekdays (and time) raw chicken is delivered to a branch. */
class DeliverySchedule extends Model
{
    public const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    protected $table = 'delivery_schedules';
    protected $primaryKey = 'schedule_id';
    public $timestamps = false;

    protected $fillable = ['branch_id', 'day_of_week', 'delivery_time'];
}
