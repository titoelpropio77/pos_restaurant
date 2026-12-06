<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Da al partner (dueño) los permisos de Empresa → Comandas, para que vea y administre las
 * comandas (impresoras) de sus sucursales desde el panel.
 *
 * Los permisos van listados aquí (no se leen del seeder) para que la migración no cambie si el
 * seeder cambia. Los que falten se crean: en una BD nueva la migración corre antes del seeder.
 * Si el rol aún no existe no hace nada: RolesAndPermissionsSeeder lo crea con todos los permisos.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const ROLES = ['partner'];

    /** nombre => etiqueta (módulo «Comandas») */
    private const PERMISSIONS = [
        'print_stations.view' => 'Ver las comandas (impresoras) y probar la impresión',
        'print_stations.create' => 'Registrar comandas',
        'print_stations.update' => 'Editar comandas',
        'print_stations.delete' => 'Eliminar comandas',
    ];

    public function up(): void
    {
        $now = now();

        DB::transaction(function () use ($now) {
            DB::table('permissions')->insertOrIgnore(array_map(
                fn ($name, $label) => [
                    'name' => $name, 'guard_name' => self::GUARD, 'label' => $label, 'module' => 'Comandas',
                    'is_protected' => true, 'created_at' => $now, 'updated_at' => $now,
                ],
                array_keys(self::PERMISSIONS),
                self::PERMISSIONS,
            ));

            $permissionIds = DB::table('permissions')
                ->where('guard_name', self::GUARD)
                ->whereIn('name', array_keys(self::PERMISSIONS))
                ->pluck('id');

            $roleIds = DB::table('roles')
                ->where('guard_name', self::GUARD)
                ->whereIn('name', self::ROLES)
                ->pluck('id');

            DB::table('role_has_permissions')->insertOrIgnore(
                $roleIds->crossJoin($permissionIds)
                    ->map(fn ($pair) => ['role_id' => $pair[0], 'permission_id' => $pair[1]])
                    ->all(),
            );
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Quita sólo la asignación: los permisos los crea y mantiene el seeder
        $permissionIds = DB::table('permissions')
            ->where('guard_name', self::GUARD)
            ->whereIn('name', array_keys(self::PERMISSIONS))
            ->pluck('id');

        $roleIds = DB::table('roles')
            ->where('guard_name', self::GUARD)
            ->whereIn('name', self::ROLES)
            ->pluck('id');

        DB::table('role_has_permissions')
            ->whereIn('role_id', $roleIds)
            ->whereIn('permission_id', $permissionIds)
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
