<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Droit « Exporter » du module Maintenance (Excel et PDF), accordé au seul rôle 1. Idempotente. */
return new class extends Migration
{
    private const SLUG = 'hebergement.maintenance.export';

    public function up(): void
    {
        $module = DB::table('modules')->where('slug', 'hebergement.maintenance')->first();
        if (! $module || DB::table('permissions')->where('slug', self::SLUG)->exists()) {
            return;
        }

        DB::transaction(function () use ($module) {
            $actions = array_values(array_unique([...(json_decode($module->actions ?: '[]', true) ?: []), 'export']));
            DB::table('modules')->where('id', $module->id)->update(['actions' => json_encode($actions), 'updated_at' => now()]);
            $permission = DB::table('permissions')->insertGetId([
                'slug' => self::SLUG, 'module_id' => $module->id,
                'module' => $module->name, 'action' => 'export',
                'name' => 'Exporter les ordres', 'description' => 'Exporter les ordres',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if (DB::table('roles')->where('id', 1)->exists()) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => 1, 'permission_id' => $permission,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Le droit reste : il peut avoir été attribué à des rôles personnalisés.
    }
};
