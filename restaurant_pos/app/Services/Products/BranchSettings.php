<?php

namespace App\Services\Products;

use App\Http\Controllers\Admin\ProductController;
use App\Models\PrintStation;
use App\Models\PrintStationProduct;
use App\Models\Product;

/**
 * Disponibilidad de un producto por sucursal (branch_products): precio, días y horario, y las comandas de la sucursal
 * donde sale impreso (print_station_product).
 * La usan el formulario de productos y la carga masiva.
 */
class BranchSettings
{
    /**
     * @param  array<int, array{enabled?: bool, sale_price?: mixed, wholesale_price?: mixed, start_time?: ?string,
     *                          end_time?: ?string, expires_on?: ?string, days?: string[], printers?: int[]}>  $branches
     *                                                                                                                   branch_id => configuración
     */
    public static function save(Product $product, array $branches): void
    {
        foreach ($branches as $branchId => $config) {
            $existing = $product->branches()->where('branch_id', $branchId)->first();

            if (empty($config['enabled'])) {
                $existing?->delete();
                static::stations($product, (int) $branchId, []);

                continue;
            }

            $days = $config['days'] ?? [];
            $price = ($config['sale_price'] ?? '') !== '' && $config['sale_price'] !== null ? $config['sale_price'] : $product->sale_price;

            $values = [
                'category_id' => $product->category_id,
                'sale_price' => $price,
                'regular_price' => $price,
                'wholesale_price' => $config['wholesale_price'] ?? null,
                'start_time' => ($config['start_time'] ?? null) ?: '00:00',
                'end_time' => ($config['end_time'] ?? null) ?: '00:00',
                'expires_on' => ($config['expires_on'] ?? null) ?: '2999-12-29',
            ];
            foreach (array_keys(ProductController::DAYS) as $day_code) {
                $values[$day_code] = in_array($day_code, $days, true) ? 'x' : '';
            }

            $product->branches()->updateOrCreate(['branch_id' => $branchId], $values);
            static::stations($product, (int) $branchId, array_map('intval', $config['printers'] ?? []));
        }
    }

    /**
     * Deja el producto sólo en esas comandas de la sucursal (ids que no son de la sucursal se ignoran).
     *
     * @param  int[]  $stationIds
     */
    private static function stations(Product $product, int $branchId, array $stationIds): void
    {
        $ofBranch = PrintStation::where('branch_id', $branchId)->pluck('id');
        $wanted = $ofBranch->intersect($stationIds);

        PrintStationProduct::where('product_id', $product->id)
            ->whereIn('print_station_id', $ofBranch->diff($wanted))
            ->delete();
        foreach ($wanted as $stationId) {
            PrintStationProduct::firstOrCreate(['print_station_id' => $stationId, 'product_id' => $product->id]);
        }
    }
}
