<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::dropIfExists('subscription_plans');
        if (Schema::hasColumn('organizations', 'plan')) Schema::table('organizations', fn($t) => $t->dropColumn('plan'));
        $billing = ['subscription_status','trial_ends_at','subscription_ends_at','max_users','monthly_call_limit','calls_used_this_month','usage_reset_at'];
        foreach ($billing as $column) if (Schema::hasColumn('organizations', $column)) Schema::table('organizations', fn($t) => $t->dropColumn($column));
    }
    public function down(): void {
        Schema::table('organizations', function ($t) {
            $t->string('plan')->default('free');
            $t->string('subscription_status')->default('trial');
            $t->timestamp('trial_ends_at')->nullable();
            $t->timestamp('subscription_ends_at')->nullable();
            $t->unsignedInteger('max_users')->default(3);
            $t->unsignedInteger('monthly_call_limit')->default(100);
            $t->unsignedInteger('calls_used_this_month')->default(0);
            $t->timestamp('usage_reset_at')->nullable();
        });
    }
};
