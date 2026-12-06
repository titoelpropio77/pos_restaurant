<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Comanda: una impresora de la sucursal. La comanda Caja (is_default) imprime notas de venta, facturas y
 * precuentas; las demás reciben los productos que se les asignan.
 *
 * Modos: browser imprime desde el navegador de la caja (con diálogo, o silenciosa con QZ Tray en una impresora
 * instalada); network envía el ticket en ESC/POS a la IP de la impresora a través de QZ Tray.
 */
class PrintStation extends Model
{
    use BelongsToRestaurant;

    public const DEFAULT_NAME = 'Caja';

    public const MODES = ['browser' => 'Normal (navegador)', 'network' => 'IP (QZ Tray)'];

    protected $table = 'print_stations';

    protected $fillable = [
        'branch_id',
        'name',
        'mode',
        'ip_address',
        'port',
        'printer_name',
        'silent',
        'status',
    ];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'silent' => 'boolean', 'port' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(PrintStationProduct::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'ACTIVE');
    }

    public function isNetwork(): bool
    {
        return $this->mode === 'network';
    }

    /** Las de IP siempre salen sin diálogo; las del navegador, sólo si se marcó la impresión silenciosa. */
    public function isSilent(): bool
    {
        return $this->isNetwork() || $this->silent;
    }

    /**
     * Comanda Caja de la sucursal; se crea si no existe (sucursales nuevas o creadas desde el sistema administrador).
     */
    public static function defaultFor(Branch $branch): self
    {
        return static::where('branch_id', $branch->id)->where('is_default', true)->first()
            ?? tap(new static(['branch_id' => $branch->id, 'name' => self::DEFAULT_NAME, 'mode' => 'browser', 'status' => 'ACTIVE']), function (self $station) use ($branch) {
                $station->forceFill(['is_default' => true, 'restaurant_id' => $branch->restaurant_id])->save();
            });
    }
}
