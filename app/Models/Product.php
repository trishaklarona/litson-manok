<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Sellable sizes: whole and half litson manok, with the current price. */
class Product extends Model
{
    protected $table = 'products';
    protected $primaryKey = 'product_id';
    public $timestamps = false;

    protected $fillable = ['code', 'product_name', 'chicken_equiv', 'price', 'updated_at', 'updated_by'];

    protected $casts = ['price' => 'float', 'chicken_equiv' => 'float', 'updated_at' => 'datetime'];

    /** Current prices keyed by code, e.g. ['whole' => 350.0, 'half' => 180.0]. */
    public static function prices(): array
    {
        $prices = static::pluck('price', 'code')->map(fn ($p) => (float) $p)->all();

        return ['whole' => $prices['whole'] ?? 0.0, 'half' => $prices['half'] ?? 0.0];
    }
}
