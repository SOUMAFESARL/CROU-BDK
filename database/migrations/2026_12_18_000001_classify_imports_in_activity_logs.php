<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journal d'activité : les imports (filières, départements, procès-verbaux, admissions directes) étaient
 * classés « Création ». Ils reçoivent le type « Import », d'après config/activity_journal.php.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('activity_logs')) {
            return;
        }

        $imports = collect(config('activity_journal.routes', []))
            ->filter(fn (array $definition) => $definition[0] === 'import')
            ->keys()->all();

        if ($imports !== []) {
            DB::table('activity_logs')->where('action', 'create')->whereIn('route_name', $imports)->update(['action' => 'import']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('activity_logs')) {
            DB::table('activity_logs')->where('action', 'import')->update(['action' => 'create']);
        }
    }
};
