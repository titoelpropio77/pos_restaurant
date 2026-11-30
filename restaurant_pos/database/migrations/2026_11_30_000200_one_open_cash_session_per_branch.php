<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La caja pasa a ser de la sucursal: una sola abierta por sucursal, en la que venden todos sus
 * cajeros (antes había una por punto de venta).
 *
 * Si una sucursal tiene varias cajas abiertas se fusionan en la más antigua: suma los montos
 * iniciales y recibe sus ventas y movimientos; así el esperado del cierre incluye todo el efectivo.
 * No se puede fallar aquí: el contenedor corre las migraciones al arrancar.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $duplicated = DB::table('cash_sessions')->where('status', 'OPEN')
                ->groupBy('branch_id')->havingRaw('count(*) > 1')->pluck('branch_id');

            foreach ($duplicated as $branchId) {
                $sessions = DB::table('cash_sessions')->where('status', 'OPEN')->where('branch_id', $branchId)
                    ->orderBy('opened_at')->orderBy('id')->lockForUpdate()->get();
                $keep = $sessions->shift();
                $ids = $sessions->pluck('id')->all();

                foreach (['sales', 'expenses'] as $table) {
                    DB::table($table)->whereIn('cash_session_id', $ids)->update(['cash_session_id' => $keep->id]);
                }

                DB::table('cash_sessions')->where('id', $keep->id)->update([
                    'opening_amount' => round((float) $keep->opening_amount + $sessions->sum(fn ($s) => (float) $s->opening_amount), 2),
                    'updated_at' => now(),
                ]);
                DB::table('cash_sessions')->whereIn('id', $ids)->delete();
            }

            DB::statement('DROP INDEX IF EXISTS cash_sessions_one_open');
            DB::statement("CREATE UNIQUE INDEX cash_sessions_one_open ON cash_sessions (branch_id) WHERE status = 'OPEN'");
        });
    }

    public function down(): void
    {
        // Las cajas fusionadas no se separan: vuelve sólo la regla de una abierta por punto de venta
        DB::statement('DROP INDEX IF EXISTS cash_sessions_one_open');
        DB::statement("CREATE UNIQUE INDEX cash_sessions_one_open ON cash_sessions (point_of_sale_id) WHERE status = 'OPEN'");
    }
};
