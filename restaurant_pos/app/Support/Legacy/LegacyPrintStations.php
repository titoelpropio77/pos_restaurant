<?php

namespace App\Support\Legacy;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Pasa las 5 estaciones fijas heredadas (columnas print_kitchen, print_station_1..4 de branch_products, con "x")
 * a comandas registradas: crea la comanda Caja de cada sucursal y una comanda por estación usada, con sus productos.
 * Se puede correr varias veces: no duplica nada. Recorre todos los restaurantes (no pasa por el scope).
 * La migración create_print_stations_tables hace lo mismo al instalarse; ésta la usa la importación legacy.
 */
class LegacyPrintStations
{
    /** Columna heredada => nombre de la comanda. */
    public const COLUMNS = [
        'print_kitchen' => 'Cocina',
        'print_station_1' => 'Punto 1',
        'print_station_2' => 'Punto 2',
        'print_station_3' => 'Punto 3',
        'print_station_4' => 'Punto 4',
    ];

    public static function convert(?Connection $db = null): void
    {
        $db ??= DB::connection();
        $now = now();

        foreach ($db->table('branches')->get(['id', 'restaurant_id']) as $branch) {
            static::station($db, $branch, 'Caja', true, $now);

            foreach (self::COLUMNS as $column => $name) {
                $products = $db->table('branch_products')
                    ->where('branch_id', $branch->id)
                    ->where($column, 'x')
                    ->pluck('product_id');

                if ($products->isEmpty()) {
                    continue;
                }

                $stationId = static::station($db, $branch, $name, false, $now);
                $db->table('print_station_product')->insertOrIgnore($products->map(fn ($id) => [
                    'restaurant_id' => $branch->restaurant_id,
                    'print_station_id' => $stationId,
                    'product_id' => $id,
                ])->all());
            }
        }
    }

    private static function station(Connection $db, object $branch, string $name, bool $default, mixed $now): int
    {
        $query = $db->table('print_stations')->where('branch_id', $branch->id);
        $existing = $default ? (clone $query)->where('is_default', true)->value('id') : (clone $query)->where('name', $name)->value('id');

        return $existing ?? $db->table('print_stations')->insertGetId([
            'restaurant_id' => $branch->restaurant_id,
            'branch_id' => $branch->id,
            'name' => $name,
            'is_default' => $default,
            'mode' => 'browser',
            'port' => 9100,
            'silent' => false,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
