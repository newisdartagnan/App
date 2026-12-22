<?php

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Les droits de la comptabilité, du personnel et de la paie, et les deux
 * fonctions qui les exercent : comptable et gestionnaire du personnel.
 *
 * Seuls les droits nouveaux sont reportés : ce que l'établissement a retiré à
 * un rôle depuis l'écran des permissions reste retiré.
 */
return new class extends Migration
{
    private const NOUVEAUX = ['compta.view', 'compta.ecrire', 'personnel.manage', 'paie.preparer', 'paie.valider'];

    private const ROLES = ['comptable', 'gestionnaire_rh'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (RolePermissionSeeder::PERMISSIONS as $nom) {
            Permission::firstOrCreate(['name' => $nom, 'guard_name' => 'web']);
        }

        foreach (RolePermissionSeeder::rolesEtDroits() as $nom => $droits) {
            $role = Role::where(['name' => $nom, 'guard_name' => 'web'])->first();
            $cree = ! $role;
            // Un rôle que le site aurait déjà créé sous ce nom garde ses droits.
            $role ??= Role::create(['name' => $nom, 'guard_name' => 'web']);
            $role->givePermissionTo($cree && in_array($nom, self::ROLES, true)
                ? $droits
                : array_values(array_intersect($droits, self::NOUVEAUX)));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::whereIn('name', self::NOUVEAUX)->where('guard_name', 'web')->delete();
        // Les rôles restent : des agents les portent peut-être.
    }
};
