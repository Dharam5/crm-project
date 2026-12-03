<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_consents', function (Blueprint $table) {
            $table->text('evidence_reference')->nullable();
            $table->text('evidence_notes')->nullable();
        });

        DB::statement(
            "ALTER TABLE whatsapp_consents MODIFY status VARCHAR(191) NOT NULL DEFAULT 'opted_out'"
        );
    }

    public function down(): void
    {
        throw new RuntimeException(
            'This migration is intentionally irreversible because it adds WhatsApp consent audit evidence.'
        );
    }
};
