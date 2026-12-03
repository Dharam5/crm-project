<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Organization;
use App\Services\GeminiService;
use App\Services\WhatsappCloudService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProcessReengagement extends Command
{
    protected $signature   = 'crm:reengagement {--limit=30}';
    protected $description = 'Send Day-45 and Day-60 re-engagement WhatsApp messages to cold leads';

    public function handle(GeminiService $gemini, WhatsappCloudService $wa): int
    {
        if (!Schema::hasTable('reengagement_campaigns')) {
            $this->warn('Re-engagement tables not found. Run php artisan migrate.');
            return self::SUCCESS;
        }

        $limit = max(1, min(100, (int) $this->option('limit')));
        $sent  = 0;

        foreach (Organization::where('is_active', true)->get() as $org) {
            $lock = Cache::lock('crm:reengagement-' . $org->id, 280);
            if (!$lock->get()) {
                continue;
            }

            try {
                $waCfg  = is_array($org->whatsapp_config) ? $org->whatsapp_config : [];
                $hasWA  = !empty($waCfg['access_token']) && !empty($waCfg['phone_number_id']);
                $hasGem = !empty((is_array($org->gemini_config) ? $org->gemini_config : [])['api_key'] ?? '');

                // Active re-engagement campaigns for this org
                $campaigns = DB::table('reengagement_campaigns')
                    ->where('org_id', $org->id)
                    ->where('is_active', true)
                    ->get();

                foreach ($campaigns as $campaign) {
                    if ($sent >= $limit) break 2;

                    $triggerDays = (int) $campaign->trigger_days;

                    // Leads that became cold exactly $triggerDays (±1 day) ago
                    // Cold = still new_lead or qualified, NOT booked/not_qualified
                    $coldLeads = Lead::where('org_id', $org->id)
                        ->whereIn('lead_status', ['new_lead', 'qualified', 'site_visit_scheduled'])
                        ->whereBetween('created_at', [
                            now()->subDays($triggerDays + 1)->startOfDay(),
                            now()->subDays($triggerDays - 1)->endOfDay(),
                        ])
                        ->whereNotNull('phone')
                        ->whereNotExists(function ($q) use ($campaign, $triggerDays) {
                            $q->from('reengagement_executions')
                              ->whereColumn('lead_id', 'leads.id')
                              ->where('campaign_id', $campaign->id)
                              ->where('trigger_day', $triggerDays);
                        })
                        ->limit($limit - $sent)
                        ->get();

                    foreach ($coldLeads as $lead) {
                        if ($sent >= $limit) break;

                        // Check WhatsApp opt-in
                        if ($hasWA) {
                            $optedIn = DB::table('whatsapp_consents')
                                ->where('org_id', $org->id)
                                ->where('phone', $lead->phone)
                                ->where('status', 'opted_in')
                                ->exists();
                            if (!$optedIn) {
                                continue;
                            }
                        }

                        try {
                            $messageText = null;
                            $wamid       = null;

                            // Generate message with Gemini or use template text
                            if ($hasGem) {
                                $messageText = $gemini->generateReengagementMessage($org, $lead, $triggerDays);
                            } elseif ($campaign->message_text) {
                                $messageText = str_replace(
                                    ['{name}', '{days}', '{org}'],
                                    [$lead->name, $triggerDays, $org->name],
                                    $campaign->message_text
                                );
                            }

                            // Send via WhatsApp
                            if ($hasWA && $messageText) {
                                // Find or create conversation
                                $conv = \App\Models\WhatsappConversation::firstOrCreate(
                                    ['org_id' => $org->id, 'wa_id' => $lead->phone],
                                    [
                                        'lead_id'               => $lead->id,
                                        'customer_name'         => $lead->name,
                                        'status'                => 'open',
                                        'customer_opted_in'     => true,
                                        'last_message_at'       => now(),
                                    ]
                                );

                                // Use template if configured, else free-form (must be in 24hr window)
                                if ($campaign->template_name) {
                                    $msg = $wa->sendTemplate($org, $conv, $campaign->template_name, 'en', [
                                        ['type' => 'body', 'parameters' => [
                                            ['type' => 'text', 'text' => $lead->name ?? 'there'],
                                        ]],
                                    ]);
                                } else {
                                    // Free-form — only possible inside 24hr window
                                    // For re-engagement we always use template; log warning if none
                                    Log::warning('Re-engagement: no template configured for campaign ' . $campaign->id . '. Message not sent.');
                                    continue;
                                }

                                $wamid = $msg->wamid ?? null;
                            }

                            DB::table('reengagement_executions')->insert([
                                'org_id'      => $org->id,
                                'campaign_id' => $campaign->id,
                                'lead_id'     => $lead->id,
                                'trigger_day' => $triggerDays,
                                'status'      => 'sent',
                                'wa_message_id' => $wamid,
                                'sent_at'     => now(),
                                'created_at'  => now(),
                                'updated_at'  => now(),
                            ]);

                            $sent++;

                        } catch (\Throwable $e) {
                            Log::warning('Re-engagement send failed', [
                                'org_id'  => $org->id,
                                'lead_id' => $lead->id,
                                'error'   => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } finally {
                $lock->release();
            }
        }

        $this->info("Re-engagement messages sent: {$sent}");
        return self::SUCCESS;
    }
}
