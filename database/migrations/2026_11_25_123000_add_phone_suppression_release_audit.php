<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_call_suppressions', function (Blueprint $table) {
            $table->foreignId('released_by')->nullable()
                ->after('released_at')->constrained('users')->nullOnDelete();

            $table->text('release_notes')->nullable()->after('released_by');
        });
    }

    public function down(): void
    {
        Schema::table('phone_call_suppressions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('released_by');
            $table->dropColumn('release_notes');
        });
    }
};
