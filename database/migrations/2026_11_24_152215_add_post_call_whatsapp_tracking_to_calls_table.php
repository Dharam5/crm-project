<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->string('post_call_whatsapp_status', 20)->default('historical');
            $table->timestamp('post_call_whatsapp_attempted_at')->nullable();
            $table->foreignId('post_call_whatsapp_message_id')->nullable()
                ->constrained('whatsapp_messages')->nullOnDelete();
            $table->text('post_call_whatsapp_error')->nullable();
            $table->index(['org_id', 'post_call_whatsapp_status'], 'calls_org_post_call_wa_status_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropIndex('calls_org_post_call_wa_status_idx');
            $table->dropConstrainedForeignId('post_call_whatsapp_message_id');
            $table->dropColumn(['post_call_whatsapp_status', 'post_call_whatsapp_attempted_at', 'post_call_whatsapp_error']);
        });
    }
};
