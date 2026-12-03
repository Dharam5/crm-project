<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Organization;
use App\Services\WhatsappCloudService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProcessWhatsappJourneys extends Command
{
    protected $signature   = 'crm:whatsapp-journeys {--limit=50}';
    protected $description = 'Process due WhatsApp journey step executions for all active organizations';

    public function handle(WhatsappCloudService $wa): int
    {
        if (!Schema::hasTable('automation_step_executions')) {
            $this->warn('WhatsApp journey tables not yet migrated. Run php artisan migrate first.');
            return self::SUCCESS;
        }

        $limit     = max(1, min(200, (int) $this->option('limit')));
        $processed = 0;

        foreach (Organization::where('is_active', true)->get() as $org) {
            $lock = Cache::lock('crm:wa-journey-org-' . $org->id, 110);
            if (!$lock->get()) {
                continue;
            }

            try {
                // Check org has WhatsApp credentials configured
                $cfg = $org->whatsapp_config ?? [];
                if (empty($cfg['access_token']) || empty($cfg['phone_number_id'])) {
                    continue;
                }

                // Fetch due executions
                $due = DB::table('automation_step_executions as e')
                    ->join('automation_enrollments as en', 'en.id', '=', 'e.enrollment_id')
                    ->join('automation_journey_steps as s', 's.id', '=', 'e.step_id')
                    ->join('leads as l', 'l.id', '=', 'en.lead_id')
                    ->where('e.org_id', $org->id)
                    ->where('e.status', 'pending')
                    ->where('e.scheduled_at', '<=', now())
                    ->where('en.status', 'active')
                    ->select('e.id as exec_id', 'e.enrollment_id', 'e.step_id',
                             's.template_name', 's.template_params', 's.fallback_text',
                             's.stop_on_reply', 's.requires_opt_in',
                             'l.id as lead_id', 'l.phone', 'l.name', 'l.lead_status',
                             'en.lead_id as enroll_lead_id')
                    ->orderBy('e.scheduled_at')
                    ->limit($limit)
                    ->get();

                foreach ($due as $exec) {
                    if ($processed >= $limit) {
                        break 2;
                    }

                    // Stop journey if lead is booked or opted out
                    if (in_array($exec->lead_status, ['booked', 'not_qualified'], true)) {
                        DB::table('automation_step_executions')->where('id', $exec->exec_id)
                            ->update(['status' => 'skipped', 'executed_at' => now(), 'error_message' => 'Lead status: ' . $exec->lead_status]);
                        DB::table('automation_enrollments')->where('id', $exec->enrollment_id)
                            ->update(['status' => 'stopped', 'stopped_at' => now(), 'stop_reason' => 'Lead converted or disqualified.']);
                        continue;
                    }

                    // Check opt-in if required
                    if ($exec->requires_opt_in) {
                        $consent = DB::table('whatsapp_consents')
                            ->where('org_id', $org->id)
                            ->where('phone', $exec->phone)
                            ->where('status', 'opted_in')
                            ->exists();
                        if (!$consent) {
                            DB::table('automation_step_executions')->where('id', $exec->exec_id)
                                ->update(['status' => 'skipped', 'executed_at' => now(), 'error_message' => 'No opt-in consent on record.']);
                            continue;
                        }
                    }

                    // Skip if no phone
                    if (empty($exec->phone)) {
                        DB::table('automation_step_executions')->where('id', $exec->exec_id)
                            ->update(['status' => 'skipped', 'executed_at' => now(), 'error_message' => 'No phone number.']);
                        continue;
                    }

                    try {
                        $messageId = null;

                        if ($exec->template_name) {
                            // Send approved template
                            $params = json_decode($exec->template_params ?? '[]', true) ?: [];
                            $result = $wa->sendTemplate($org, $exec->phone, $exec->template_name, $params);
                            $messageId = $result['messages'][0]['id'] ?? null;
                        } elseif ($exec->fallback_text) {
                            // Send plain text (only within 24-hour customer service window)
                            $result = $wa->sendText($org, $exec->phone, $exec->fallback_text);
                            $messageId = $result['messages'][0]['id'] ?? null;
                        }

                        DB::table('automation_step_executions')->where('id', $exec->exec_id)->update([
                            'status'       => 'sent',
                            'executed_at'  => now(),
                            'wa_message_id' => $messageId,
                        ]);

                        // Advance enrollment step counter
                        DB::table('automation_enrollments')->where('id', $exec->enrollment_id)
                            ->increment('current_step');

                        $processed++;

                    } catch (\Throwable $e) {
                        report($e);
                        DB::table('automation_step_executions')->where('id', $exec->exec_id)->update([
                            'status'        => 'failed',
                            'executed_at'   => now(),
                            'error_message' => $e->getMessage(),
                        ]);
                    }
                }

            } finally {
                $lock->release();
            }
        }

        $this->info("WhatsApp journey executions processed: {$processed}");
        return self::SUCCESS;
    }
}
