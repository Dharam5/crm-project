<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointment_events')) {
            return;
        }

        Schema::create('appointment_events', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('org_id');
            $table->unsignedBigInteger('appointment_id');
            $table->unsignedBigInteger('lead_id');

            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_type', 20); // user, ai, system

            $table->string('action', 30); // created, rescheduled, confirmed, completed, cancelled, no_show
            $table->string('source', 30); // manual, ai, system

            // One AI booking event per provider call. NULL for manual events.
            $table->string('source_call_id', 191)->nullable()->unique();

            $table->dateTime('old_starts_at')->nullable();
            $table->dateTime('new_starts_at')->nullable();

            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30)->nullable();

            $table->json('details')->nullable();
            $table->timestamps();

            $table->index(
                ['org_id', 'appointment_id', 'created_at'],
                'appt_events_org_appointment_created_idx'
            );

            $table->index(
                ['org_id', 'lead_id', 'created_at'],
                'appt_events_org_lead_created_idx'
            );
        });
    }

    public function down(): void
    {
        // Audit history is durable business data; never silently discard it.
        if (Schema::hasTable('appointment_events')
            && \Illuminate\Support\Facades\DB::table('appointment_events')->exists()) {
            throw new \RuntimeException(
                'Rollback refused: appointment audit history exists. Preserve these records.'
            );
        }

        Schema::dropIfExists('appointment_events');
    }
};
