<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reengagement_executions', function (Blueprint $table) {
            $table->foreignId('assigned_to')
                ->nullable()
                ->after('lead_id')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('task_due_at')->nullable();
            $table->string('task_status')->nullable();
            $table->timestamp('task_completed_at')->nullable();

            $table->foreignId('task_completed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('task_notes')->nullable();

            $table->index(
                ['org_id', 'task_status', 'task_due_at'],
                'reengagement_tasks_dashboard_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('reengagement_executions', function (Blueprint $table) {
            $table->dropIndex('reengagement_tasks_dashboard_index');
            $table->dropForeign(['assigned_to']);
            $table->dropForeign(['task_completed_by']);

            $table->dropColumn([
                'assigned_to',
                'task_due_at',
                'task_status',
                'task_completed_at',
                'task_completed_by',
                'task_notes',
            ]);
        });
    }
};
