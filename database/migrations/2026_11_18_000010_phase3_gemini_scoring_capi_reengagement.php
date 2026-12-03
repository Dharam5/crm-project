<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ── 1. Add Gemini config to organizations ──────────────────────
        if (!Schema::hasColumn('organizations', 'gemini_config')) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->json('gemini_config')->nullable()->after('whatsapp_config');
            });
        }

        // ── 2. Lead score signal log ───────────────────────────────────
        if (!Schema::hasTable('lead_score_signals')) {
            Schema::create('lead_score_signals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
                $table->string('signal');           // e.g. phone_verified, meta_lead, budget_match
                $table->integer('points');          // positive or negative
                $table->string('source')->default('auto'); // auto | manual
                $table->timestamps();
                $table->index(['org_id', 'lead_id']);
            });
        }

        // ── 3. Meta CAPI: pixel_id + extra columns ────────────────────
        if (Schema::hasTable('meta_capi_events')) {
            $cols = Schema::getColumnListing('meta_capi_events');
            if (!in_array('pixel_id', $cols)) {
                Schema::table('meta_capi_events', function (Blueprint $table) {
                    $table->string('pixel_id')->nullable()->after('org_id');
                    $table->string('action_source')->default('website')->after('event_name');
                    $table->json('user_data')->nullable()->after('payload');
                    $table->timestamp('next_retry_at')->nullable()->after('sent_at');
                    $table->string('response_message')->nullable()->after('response_code');
                });
            }
        }

        // ── 4. Re-engagement campaigns ────────────────────────────────
        if (!Schema::hasTable('reengagement_campaigns')) {
            Schema::create('reengagement_campaigns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->string('name');
                $table->unsignedInteger('trigger_days')->default(45); // 45 or 60
                $table->string('channel')->default('whatsapp');        // whatsapp | manual
                $table->string('template_name')->nullable();
                $table->text('message_text')->nullable();
                $table->boolean('is_active')->default(true);
                $table->json('stop_conditions')->nullable();
                $table->timestamps();
                $table->index(['org_id', 'is_active']);
            });
        }

        if (!Schema::hasTable('reengagement_executions')) {
            Schema::create('reengagement_executions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->foreignId('campaign_id')->constrained('reengagement_campaigns')->cascadeOnDelete();
                $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
                $table->unsignedInteger('trigger_day');         // 45 or 60
                $table->string('status')->default('sent');       // sent|responded|converted|bounced
                $table->string('wa_message_id')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
                $table->unique(['campaign_id', 'lead_id', 'trigger_day']);
                $table->index(['org_id', 'status']);
            });
        }

        // ── 5. Appointments: missing columns guard ────────────────────
        if (Schema::hasTable('appointments')) {
            $cols = Schema::getColumnListing('appointments');
            if (!in_array('reminder_sent_at', $cols)) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->timestamp('reminder_sent_at')->nullable();
                    $table->unsignedTinyInteger('reschedule_count')->default(0);
                    $table->text('visit_feedback')->nullable();
                });
            }
        }

        // ── 6. No-show recoveries (guard if already created) ──────────
        if (!Schema::hasTable('no_show_recoveries')) {
            Schema::create('no_show_recoveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->foreignId('appointment_id')->constrained('appointments')->cascadeOnDelete();
                $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
                $table->string('channel')->default('whatsapp');
                $table->string('status')->default('sent');
                $table->unsignedTinyInteger('attempt_number')->default(1);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
                $table->index(['org_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reengagement_executions');
        Schema::dropIfExists('reengagement_campaigns');
        Schema::dropIfExists('no_show_recoveries');
        Schema::dropIfExists('lead_score_signals');
    }
};
