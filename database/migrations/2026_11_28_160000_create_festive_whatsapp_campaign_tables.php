<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Validate every expected package before creating tables. MySQL DDL
        // may auto-commit, so a late validation failure could leave partial schema.
        if (!Schema::hasTable('subscription_packages')) {
            throw new RuntimeException('Subscription packages table is missing.');
        }

        $packages = DB::table('subscription_packages')
            ->whereIn('slug', ['growth', 'scale', 'autolead-pro'])
            ->get(['id', 'slug', 'features']);

        if ($packages->count() !== 3) {
            throw new RuntimeException('Expected Growth, Scale, and AUTOLEAD PRO packages.');
        }

        foreach ($packages as $package) {
            if (!is_array(json_decode((string) $package->features, true))) {
                throw new RuntimeException(
                    'Cannot safely update package features for ' . $package->slug
                );
            }
        }

        Schema::create('festive_whatsapp_campaigns', function (Blueprint $table) {
            $table->id();

            $table->foreignId('org_id')
                ->constrained('organizations')
                ->cascadeOnDelete();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('name', 150);
            $table->string('campaign_type', 20);
            $table->json('lead_statuses');

            $table->string('template_name')->nullable();
            $table->string('template_language', 35)->default('en');
            $table->longText('message_text')->nullable();
            $table->json('template_variables')->nullable();

            $table->text('media_path')->nullable();
            $table->string('media_original_name')->nullable();
            $table->string('media_mime_type', 100)->nullable();
            $table->unsignedBigInteger('media_size')->nullable();

            $table->string('status', 24)->default('draft');

            $table->unsignedInteger('audience_count')->default(0);
            $table->unsignedInteger('eligible_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('unknown_count')->default(0);
            $table->unsignedInteger('replied_count')->default(0);

            $table->timestamp('launched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('paused_at')->nullable();

            $table->timestamps();

            $table->index(
                ['org_id', 'status'],
                'festive_campaign_org_status_idx'
            );

            $table->index(
                ['org_id', 'created_at'],
                'festive_campaign_org_created_idx'
            );
        });

        Schema::create('festive_whatsapp_campaign_executions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('org_id')
                ->constrained('organizations')
                ->cascadeOnDelete();

            $table->foreignId('campaign_id')
                ->constrained('festive_whatsapp_campaigns')
                ->cascadeOnDelete();

            $table->foreignId('lead_id')
                ->nullable()
                ->constrained('leads')
                ->nullOnDelete();

            $table->string('lead_name_snapshot')->nullable();
            $table->string('lead_phone_snapshot', 40)->nullable();
            $table->string('lead_status_snapshot', 40)->nullable();

            $table->foreignId('conversation_id')
                ->nullable()
                ->constrained('whatsapp_conversations')
                ->nullOnDelete();

            $table->foreignId('whatsapp_message_id')
                ->nullable()
                ->constrained('whatsapp_messages')
                ->nullOnDelete();

            $table->string('wamid')->nullable();

            $table->string('delivery_status', 24)->default('pending');

            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('replied_at')->nullable();

            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();

            $table->unique(
                ['campaign_id', 'lead_id'],
                'festive_exec_campaign_lead_unique'
            );

            $table->unique(
                ['org_id', 'wamid'],
                'festive_exec_org_wamid_unique'
            );

            $table->index(
                ['org_id', 'campaign_id', 'delivery_status'],
                'festive_exec_org_campaign_status_idx'
            );

            $table->index(
                ['org_id', 'replied_at'],
                'festive_exec_org_replied_idx'
            );
        });

        foreach ($packages as $package) {
            $features = json_decode((string) $package->features, true);
            $features['festive_whatsapp_campaigns'] =
                $package->slug === 'autolead-pro';

            DB::table('subscription_packages')
                ->where('id', $package->id)
                ->update([
                    'features' => json_encode($features, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('festive_whatsapp_campaign_executions');
        Schema::dropIfExists('festive_whatsapp_campaigns');

        if (Schema::hasTable('subscription_packages')) {
            $packages = DB::table('subscription_packages')
                ->whereIn('slug', ['growth', 'scale', 'autolead-pro'])
                ->get(['id', 'features']);

            foreach ($packages as $package) {
                $features = json_decode((string) $package->features, true);

                if (!is_array($features)) {
                    continue;
                }

                unset($features['festive_whatsapp_campaigns']);

                DB::table('subscription_packages')
                    ->where('id', $package->id)
                    ->update([
                        'features' => json_encode($features, JSON_THROW_ON_ERROR),
                        'updated_at' => now(),
                    ]);
            }
        }
    }
};
