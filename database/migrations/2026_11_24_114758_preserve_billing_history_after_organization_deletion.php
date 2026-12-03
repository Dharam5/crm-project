<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'subscription_payments',
            'organization_subscription_events',
            'package_upgrade_requests',
            'platform_audit_logs',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('organization_name_snapshot')->nullable();
            });
        }

        foreach ([
            'subscription_payments',
            'organization_subscription_events',
            'package_upgrade_requests',
            'platform_audit_logs',
        ] as $tableName) {
            DB::table($tableName)
                ->join('organizations', $tableName . '.org_id', '=', 'organizations.id')
                ->update([
                    $tableName . '.organization_name_snapshot' => DB::raw('organizations.name'),
                ]);
        }

        foreach ([
            'subscription_payments',
            'organization_subscription_events',
            'package_upgrade_requests',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['org_id']);
                $table->unsignedBigInteger('org_id')->nullable()->change();
                $table->foreign('org_id')
                    ->references('id')
                    ->on('organizations')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'subscription_payments',
            'organization_subscription_events',
            'package_upgrade_requests',
            'platform_audit_logs',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('organization_name_snapshot');
            });
        }

        // Keep org_id nullable with nullOnDelete.
        // Historical rows may already have no matching organization.
    }
};
