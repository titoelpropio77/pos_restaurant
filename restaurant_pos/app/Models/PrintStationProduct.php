<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Producto que sale impreso en una comanda.
 */
class PrintStationProduct extends Model
{
    use BelongsToRestaurant;

    public $timestamps = false;

    protected $table = 'print_station_product';

    protected $fillable = ['print_station_id', 'product_id'];

    public function station(): BelongsTo
    {
        return $this->belongsTo(PrintStation::class, 'print_station_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
