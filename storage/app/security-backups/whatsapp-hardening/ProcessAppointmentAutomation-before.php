<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\WhatsappCloudService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProcessAppointmentAutomation extends Command
{
    protected $signature   = 'crm:appointment-automation';
    protected $description = 'Send appointment reminders and trigger no-show recovery';

    public function handle(WhatsappCloudService $wa): int
    {
        if (!Schema::hasTable('appointments')) {
            return self::SUCCESS;
        }

        $reminded = 0;
        $recovered = 0;

        foreach (Organization::where('is_active', true)->get() as $org) {
            $lock = Cache::lock('crm:appt-auto-org-' . $org->id, 110);
            if (!$lock->get()) {
                continue;
            }

            $cfg = $org->whatsapp_config ?? [];
            $hasWA = !empty($cfg['access_token']) && !empty($cfg['phone_number_id']);

            try {
                // ── Send 24-hour reminders ──────────────────────────────
                // Appointments starting in 20–28 hrs that haven't had a reminder
                $upcoming = DB::table('appointments as a')
                    ->join('leads as l', 'l.id', '=', 'a.lead_id')
                    ->where('a.org_id', $org->id)
                    ->whereIn('a.status', ['scheduled', 'confirmed'])
                    ->whereBetween('a.starts_at', [now()->addHours(20), now()->addHours(28)])
                    ->whereNull('a.reminder_sent_at')
                    ->select('a.id', 'a.starts_at', 'a.location', 'l.phone', 'l.name')
                    ->get();

                foreach ($upcoming as $appt) {
                    if ($hasWA && $appt->phone) {
                        try {
                            $time = \Carbon\Carbon::parse($appt->starts_at)->format('d M, h:i A');
                            $wa->sendText($org, $appt->phone,
                                "📅 Reminder: Your site visit is tomorrow at {$time}." .
                                ($appt->location ? " Location: {$appt->location}" : '') .
                                "\n\nReply CONFIRM to confirm or RESCHEDULE to change the time."
                            );
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                    DB::table('appointments')->where('id', $appt->id)
                        ->update(['reminder_sent_at' => now(), 'updated_at' => now()]);
                    $reminded++;
                }

                // ── Detect no-shows ─────────────────────────────────────
                // Appointments that ended 30–90 mins ago still in scheduled/confirmed state
                $noShows = DB::table('appointments as a')
                    ->join('leads as l', 'l.id', '=', 'a.lead_id')
                    ->where('a.org_id', $org->id)
                    ->whereIn('a.status', ['scheduled', 'confirmed'])
                    ->whereBetween('a.starts_at', [now()->subHours(3), now()->subMinutes(30)])
                    ->whereNull('a.no_show_at')
                    ->whereNull('a.recovery_sent_at')
                    ->select('a.id', 'a.starts_at', 'a.location', 'l.id as lead_id', 'l.phone', 'l.name')
                    ->get();

                foreach ($noShows as $appt) {
                    // Mark as no-show
                    DB::table('appointments')->where('id', $appt->id)->update([
                        'status'          => 'no_show',
                        'no_show_at'      => now(),
                        'recovery_sent_at'=> now(),
                        'updated_at'      => now(),
                    ]);

                    // Send recovery WhatsApp if credentials configured
                    if ($hasWA && $appt->phone) {
                        try {
                            $wa->sendText($org, $appt->phone,
                                "Hi {$appt->name}, we missed you at your site visit today! 😊\n\n" .
                                "No worries — please reply RESCHEDULE and we'll find you a new time that works.\n\n" .
                                "Or call us directly anytime."
                            );
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }

                    // Log recovery attempt
                    if (Schema::hasTable('no_show_recoveries')) {
                        DB::table('no_show_recoveries')->insert([
                            'org_id'         => $org->id,
                            'appointment_id' => $appt->id,
                            'lead_id'        => $appt->lead_id,
                            'channel'        => $hasWA && $appt->phone ? 'whatsapp' : 'manual',
                            'status'         => 'sent',
                            'attempt_number' => 1,
                            'sent_at'        => now(),
                            'created_at'     => now(),
                            'updated_at'     => now(),
                        ]);
                    }

                    $recovered++;
                }

            } finally {
                $lock->release();
            }
        }

        $this->info("Reminders sent: {$reminded} · No-show recoveries triggered: {$recovered}");
        return self::SUCCESS;
    }
}
