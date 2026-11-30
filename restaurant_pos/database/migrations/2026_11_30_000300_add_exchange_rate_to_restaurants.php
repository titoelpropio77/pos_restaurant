<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * El tipo de cambio pasa a ser un dato del restaurante (se edita en el sistema administrador) y
 * deja de pedirse al ingresar al POS. Cada restaurante parte del último que usó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->decimal('exchange_rate', 9, 2)->default(6.96)->comment('Bs por US$');
        });

        $last = DB::table('user_logins')->where('exchange_rate', '>', 0)
            ->select('restaurant_id', DB::raw('(array_agg(exchange_rate ORDER BY id DESC))[1] AS rate'))
            ->groupBy('restaurant_id')
            ->pluck('rate', 'restaurant_id');

        foreach ($last as $restaurantId => $rate) {
            DB::table('restaurants')->where('id', $restaurantId)->update(['exchange_rate' => $rate]);
        }

        // Ya no se autoriza en la pantalla de ingreso: el permiso queda sin uso
        DB::table('permissions')->where('name', 'pos.exchange_rate.change')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn('exchange_rate');
        });
    }
};
