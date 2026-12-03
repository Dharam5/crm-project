<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('no_show_recoveries')) {
            throw new RuntimeException('no_show_recoveries table is missing.');
        }

        $columns = [
            'conversation_id' => !Schema::hasColumn('no_show_recoveries', 'conversation_id'),
            'template_name' => !Schema::hasColumn('no_show_recoveries', 'template_name'),
            'template_language' => !Schema::hasColumn('no_show_recoveries', 'template_language'),
            'attempted_at' => !Schema::hasColumn('no_show_recoveries', 'attempted_at'),
            'provider_message_id' => !Schema::hasColumn('no_show_recoveries', 'provider_message_id'),
            'last_error' => !Schema::hasColumn('no_show_recoveries', 'last_error'),
        ];

        if (in_array(true, $columns, true)) {
            Schema::table('no_show_recoveries', function (Blueprint $table) use ($columns) {
                if ($columns['conversation_id']) {
                    $table->unsignedBigInteger('conversation_id')->nullable();
                }
                if ($columns['template_name']) {
                    $table->string('template_name', 191)->nullable();
                }
                if ($columns['template_language']) {
                    $table->string('template_language', 64)->nullable();
                }
                if ($columns['attempted_at']) {
                    $table->timestamp('attempted_at')->nullable();
                }
                if ($columns['provider_message_id']) {
                    $table->string('provider_message_id', 191)->nullable();
                }
                if ($columns['last_error']) {
                    $table->text('last_error')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('no_show_recoveries') &&
            DB::table('no_show_recoveries')->exists()
        ) {
            throw new RuntimeException(
                'Rollback refused: recovery history exists and must be preserved.'
            );
        }

        $drop = [];
        foreach ([
            'conversation_id',
            'template_name',
            'template_language',
            'attempted_at',
            'provider_message_id',
            'last_error',
        ] as $column) {
            if (Schema::hasColumn('no_show_recoveries', $column)) {
                $drop[] = $column;
            }
        }

        if ($drop) {
            Schema::table('no_show_recoveries', function (Blueprint $table) use ($drop) {
                $table->dropColumn($drop);
            });
        }
    }
};
