<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('leads', 'score_source')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->string('score_source', 20)
                    ->default('legacy')
                    ->after('score');

                $table->timestamp('score_scored_at')
                    ->nullable()
                    ->after('score_source');

                $table->index(
                    ['org_id', 'score_source', 'id'],
                    'leads_org_score_source_id_idx'
                );
            });
        }

        // Existing non-zero scores are preserved as legacy because
        // their original manual/automatic source cannot be established.
        DB::table('leads')
            ->where('score', 0)
            ->update(['score_source' => 'automatic']);

        DB::table('leads')
            ->where('score', '>', 0)
            ->update(['score_source' => 'legacy']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('leads', 'score_source')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->dropIndex('leads_org_score_source_id_idx');
                $table->dropColumn(['score_source', 'score_scored_at']);
            });
        }
    }
};
