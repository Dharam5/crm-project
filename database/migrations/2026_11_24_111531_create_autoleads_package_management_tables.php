<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_packages', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('features');
            $table->decimal('monthly_price', 12, 2)->nullable();
            $table->decimal('annual_price', 12, 2)->nullable();
            $table->string('currency', 3)->default('INR');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $common = [
            'meta_lead_integration' => true,
            'lead_inbox' => true,
            'team_follow_up' => true,
        ];

        $growth = array_merge($common, [
            'ai_calling' => false,
            'call_recording_summary' => false,
            'whatsapp_integration' => false,
            'whatsapp_inbox' => false,
            'post_call_whatsapp' => false,
            'whatsapp_journeys' => false,
            'whatsapp_ai_replies' => false,
            'appointment_whatsapp_reminders' => false,
            'missed_visit_whatsapp_recovery' => false,
            'whatsapp_reengagement' => false,
        ]);

        $scale = array_merge($common, [
            'ai_calling' => true,
            'call_recording_summary' => true,
            'whatsapp_integration' => true,
            'whatsapp_inbox' => true,
            'post_call_whatsapp' => true,
            'whatsapp_journeys' => false,
            'whatsapp_ai_replies' => false,
            'appointment_whatsapp_reminders' => false,
            'missed_visit_whatsapp_recovery' => false,
            'whatsapp_reengagement' => false,
        ]);

        $pro = array_merge($common, [
            'ai_calling' => true,
            'call_recording_summary' => true,
            'whatsapp_integration' => true,
            'whatsapp_inbox' => true,
            'post_call_whatsapp' => true,
            'whatsapp_journeys' => true,
            'whatsapp_ai_replies' => true,
            'appointment_whatsapp_reminders' => true,
            'missed_visit_whatsapp_recovery' => true,
            'whatsapp_reengagement' => true,
        ]);

        $now = now();

        DB::table('subscription_packages')->insert([
            [
                'slug' => 'growth',
                'name' => 'Growth',
                'description' => 'Meta lead integration, lead inbox and team follow-up.',
                'features' => json_encode($growth),
                'currency' => 'INR',
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'scale',
                'name' => 'Scale',
                'description' => 'Growth features plus AI calling and one-time post-call WhatsApp.',
                'features' => json_encode($scale),
                'currency' => 'INR',
                'is_active' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'slug' => 'autolead-pro',
                'name' => 'AUTOLEAD PRO',
                'description' => 'Complete AI calling and WhatsApp automation suite.',
                'features' => json_encode($pro),
                'currency' => 'INR',
                'is_active' => true,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::create('organization_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('package_id')->constrained('subscription_packages')->restrictOnDelete();
            $table->string('status')->default('active');
            $table->string('billing_cycle')->default('monthly');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->decimal('agreed_price', 12, 2)->nullable();
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->string('currency', 3)->default('INR');
            $table->text('notes')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'expires_at'], 'org_sub_status_expiry_idx');
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('organization_subscriptions')->nullOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('subscription_packages')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('INR');
            $table->string('payment_method')->default('other');
            $table->string('status')->default('pending');
            $table->string('reference')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['org_id', 'status'], 'sub_pay_org_status_idx');
            $table->index(['org_id', 'paid_at'], 'sub_pay_org_paid_idx');
        });

        Schema::create('organization_subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('organization_subscriptions')->nullOnDelete();
            $table->foreignId('from_package_id')->nullable()->constrained('subscription_packages')->nullOnDelete();
            $table->foreignId('to_package_id')->nullable()->constrained('subscription_packages')->nullOnDelete();
            $table->string('event_type');
            $table->string('billing_cycle')->nullable();
            $table->decimal('price_snapshot', 12, 2)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['org_id', 'created_at'], 'org_sub_events_org_date_idx');
        });

        Schema::create('package_upgrade_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('requested_package_id')->constrained('subscription_packages')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source')->default('crm');
            $table->string('status')->default('pending');
            $table->text('message')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('admin_notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'pkg_upgrade_status_date_idx');
            $table->index(['org_id', 'status'], 'pkg_upgrade_org_status_idx');
        });

        Schema::create('organization_service_controls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $table->boolean('organization_enabled')->default(true);
            $table->boolean('ai_calling_enabled')->default(true);
            $table->boolean('whatsapp_automation_enabled')->default(true);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['org_id', 'created_at'], 'platform_audit_org_date_idx');
            $table->index(['action', 'created_at'], 'platform_audit_action_date_idx');
            $table->index(['subject_type', 'subject_id'], 'platform_audit_subject_idx');
        });

        DB::table('organizations')->orderBy('id')->each(function ($organization) use ($now) {
            DB::table('organization_service_controls')->insertOrIgnore([
                'org_id' => $organization->id,
                'organization_enabled' => true,
                'ai_calling_enabled' => true,
                'whatsapp_automation_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('organization_service_controls');
        Schema::dropIfExists('package_upgrade_requests');
        Schema::dropIfExists('organization_subscription_events');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('organization_subscriptions');
        Schema::dropIfExists('subscription_packages');
    }
};
