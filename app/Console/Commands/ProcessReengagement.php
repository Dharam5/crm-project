<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Organization;
use App\Models\User;
use App\Services\WhatsappCloudService;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappPhoneNumberService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProcessReengagement extends Command
{
    protected $signature = 'crm:reengagement {--limit=30}';

    protected $description = 'Process WhatsApp re-engagement campaigns and create manual follow-up tasks';

    public function handle(WhatsappCloudService $wa, OrganizationEntitlementService $entitlements): int
    {
        if (
            !Schema::hasTable('reengagement_campaigns') ||
            !Schema::hasTable('reengagement_executions')
        ) {
            $this->warn('Re-engagement tables not found. Run migrations first.');
            return self::SUCCESS;
        }

        $limit = max(1, min(100, (int) $this->option('limit')));
        $processed = 0;
        $sent = 0;
        $tasksCreated = 0;
        $unknown = 0;

        foreach (Organization::where('is_active', true)->get() as $org) {
            if ($processed >= $limit) {
                break;
            }

            $lock = Cache::lock('crm:reengagement-' . $org->id, 280);

            if (!$lock->get()) {
                continue;
            }

            try {
                $campaigns = DB::table('reengagement_campaigns')
                    ->where('org_id', $org->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($campaigns as $campaign) {
                    if ($processed >= $limit) {
                        break;
                    }

                    $triggerDays = (int) $campaign->trigger_days;
                    $channel = strtolower((string) $campaign->channel);

                    // Only the supported Day 21 and Day 45 trigger days are processed.
                    if (!in_array($triggerDays, [21, 45], true)) {
                        continue;
                    }

                    if (!in_array($channel, ['manual', 'whatsapp'], true)) {
                        continue;
                    }

                    $coldLeads = Lead::where('org_id', $org->id)
                        ->whereIn('lead_status', [
                            'new_lead',
                            'qualified',
                            'site_visit_scheduled',
                        ])
                        ->whereBetween('created_at', [
                            now()->subDays($triggerDays + 1)->startOfDay(),
                            now()->subDays($triggerDays - 1)->endOfDay(),
                        ])
                        ->whereNotNull('phone')
                        ->whereNotExists(function ($q) use ($campaign, $triggerDays) {
                            $q->from('reengagement_executions')
                                ->where('org_id', $campaign->org_id)
                                ->whereColumn('lead_id', 'leads.id')
                                ->where('campaign_id', $campaign->id)
                                ->where('trigger_day', $triggerDays);
                        })
                        ->limit($limit - $processed)
                        ->get();

                    foreach ($coldLeads as $lead) {
                        if ($processed >= $limit) {
                            break;
                        }

                        /*
                         * Manual campaigns create CRM tasks only.
                         * They never access WhatsApp configuration or send messages.
                         */
                        if ($channel === 'manual') {
                            $assignedTo = null;

                            if (!empty($lead->assigned_to)) {
                                $validAssignee = User::where('org_id', $org->id)
                                    ->where('id', $lead->assigned_to)
                                    ->exists();

                                if ($validAssignee) {
                                    $assignedTo = $lead->assigned_to;
                                }
                            }

                            $created = DB::table('reengagement_executions')
                                ->insertOrIgnore([
                                    'org_id' => $org->id,
                                    'campaign_id' => $campaign->id,
                                    'lead_id' => $lead->id,
                                    'trigger_day' => $triggerDays,
                                    'status' => 'manual_task',
                                    'assigned_to' => $assignedTo,
                                    'task_due_at' => now(),
                                    'task_status' => 'pending',
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]);

                            if ($created === 1) {
                                $tasksCreated++;
                                $processed++;
                            }

                            continue;
                        }

                        /*
                         * WhatsApp campaigns require the specific package feature
                         * and the organization's active WhatsApp service switch.
                         * Manual campaigns above remain available independently.
                         */
                        if (
                            !$entitlements->allows($org, 'whatsapp_reengagement') ||
                            !$entitlements->allowsWhatsApp($org)
                        ) {
                            continue;
                        }

                        /*
                         * Retain all existing consent, conversation, tenant,
                         * and approved-template safeguards.
                         */
                        $waCfg = is_array($org->whatsapp_config)
                            ? $org->whatsapp_config
                            : [];

                        if (
                            empty($waCfg['access_token']) ||
                            empty($waCfg['phone_number_id']) ||
                            empty($campaign->template_name) ||
                            !Schema::hasTable('whatsapp_consents') ||
                            !Schema::hasTable('whatsapp_message_templates')
                        ) {
                            continue;
                        }

                        $approvedTemplate = DB::table('whatsapp_message_templates')
                            ->where('org_id', $org->id)
                            ->where('name', $campaign->template_name)
                            ->where('language', 'en')
                            ->whereRaw('LOWER(status) = ?', ['approved'])
                            ->exists();

                        if (!$approvedTemplate) {
                            continue;
                        }

                        $phoneService = app(WhatsappPhoneNumberService::class);
                        $canonicalPhone = $phoneService->normalizeLeadPhone((string) $lead->phone);
                        $waId = $phoneService->toWhatsAppId((string) $lead->phone);

                        if ($canonicalPhone === null || $waId === null ||
                            !$phoneService->hasVerifiedLeadConsent((int) $org->id, (string) $lead->phone)) {
                            continue;
                        }

                        $conv = \App\Models\WhatsappConversation::query()
                            ->where('org_id', $org->id)
                            ->where('lead_id', $lead->id)
                            ->where('wa_id', $waId)
                            ->where('customer_opted_in', true)
                            ->first();

                        if (!$conv) {
                            continue;
                        }

                        /*
                         * Claim the unique campaign/lead/trigger execution
                         * BEFORE contacting Meta. A claimed execution is never
                         * automatically retried if the send outcome is uncertain.
                         */
                        $claimed = DB::table('reengagement_executions')
                            ->insertOrIgnore([
                                'org_id' => $org->id,
                                'campaign_id' => $campaign->id,
                                'lead_id' => $lead->id,
                                'trigger_day' => $triggerDays,
                                'status' => 'processing',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);

                        if ($claimed !== 1) {
                            continue;
                        }

                        try {
                            $msg = $wa->sendTemplate(
                                $org,
                                $conv,
                                $campaign->template_name,
                                'en',
                                []
                            );

                            if (
                                !($msg instanceof \App\Models\WhatsappMessage) ||
                                (int) $msg->org_id !== (int) $org->id ||
                                (int) $msg->conversation_id !== (int) $conv->id ||
                                $msg->direction !== 'outbound' ||
                                !is_string($msg->wamid) ||
                                trim($msg->wamid) === ''
                            ) {
                                throw new \RuntimeException(
                                    'WhatsApp message confirmation could not be verified.'
                                );
                            }

                            $finalized = DB::table('reengagement_executions')
                                ->where('org_id', $org->id)
                                ->where('campaign_id', $campaign->id)
                                ->where('lead_id', $lead->id)
                                ->where('trigger_day', $triggerDays)
                                ->where('status', 'processing')
                                ->update([
                                    'status' => 'sent',
                                    'wa_message_id' => trim($msg->wamid),
                                    'sent_at' => now(),
                                    'updated_at' => now(),
                                ]);

                            if ($finalized !== 1) {
                                throw new \RuntimeException('Re-engagement send could not be finalized.');
                            }

                            $sent++;
                            $processed++;
                        } catch (\Throwable $e) {
                            /*
                             * The provider may have accepted the message even
                             * if a later step failed. Never retry automatically.
                             */
                            try {
                                DB::table('reengagement_executions')
                                    ->where('org_id', $org->id)
                                    ->where('campaign_id', $campaign->id)
                                    ->where('lead_id', $lead->id)
                                    ->where('trigger_day', $triggerDays)
                                    ->where('status', 'processing')
                                    ->update([
                                        'status' => 'unknown',
                                        'updated_at' => now(),
                                    ]);
                            } catch (\Throwable $updateError) {
                                Log::error('Re-engagement execution status update failed.', [
                                    'org_id' => $org->id,
                                    'lead_id' => $lead->id,
                                    'exception_class' => get_class($updateError),
                                ]);
                            }

                            $unknown++;
                            $processed++;

                            Log::warning('Re-engagement WhatsApp outcome requires review.', [
                                'org_id' => $org->id,
                                'lead_id' => $lead->id,
                                'exception_class' => get_class($e),
                            ]);
                        }
                    }
                }
            } finally {
                $lock->release();
            }
        }

        $this->info("WhatsApp messages confirmed: {$sent}");
        $this->info("Manual tasks created: {$tasksCreated}");
        $this->info("WhatsApp outcomes requiring review: {$unknown}");

        return self::SUCCESS;
    }
}
