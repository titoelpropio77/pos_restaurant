<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comandas: impresoras de cada sucursal (Caja, Cocina, Barra...) y los productos que salen en cada una.
 * Reemplazan a las 5 estaciones fijas (print_kitchen, print_station_1..4 de branch_products).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->index()->constrained('restaurants')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_default')->default(false)->comment('La comanda Caja: notas de venta, facturas y precuentas');
            $table->string('mode', 10)->default('browser')->comment('browser = diálogo del navegador, network = IP con QZ Tray');
            $table->string('ip_address', 60)->nullable();
            $table->unsignedInteger('port')->default(9100);
            $table->string('printer_name', 120)->nullable()->comment('Impresora instalada para la impresión silenciosa (vacío = predeterminada)');
            $table->boolean('silent')->default(false)->comment('Imprime con QZ Tray sin mostrar el diálogo');
            $table->string('status', 10)->default('ACTIVE');
            $table->timestamps();
            $table->unique(['branch_id', 'name']);
        });

        // Una sola comanda Caja por sucursal
        DB::statement('CREATE UNIQUE INDEX print_stations_one_default_per_branch ON print_stations (branch_id) WHERE is_default');

        Schema::create('print_station_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->index()->constrained('restaurants')->restrictOnDelete();
            $table->foreignId('print_station_id')->constrained('print_stations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unique(['print_station_id', 'product_id']);
            $table->index('product_id');
        });

        $this->convertLegacyColumns();
    }

    /**
     * Caja para cada sucursal y una comanda por estación heredada en uso, con sus productos.
     * Autocontenida (sin clases de la app): las pruebas del sistema administrador también corren estas migraciones.
     * La misma conversión para importaciones posteriores está en App\Support\Legacy\LegacyPrintStations.
     */
    private function convertLegacyColumns(): void
    {
        $columns = ['print_kitchen' => 'Cocina', 'print_station_1' => 'Punto 1', 'print_station_2' => 'Punto 2', 'print_station_3' => 'Punto 3', 'print_station_4' => 'Punto 4'];
        $now = now();
        $station = fn (object $branch, string $name, bool $default) => DB::table('print_stations')->insertGetId([
            'restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'name' => $name, 'is_default' => $default,
            'mode' => 'browser', 'port' => 9100, 'silent' => false, 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach (DB::table('branches')->get(['id', 'restaurant_id']) as $branch) {
            $station($branch, 'Caja', true);

            foreach ($columns as $column => $name) {
                $products = DB::table('branch_products')->where('branch_id', $branch->id)->where($column, 'x')->pluck('product_id');
                if ($products->isEmpty()) {
                    continue;
                }
                $id = $station($branch, $name, false);
                DB::table('print_station_product')->insert($products->unique()->map(fn ($product) => [
                    'restaurant_id' => $branch->restaurant_id, 'print_station_id' => $id, 'product_id' => $product,
                ])->values()->all());
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('print_station_product');
        Schema::dropIfExists('print_stations');
    }
};
