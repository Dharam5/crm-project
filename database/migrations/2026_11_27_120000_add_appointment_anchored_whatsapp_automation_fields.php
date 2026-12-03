<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Journey step scheduling:
         * enrollment = relative to enrollment time
         * appointment = relative to the active appointment start
         */
        if (Schema::hasTable('automation_journey_steps')) {
            Schema::table('automation_journey_steps', function (Blueprint $table) {
                if (!Schema::hasColumn('automation_journey_steps', 'schedule_anchor')) {
                    $table->string('schedule_anchor', 24)
                        ->default('enrollment');
                }

                if (!Schema::hasColumn('automation_journey_steps', 'appointment_offset_minutes')) {
                    $table->integer('appointment_offset_minutes')->nullable();
                }
            });
        }

        /*
         * Link each execution to the appointment that determined its timing.
         * Deliberately no foreign key: tenant-safe application validation
         * controls appointment ownership and lifecycle.
         */
        if (Schema::hasTable('automation_step_executions')) {
            Schema::table('automation_step_executions', function (Blueprint $table) {
                if (!Schema::hasColumn('automation_step_executions', 'appointment_id')) {
                    $table->unsignedBigInteger('appointment_id')->nullable();
                    $table->index(
                        'appointment_id',
                        'automation_step_exec_appointment_idx'
                    );
                }
            });
        }

        /*
         * Independent durable claims for the 24-hour and 3-hour reminders.
         * Legacy reminder fields remain untouched.
         */
        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                if (!Schema::hasColumn('appointments', 'reminder_24h_status')) {
                    $table->string('reminder_24h_status', 20)->default('pending');
                }

                if (!Schema::hasColumn('appointments', 'reminder_24h_attempted_at')) {
                    $table->timestamp('reminder_24h_attempted_at')->nullable();
                }

                if (!Schema::hasColumn('appointments', 'reminder_24h_sent_at')) {
                    $table->timestamp('reminder_24h_sent_at')->nullable();
                }

                if (!Schema::hasColumn('appointments', 'reminder_3h_status')) {
                    $table->string('reminder_3h_status', 20)->default('pending');
                }

                if (!Schema::hasColumn('appointments', 'reminder_3h_attempted_at')) {
                    $table->timestamp('reminder_3h_attempted_at')->nullable();
                }

                if (!Schema::hasColumn('appointments', 'reminder_3h_sent_at')) {
                    $table->timestamp('reminder_3h_sent_at')->nullable();
                }
            });

            // Preserve existing successful reminder claims as 24-hour sends.
            if (
                Schema::hasColumn('appointments', 'reminder_sent_at') &&
                Schema::hasColumn('appointments', 'reminder_24h_sent_at')
            ) {
                DB::table('appointments')
                    ->whereNotNull('reminder_sent_at')
                    ->update([
                        'reminder_24h_status' => 'sent',
                        'reminder_24h_sent_at' => DB::raw('reminder_sent_at'),
                    ]);
            }

            if (
                Schema::hasColumn('appointments', 'reminder_attempted_at') &&
                Schema::hasColumn('appointments', 'reminder_24h_attempted_at')
            ) {
                DB::table('appointments')
                    ->whereNotNull('reminder_attempted_at')
                    ->whereNull('reminder_24h_attempted_at')
                    ->update([
                        'reminder_24h_attempted_at' => DB::raw('reminder_attempted_at'),
                    ]);
            }

            if (
                Schema::hasColumn('appointments', 'reminder_status') &&
                Schema::hasColumn('appointments', 'reminder_sent_at')
            ) {
                DB::table('appointments')
                    ->where('reminder_status', 'sent')
                    ->whereNull('reminder_sent_at')
                    ->update([
                        'reminder_24h_status' => 'sent',
                    ]);
            }
        }

        /*
         * An old reminder attempt without confirmed delivery is ambiguous.
         * Preserve it as unknown so it cannot be retried automatically.
         */
        if (
            Schema::hasColumn('appointments', 'reminder_attempted_at') &&
            Schema::hasColumn('appointments', 'reminder_sent_at') &&
            Schema::hasColumn('appointments', 'reminder_status') &&
            Schema::hasColumn('appointments', 'reminder_24h_status')
        ) {
            DB::table('appointments')
                ->whereNotNull('reminder_attempted_at')
                ->whereNull('reminder_sent_at')
                ->where(function ($query) {
                    $query->whereNull('reminder_status')
                        ->orWhere('reminder_status', '!=', 'sent');
                })
                ->update(['reminder_24h_status' => 'unknown']);
        }
        /*
         * Only manual No Show events created after this migration may be
         * considered by the new recovery processor. Historical events are
         * deliberately outside the activation window.
         */
        if (
            Schema::hasTable('organizations') &&
            !Schema::hasColumn('organizations', 'manual_no_show_recovery_enabled_at')
        ) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->timestamp('manual_no_show_recovery_enabled_at')->nullable();
            });

            DB::table('organizations')->update([
                'manual_no_show_recovery_enabled_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('organizations') &&
            Schema::hasColumn('organizations', 'manual_no_show_recovery_enabled_at')
        ) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->dropColumn('manual_no_show_recovery_enabled_at');
            });
        }

        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                foreach ([
                    'reminder_24h_status',
                    'reminder_24h_attempted_at',
                    'reminder_24h_sent_at',
                    'reminder_3h_status',
                    'reminder_3h_attempted_at',
                    'reminder_3h_sent_at',
                ] as $column) {
                    if (Schema::hasColumn('appointments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (
            Schema::hasTable('automation_step_executions') &&
            Schema::hasColumn('automation_step_executions', 'appointment_id')
        ) {
            Schema::table('automation_step_executions', function (Blueprint $table) {
                $table->dropIndex('automation_step_exec_appointment_idx');
                $table->dropColumn('appointment_id');
            });
        }

        if (Schema::hasTable('automation_journey_steps')) {
            Schema::table('automation_journey_steps', function (Blueprint $table) {
                foreach ([
                    'schedule_anchor',
                    'appointment_offset_minutes',
                ] as $column) {
                    if (Schema::hasColumn('automation_journey_steps', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
