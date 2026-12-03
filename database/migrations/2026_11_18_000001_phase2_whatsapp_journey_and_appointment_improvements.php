<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ── WhatsApp Journey Templates ──────────────────────────────────
        // Stores the actual message steps for each journey (Day 0, Day 1, … Day 14)
        if (!Schema::hasTable('automation_journey_steps')) {
            Schema::create('automation_journey_steps', function (Blueprint $table) {
                $table->id();
                $table->foreignId('journey_id')->constrained('automation_journeys')->cascadeOnDelete();
                $table->unsignedInteger('step_number');      // 0 = immediate, 1 = Day 1, etc.
                $table->unsignedInteger('delay_hours')->default(0);
                $table->string('channel')->default('whatsapp'); // whatsapp | sms
                $table->string('template_name')->nullable();    // Meta approved template name
                $table->json('template_params')->nullable();    // Dynamic param mapping
                $table->text('fallback_text')->nullable();      // Plain text fallback
                $table->boolean('requires_opt_in')->default(true);
                $table->boolean('stop_on_reply')->default(true);
                $table->timestamps();
                $table->unique(['journey_id', 'step_number']);
                $table->index(['journey_id', 'step_number']);
            });
        }

        // ── Enrollment step executions (tracks per-lead per-step state) ──
        if (!Schema::hasTable('automation_step_executions')) {
            Schema::create('automation_step_executions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->foreignId('enrollment_id')->constrained('automation_enrollments')->cascadeOnDelete();
                $table->foreignId('step_id')->constrained('automation_journey_steps')->cascadeOnDelete();
                $table->string('status')->default('pending'); // pending|sent|delivered|failed|skipped
                $table->timestamp('scheduled_at');
                $table->timestamp('executed_at')->nullable();
                $table->string('wa_message_id')->nullable();  // Meta message ID after send
                $table->text('error_message')->nullable();
                $table->timestamps();
                $table->index(['org_id', 'status', 'scheduled_at']);
                $table->index('enrollment_id');
            });
        }

        // ── WhatsApp opt-in consent records ────────────────────────────
        if (!Schema::hasTable('whatsapp_consents')) {
            Schema::create('whatsapp_consents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->string('phone', 40);
                $table->string('status')->default('opted_in'); // opted_in|opted_out
                $table->string('source')->nullable();          // meta_lead|manual|form
                $table->timestamp('consented_at')->nullable();
                $table->timestamp('opted_out_at')->nullable();
                $table->timestamps();
                $table->unique(['org_id', 'phone']);
                $table->index(['org_id', 'status']);
            });
        }

        // ── Appointment improvements ────────────────────────────────────
        // Add missing columns if appointments table exists but lacks them
        if (Schema::hasTable('appointments')) {
            $cols = Schema::getColumnListing('appointments');

            if (!in_array('reminder_sent_at', $cols)) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->timestamp('reminder_sent_at')->nullable()->after('recovery_sent_at');
                });
            }
            if (!in_array('reschedule_count', $cols)) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->unsignedTinyInteger('reschedule_count')->default(0)->after('reminder_sent_at');
                });
            }
            if (!in_array('visit_feedback', $cols)) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->text('visit_feedback')->nullable()->after('reschedule_count');
                });
            }
        }

        // ── No-show recovery log ─────────────────────────────────────────
        if (!Schema::hasTable('no_show_recoveries')) {
            Schema::create('no_show_recoveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
                $table->foreignId('appointment_id')->constrained('appointments')->cascadeOnDelete();
                $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
                $table->string('channel');              // whatsapp|manual
                $table->string('status')->default('sent'); // sent|responded|rescheduled|abandoned
                $table->string('attempt_number')->default(1);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('responded_at')->nullable();
                $table->timestamps();
                $table->index(['org_id', 'status']);
            });
        }

        // ── Meta CAPI improvements ───────────────────────────────────────
        if (Schema::hasTable('meta_capi_events')) {
            $cols = Schema::getColumnListing('meta_capi_events');
            if (!in_array('pixel_id', $cols)) {
                Schema::table('meta_capi_events', function (Blueprint $table) {
                    $table->string('pixel_id')->nullable()->after('org_id');
                    $table->string('action_source')->default('website')->after('event_name');
                    $table->json('user_data')->nullable()->after('payload');  // hashed PII
                    $table->timestamp('next_retry_at')->nullable()->after('sent_at');
                    $table->string('response_message')->nullable()->after('response_code');
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('no_show_recoveries');
        Schema::dropIfExists('automation_step_executions');
        Schema::dropIfExists('automation_journey_steps');
        Schema::dropIfExists('whatsapp_consents');
    }
};
