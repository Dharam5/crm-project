<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $map = [
            'qualified' => 'qualified',
            'appointment' => 'site_visit_scheduled',
            'proposal' => 'site_visit_completed',
            'won' => 'booked',
            'lost' => 'not_qualified',
        ];

        foreach ($map as $oldStage => $newStatus) {
            DB::table('leads')
                ->where('stage', $oldStage)
                ->where('lead_status', 'new_lead')
                ->update(['lead_status' => $newStatus]);
        }
    }

    public function down(): void
    {
        // Intentionally do not reverse lead statuses; users may have changed them after deployment.
    }
};
