<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('ai_initial_call_status', 24)->default('pending')->after('lead_status');
            $table->unsignedTinyInteger('ai_initial_call_count')->default(0)->after('ai_initial_call_status');
            $table->timestamp('ai_initial_call_attempted_at')->nullable();
            $table->timestamp('ai_initial_call_started_at')->nullable();
            $table->timestamp('ai_initial_call_completed_at')->nullable();
            $table->string('ai_initial_call_provider_id', 160)->nullable();
            $table->string('ai_initial_call_outcome', 80)->nullable();
            $table->index(['org_id', 'ai_initial_call_status', 'created_at'], 'leads_ai_initial_call_queue_idx');
        });

        DB::statement('ALTER TABLE leads ADD CONSTRAINT leads_ai_initial_call_count_check CHECK (ai_initial_call_count <= 1)');

        // Existing records are historical. Only leads created after this migration are eligible.
        DB::table('leads')->update([
            'ai_initial_call_status' => 'not_applicable',
            'ai_initial_call_count' => 0,
        ]);

        Schema::table('lead_status_histories', function (Blueprint $table) {
            $table->string('change_source', 30)->default('manual');
            $table->text('change_reason')->nullable();
            $table->string('conversation_reference', 160)->nullable();
        });
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE leads DROP CHECK leads_ai_initial_call_count_check');
        Schema::table('lead_status_histories', function (Blueprint $table) {
            $table->dropColumn(['change_source', 'change_reason', 'conversation_reference']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_ai_initial_call_queue_idx');
            $table->dropColumn([
                'ai_initial_call_status', 'ai_initial_call_count',
                'ai_initial_call_attempted_at', 'ai_initial_call_started_at',
                'ai_initial_call_completed_at', 'ai_initial_call_provider_id',
                'ai_initial_call_outcome',
            ]);
        });
    }
};
