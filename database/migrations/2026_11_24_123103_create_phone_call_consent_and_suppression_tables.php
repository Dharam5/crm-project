<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_call_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->string('phone', 40);
            $table->string('status')->default('pending'); // pending|consented|revoked
            $table->string('source')->nullable(); // web_form|manual_evidence|recorded_call|other
            $table->text('evidence_reference')->nullable();
            $table->text('evidence_notes')->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['org_id', 'lead_id', 'status'], 'phone_consent_lead_status_idx');
            $table->index(['org_id', 'phone', 'status'], 'phone_consent_phone_status_idx');
        });

        Schema::create('phone_call_suppressions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('phone', 40);
            $table->string('reason'); // customer_opt_out|internal_dnd|regulatory_dnd|other
            $table->string('source')->nullable();
            $table->text('evidence_reference')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('suppressed_at')->useCurrent();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['org_id', 'phone', 'is_active'], 'phone_suppression_lookup_idx');
            $table->index(['org_id', 'reason', 'is_active'], 'phone_suppression_reason_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_call_suppressions');
        Schema::dropIfExists('phone_call_consents');
    }
};
