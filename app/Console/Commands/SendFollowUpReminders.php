<?php

namespace App\Console\Commands;

use App\Models\Lead;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendFollowUpReminders extends Command
{
    protected $signature = 'crm:send-reminders';

    protected $description = 'Send tenant-scoped emails about due lead follow-ups';

    public function handle(): int
    {
        if (config('mail.default') === 'log') {
            $this->warn('SMTP is not configured; no follow-up emails were sent.');
            return self::SUCCESS;
        }

        $now = now();
        $processed = 0;
        $skipped = 0;
        $uncertain = 0;

        Lead::query()
            ->with(['assignee', 'organization'])
            ->whereNotNull('org_id')
            ->whereNotNull('next_follow_up_at')
            ->where('next_follow_up_at', '<=', $now)
            ->whereNull('follow_up_notified_at')
            ->whereHas('organization', function ($query) {
                $query->where('is_active', true);
            })
            ->orderBy('id')
            ->chunkById(100, function ($leads) use (
                $now, &$processed, &$skipped, &$uncertain
            ) {
                foreach ($leads as $lead) {
                    $org = $lead->organization;

                    if (!$org || !$org->is_active) {
                        $skipped++;
                        continue;
                    }

                    $recipient = null;
                    $assignee = $lead->assignee;

                    if (
                        $assignee &&
                        (int) $assignee->org_id === (int) $lead->org_id &&
                        !$assignee->is_super_admin &&
                        filter_var($assignee->email, FILTER_VALIDATE_EMAIL)
                    ) {
                        $recipient = $assignee->email;
                    }

                    if (!$recipient) {
                        $recipient = $org->users()
                            ->whereIn('role', ['owner', 'admin'])
                            ->where('is_super_admin', false)
                            ->whereNotNull('email')
                            ->where('email', '<>', '')
                            ->orderBy('id')
                            ->value('email');

                        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                            $recipient = null;
                        }
                    }

                    if (!$recipient) {
                        $skipped++;
                        continue;
                    }

                    // Atomic claim: only one worker can claim this lead.
                    $claimedAt = now();

                    $claimed = DB::table('leads')
                        ->where('id', $lead->id)
                        ->where('org_id', $lead->org_id)
                        ->whereNotNull('next_follow_up_at')
                        ->where('next_follow_up_at', '<=', $claimedAt)
                        ->whereNull('follow_up_notified_at')
                        ->update([
                            'follow_up_notified_at' => $claimedAt,
                            'updated_at' => $claimedAt,
                        ]);

                    if ($claimed !== 1) {
                        continue;
                    }

                    try {
                        Mail::raw(
                            'A lead assigned to your organization has a follow-up due. Please sign in to your CRM and review your follow-up reminders.',
                            function ($message) use ($recipient) {
                                $message->to($recipient)
                                    ->subject('CRM follow-up reminder');
                            }
                        );
                    } catch (\Throwable $e) {
                        // Keep the claim: transport failure may be ambiguous.
                        // Do not automatically resend and risk duplicate email.
                        $uncertain++;

                        Log::warning('Follow-up email delivery outcome uncertain.', [
                            'org_id' => $lead->org_id,
                            'lead_id' => $lead->id,
                            'exception' => get_class($e),
                        ]);

                        continue;
                    }

                    $processed++;

                    try {
                        DB::table('follow_up_reminders')
                            ->where('org_id', $lead->org_id)
                            ->where('lead_id', $lead->id)
                            ->where('channel', 'email')
                            ->whereNull('sent_at')
                            ->where('due_at', '<=', $claimedAt)
                            ->update([
                                'sent_at' => $claimedAt,
                                'updated_at' => $claimedAt,
                            ]);
                    } catch (\Throwable $e) {
                        Log::warning('Follow-up reminder record update failed after email delivery.', [
                            'org_id' => $lead->org_id,
                            'lead_id' => $lead->id,
                            'exception' => get_class($e),
                        ]);
                    }
                }
            });

        $this->info("Emails sent: {$processed}");
        $this->info("Skipped: {$skipped}");
        $this->info("Uncertain delivery outcomes: {$uncertain}");

        return self::SUCCESS;
    }
}
