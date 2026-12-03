<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Convert parent tables before their dependent tables.
        // ALTER TABLE preserves existing rows.
        $tables = [
            'automation_journeys',
            'automation_journey_steps',
            'automation_enrollments',
            'automation_step_executions',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::statement("ALTER TABLE `{$table}` ENGINE=InnoDB");
            }
        }

        if (!Schema::hasTable('automation_journey_steps')) {
            throw new RuntimeException(
                'automation_journey_steps table is missing.'
            );
        }

        $addPath = !Schema::hasColumn('automation_journey_steps', 'media_path');
        $addType = !Schema::hasColumn('automation_journey_steps', 'media_type');
        $addName = !Schema::hasColumn('automation_journey_steps', 'media_original_name');
        $addMime = !Schema::hasColumn('automation_journey_steps', 'media_mime_type');
        $addSize = !Schema::hasColumn('automation_journey_steps', 'media_size');

        if ($addPath || $addType || $addName || $addMime || $addSize) {
            Schema::table('automation_journey_steps', function (Blueprint $table) use (
                $addPath,
                $addType,
                $addName,
                $addMime,
                $addSize
            ) {
                if ($addPath) {
                    $table->string('media_path', 255)->nullable();
                }

                if ($addType) {
                    $table->string('media_type', 20)->nullable();
                }

                if ($addName) {
                    $table->string('media_original_name', 255)->nullable();
                }

                if ($addMime) {
                    $table->string('media_mime_type', 120)->nullable();
                }

                if ($addSize) {
                    $table->unsignedBigInteger('media_size')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('automation_journey_steps')) {
            return;
        }

        $columns = [
            'media_path',
            'media_type',
            'media_original_name',
            'media_mime_type',
            'media_size',
        ];

        $existing = array_values(array_filter(
            $columns,
            fn ($column) => Schema::hasColumn(
                'automation_journey_steps',
                $column
            )
        ));

        if ($existing) {
            Schema::table('automation_journey_steps', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }

        // Intentionally keep InnoDB. Do not downgrade table engines.
    }
};
