<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Restaurante: cuenta del sistema dueña de sucursales, usuarios y demás datos de negocio.
 */
class Restaurant extends Model
{
    protected $table = 'restaurants';

    protected $fillable = [
        'name',
        'image',
        'logo',
        'background_color',
        'web',
        'email',
        'activity',
        'status',
        'tax_id',
        'phone',
        'address',
        'options',
        'exchange_rate',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'exchange_rate' => 'decimal:2',
        ];
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }
}
