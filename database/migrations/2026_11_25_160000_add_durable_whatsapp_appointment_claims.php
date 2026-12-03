<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('appointments')) {
            throw new RuntimeException('appointments table is missing.');
        }

        if (!Schema::hasTable('no_show_recoveries')) {
            throw new RuntimeException('no_show_recoveries table is missing.');
        }

        if (!Schema::hasColumn('no_show_recoveries', 'appointment_id')) {
            throw new RuntimeException('no_show_recoveries.appointment_id is missing.');
        }

        // Refuse to add uniqueness if historical duplicate claims exist.
        $duplicate = DB::table('no_show_recoveries')
            ->select('appointment_id')
            ->whereNotNull('appointment_id')
            ->groupBy('appointment_id')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate) {
            throw new RuntimeException(
                'Duplicate no_show_recoveries found for appointment_id '
                . $duplicate->appointment_id
                . '. Resolve manually; this migration will not delete records.'
            );
        }

        $addStatus = !Schema::hasColumn('appointments', 'reminder_status');
        $addAttemptedAt = !Schema::hasColumn('appointments', 'reminder_attempted_at');

        if ($addStatus || $addAttemptedAt) {
            Schema::table('appointments', function (Blueprint $table) use ($addStatus, $addAttemptedAt) {
                if ($addStatus) {
                    $table->string('reminder_status', 32)->default('pending');
                }

                if ($addAttemptedAt) {
                    $table->timestamp('reminder_attempted_at')->nullable();
                }
            });
        }

        // Preserve the meaning of reminders already recorded as sent.
        if (Schema::hasColumn('appointments', 'reminder_status')
            && Schema::hasColumn('appointments', 'reminder_sent_at')) {
            DB::table('appointments')
                ->whereNotNull('reminder_sent_at')
                ->where('reminder_status', 'pending')
                ->update(['reminder_status' => 'sent']);
        }

        // A single durable recovery claim per appointment.
        $index = DB::select(
            'SHOW INDEX FROM `no_show_recoveries` WHERE `Key_name` = ?',
            ['no_show_recoveries_appointment_id_unique']
        );

        if (!$index) {
            Schema::table('no_show_recoveries', function (Blueprint $table) {
                $table->unique(
                    'appointment_id',
                    'no_show_recoveries_appointment_id_unique'
                );
            });
        }
    }

    public function down(): void
    {
        // Never discard durable delivery history during rollback.
        if (Schema::hasTable('appointments')) {
            $hasReminderStatus = Schema::hasColumn('appointments', 'reminder_status');
            $hasReminderAttemptedAt = Schema::hasColumn('appointments', 'reminder_attempted_at');

            if ($hasReminderStatus || $hasReminderAttemptedAt) {
                $claims = DB::table('appointments')
                    ->where(function ($query) use ($hasReminderStatus, $hasReminderAttemptedAt) {
                        if ($hasReminderAttemptedAt) {
                            $query->whereNotNull('reminder_attempted_at');
                        }

                        if ($hasReminderStatus) {
                            if ($hasReminderAttemptedAt) {
                                $query->orWhereIn('reminder_status', [
                                    'processing', 'sent', 'unknown', 'manual_required',
                                ]);
                            } else {
                                $query->whereIn('reminder_status', [
                                    'processing', 'sent', 'unknown', 'manual_required',
                                ]);
                            }
                        }
                    })
                    ->exists();

                if ($claims) {
                    throw new RuntimeException(
                        'Rollback refused: appointment reminder claim history exists.'
                    );
                }
            }
        }

        if (Schema::hasTable('no_show_recoveries')
            && DB::table('no_show_recoveries')->exists()) {
            throw new RuntimeException(
                'Rollback refused: recovery records exist. Preserve delivery history.'
            );
        }

        if (Schema::hasTable('no_show_recoveries')) {
            $index = DB::select(
                'SHOW INDEX FROM `no_show_recoveries` WHERE `Key_name` = ?',
                ['no_show_recoveries_appointment_id_unique']
            );

            if ($index) {
                Schema::table('no_show_recoveries', function (Blueprint $table) {
                    $table->dropUnique('no_show_recoveries_appointment_id_unique');
                });
            }
        }

        if (Schema::hasTable('appointments')) {
            $dropStatus = Schema::hasColumn('appointments', 'reminder_status');
            $dropAttemptedAt = Schema::hasColumn('appointments', 'reminder_attempted_at');

            if ($dropStatus || $dropAttemptedAt) {
                Schema::table('appointments', function (Blueprint $table) use ($dropStatus, $dropAttemptedAt) {
                    if ($dropAttemptedAt) {
                        $table->dropColumn('reminder_attempted_at');
                    }

                    if ($dropStatus) {
                        $table->dropColumn('reminder_status');
                    }
                });
            }
        }
    }
};
