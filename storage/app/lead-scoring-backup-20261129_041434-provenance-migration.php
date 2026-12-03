<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function hasIndex(string $name): bool
    {
        return !empty(DB::select(
            'SHOW INDEX FROM leads WHERE Key_name = ?',
            [$name]
        ));
    }

    public function up(): void
    {
        $newSourceColumn = false;

        if (!Schema::hasColumn('leads', 'score_source')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->string('score_source', 20)
                    ->default('legacy')
                    ->after('score');
            });
            $newSourceColumn = true;
        }

        if (!Schema::hasColumn('leads', 'score_scored_at')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->timestamp('score_scored_at')
                    ->nullable()
                    ->after('score_source');
            });
        }

        if (!$this->hasIndex('leads_score_source_scored_at_id_idx')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->index(
                    ['score_source', 'score_scored_at', 'id'],
                    'leads_score_source_scored_at_id_idx'
                );
            });
        }

        if ($newSourceColumn) {
            DB::table('leads')
                ->where('score', 0)
                ->update(['score_source' => 'automatic']);

            DB::table('leads')
                ->where('score', '>', 0)
                ->update(['score_source' => 'legacy']);
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('leads_score_source_scored_at_id_idx')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->dropIndex('leads_score_source_scored_at_id_idx');
            });
        }

        $columns = [];
        if (Schema::hasColumn('leads', 'score_source')) {
            $columns[] = 'score_source';
        }
        if (Schema::hasColumn('leads', 'score_scored_at')) {
            $columns[] = 'score_scored_at';
        }

        if ($columns) {
            Schema::table('leads', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
