<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuenta compartida persistente y exacta a 2 decimales.
 *
 * - dining_tables.split_state: partes en que se divide la mesa y partes ya cobradas, para que
 *   el cobro continúe aunque se cierre el modal o se cambie de caja.
 * - table_orders.pending_amount: lo que falta cobrar del ítem en Bs. Una cantidad de 2 decimales
 *   no siempre representa la parte exacta (0.5 entre 4 = 0.125), así que el monto se lleva aparte.
 *   Nulo significa cantidad × precio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->json('split_state')->nullable()->comment('Cuenta compartida en curso: partes y partes cobradas');
        });

        Schema::table('table_orders', function (Blueprint $table) {
            $table->decimal('pending_amount', 12, 2)->nullable()->comment('Saldo en Bs del ítem tras cobros parciales; nulo = cantidad × precio');
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropColumn('split_state');
        });

        Schema::table('table_orders', function (Blueprint $table) {
            $table->dropColumn('pending_amount');
        });
    }
};
