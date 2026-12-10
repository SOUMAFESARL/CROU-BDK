<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $slug = 'parametrage.referentiels';
        $name = 'Référentiels généraux';
        $moduleId = DB::table('modules')->where('slug', $slug)->value('id');

        if ($moduleId === null) {
            return;
        }

        $permissions = array_map(fn (string $action) => $slug.'.'.$action, ['view', 'create', 'update', 'delete']);

        DB::transaction(function () use ($moduleId, $name, $permissions) {
            DB::table('modules')->where('id', $moduleId)->update([
                'name' => $name,
                'updated_at' => now(),
            ]);

            DB::table('permissions')->whereIn('slug', $permissions)->update([
                'module_id' => $moduleId,
                'module' => $name,
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        // Conserver le rattachement correct et les affectations aux rôles.
    }
};

