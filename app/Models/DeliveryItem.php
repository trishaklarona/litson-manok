<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryItem extends Model
{
    protected $table = 'delivery_items';
    protected $primaryKey = 'delivery_item_id';
    public $timestamps = false;

    protected $fillable = ['delivery_id', 'item_name', 'qty_sent', 'qty_received'];
}
