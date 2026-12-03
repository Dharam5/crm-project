<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('lead_status', 40)->default('new_lead')->after('stage');
            $table->timestamp('meta_created_time')->nullable();
            $table->string('meta_ad_id', 100)->nullable();
            $table->string('meta_ad_name')->nullable();
            $table->string('meta_adset_id', 100)->nullable();
            $table->string('meta_adset_name')->nullable();
            $table->string('meta_campaign_id', 100)->nullable();
            $table->string('meta_campaign_name')->nullable();
            $table->string('meta_form_id', 100)->nullable();
            $table->string('meta_form_name')->nullable();
            $table->boolean('meta_is_organic')->nullable();
            $table->string('meta_platform', 30)->nullable();
            $table->string('property_requirement', 160)->nullable();
            $table->string('buying_timeframe', 120)->nullable();
            $table->string('meta_sent', 100)->nullable();
            $table->string('meta_queue_status', 40)->nullable();
            $table->string('meta_event_id', 150)->nullable();
            $table->index(['org_id', 'lead_status']);
            $table->index(['meta_ad_id']);
            $table->index(['meta_campaign_id']);
        });

        Schema::create('lead_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->timestamp('changed_at');
            $table->timestamps();
            $table->index(['org_id', 'lead_id', 'changed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_status_histories');
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['org_id', 'lead_status']);
            $table->dropIndex(['meta_ad_id']);
            $table->dropIndex(['meta_campaign_id']);
            $table->dropColumn([
                'lead_status', 'meta_created_time', 'meta_ad_id', 'meta_ad_name',
                'meta_adset_id', 'meta_adset_name', 'meta_campaign_id',
                'meta_campaign_name', 'meta_form_id', 'meta_form_name',
                'meta_is_organic', 'meta_platform', 'property_requirement',
                'buying_timeframe', 'meta_sent', 'meta_queue_status', 'meta_event_id',
            ]);
        });
    }
};
