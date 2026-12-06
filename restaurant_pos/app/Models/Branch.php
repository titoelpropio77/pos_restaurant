<?php

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Sucursal / local del restaurante.
 */
class Branch extends Model
{
    use BelongsToRestaurant;

    protected $table = 'branches';

    protected $fillable = [
        'name',
        'address',
        'phone',
        'status',
        'city_id',
        'counter',
        'print_ip',
        'paper_width',
    ];

    protected function casts(): array
    {
        return ['is_main' => 'boolean'];
    }

    protected static function booted(): void
    {
        // Toda sucursal nace con su comanda Caja
        static::created(fn (Branch $branch) => PrintStation::defaultFor($branch));
    }

    public function printStations(): HasMany
    {
        return $this->hasMany(PrintStation::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function authorizations(): HasMany
    {
        return $this->hasMany(BillingAuthorization::class);
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    public function diningTables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function sequences(): HasMany
    {
        return $this->hasMany(InvoiceSequence::class);
    }

    public function productsBranch(): HasMany
    {
        return $this->hasMany(BranchProduct::class);
    }

    /**
     * Identificador del link público del menú digital. Las sucursales creadas desde el sistema
     * administrador no lo traen: se genera la primera vez que se pide.
     */
    public function menuToken(): string
    {
        if (! $this->menu_token) {
            $this->menu_token = Str::random(12);
            $this->saveQuietly();
        }

        return $this->menu_token;
    }
}
