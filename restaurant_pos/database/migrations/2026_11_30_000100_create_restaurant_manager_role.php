<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rol restaurant_manager (manejador de restaurante): cajero que además hace el cierre de caja
 * desde el panel y administra los meseros.
 *
 * Los permisos van listados aquí (no se leen del seeder) para que la migración no cambie si el
 * seeder cambia. Los que falten se crean: en una BD nueva la migración corre antes del seeder.
 * Si el rol ya existe (creado por RolesAndPermissionsSeeder) sólo se le agregan los que le falten.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const ROLE = 'restaurant_manager';

    /** nombre => [etiqueta, módulo] */
    private const PERMISSIONS = [
        // Cajero: vender, abrir y cerrar caja, mesas, clientes y tarjetas
        'pos.access' => ['Entrar al punto de venta', 'Punto de venta'],
        'pos.branches.change' => ['Cambiar de sucursal', 'Punto de venta'],
        'pos.sales.create' => ['Registrar ventas', 'Punto de venta'],
        'pos.sales.view' => ['Ver el histórico de ventas', 'Punto de venta'],
        'pos.sales.print' => ['Reimprimir ventas', 'Punto de venta'],
        'pos.sales.void' => ['Anular ventas', 'Punto de venta'],
        'pos.cash.open' => ['Abrir caja', 'Punto de venta'],
        'pos.cash.close' => ['Hacer el cierre de caja', 'Punto de venta'],
        'pos.expenses.view' => ['Ver ingresos y egresos', 'Punto de venta'],
        'pos.expenses.create' => ['Registrar ingresos y egresos', 'Punto de venta'],
        'pos.tables.view' => ['Ver mesas', 'Punto de venta'],
        'pos.tables.update' => ['Abrir mesas y agregar pedidos', 'Punto de venta'],
        'pos.tables.charge' => ['Cobrar mesas', 'Punto de venta'],
        'pos.tables.transfer' => ['Traspasar mesas', 'Punto de venta'],
        'pos.tables.void' => ['Anular mesas e ítems', 'Punto de venta'],
        'pos.orders.print' => ['Imprimir comandas, precuentas y notas de venta', 'Punto de venta'],
        'pos.customers.view' => ['Buscar clientes', 'Punto de venta'],
        'pos.customers.create' => ['Registrar clientes', 'Punto de venta'],
        'pos.customers.update' => ['Editar clientes', 'Punto de venta'],
        'pos.customers.delete' => ['Eliminar clientes', 'Punto de venta'],
        'pos.products.deactivate' => ['Desactivar productos desde el POS', 'Punto de venta'],
        'pos.products.move' => ['Mover productos de categoría desde el POS', 'Punto de venta'],
        'pos.cards.view' => ['Consultar tarjetas prepago', 'Punto de venta'],
        'pos.cards.consume' => ['Consumir tarjetas prepago', 'Punto de venta'],

        // Panel: cierres de caja y meseros
        'panel.access' => ['Entrar al panel del restaurante', 'Panel'],
        'cash_sessions.view' => ['Ver cierres de caja', 'Caja'],
        'cash_sessions.close' => ['Cerrar cajas abiertas desde el panel', 'Caja'],
        'catalogs.staff.view' => ['Ver: Personal', 'Catálogos'],
        'catalogs.staff.create' => ['Crear: Personal', 'Catálogos'],
        'catalogs.staff.update' => ['Editar: Personal', 'Catálogos'],
    ];

    public function up(): void
    {
        $now = now();

        DB::transaction(function () use ($now) {
            DB::table('permissions')->insertOrIgnore(array_map(
                fn ($name, $data) => [
                    'name' => $name, 'guard_name' => self::GUARD, 'label' => $data[0], 'module' => $data[1],
                    'is_protected' => true, 'created_at' => $now, 'updated_at' => $now,
                ],
                array_keys(self::PERMISSIONS),
                self::PERMISSIONS,
            ));

            DB::table('roles')->insertOrIgnore([
                'name' => self::ROLE, 'guard_name' => self::GUARD, 'label' => 'Manejador de restaurante',
                'description' => 'Vende, hace el cierre de caja y administra los meseros',
                'is_protected' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $roleId = DB::table('roles')->where('name', self::ROLE)->where('guard_name', self::GUARD)->value('id');

            DB::table('role_has_permissions')->insertOrIgnore(
                DB::table('permissions')
                    ->where('guard_name', self::GUARD)
                    ->whereIn('name', array_keys(self::PERMISSIONS))
                    ->pluck('id')
                    ->map(fn ($id) => ['permission_id' => $id, 'role_id' => $roleId])
                    ->all(),
            );
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Borra el rol (sus permisos y asignaciones caen en cascada); los permisos quedan: los usan otros roles
        DB::table('roles')->where('name', self::ROLE)->where('guard_name', self::GUARD)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
