<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            ALTER TABLE phone_call_suppressions
            ADD COLUMN active_phone VARCHAR(40)
            GENERATED ALWAYS AS (
                CASE WHEN is_active = 1 THEN phone ELSE NULL END
            ) PERSISTENT
        ");

        DB::statement("
            CREATE UNIQUE INDEX phone_suppression_active_unique
            ON phone_call_suppressions (org_id, active_phone)
        ");
    }

    public function down(): void
    {
        DB::statement("
            DROP INDEX phone_suppression_active_unique
            ON phone_call_suppressions
        ");

        DB::statement("
            ALTER TABLE phone_call_suppressions
            DROP COLUMN active_phone
        ");
    }
};
