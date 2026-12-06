<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;

/**
 * Ticket en la cola de impresión de una sucursal (ver App\Services\Printing\PrintQueue).
 */
class PrintJob extends Model
{
    use BelongsToRestaurant;

    public const PENDING = 'pending';

    public const PRINTING = 'printing';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'branch_id',
        'print_station_id',
        'user_id',
        'station_name',
        'mode',
        'host',
        'port',
        'printer_name',
        'width',
        'payload',
        'status',
        'error',
        'claimed_at',
        'printed_at',
    ];

    protected function casts(): array
    {
        return ['port' => 'integer', 'width' => 'integer', 'claimed_at' => 'datetime', 'printed_at' => 'datetime'];
    }
}
