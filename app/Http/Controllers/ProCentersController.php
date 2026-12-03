<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Organization;
use App\Models\User;
use App\Services\GeminiService;
use App\Services\MetaCapiService;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappCloudService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProCentersController extends Controller
{
    private function org(Request $r): int
    {
        $u = $r->user();
        $id = (int) ($u->org_id ?? session('active_org_id'));
        abort_unless($id > 0, 403, 'No active organization. Please log in again.');
        return $id;
    }

    // ── Centers Overview ──────────────────────────────────────────────
    public function index(Request $r, OrganizationEntitlementService $entitlements, string $center = 'overview')
    {
        $org = $this->org($r);
        $organization = Organization::findOrFail($org);

        $canUseAiCalling = $entitlements->allowsAiCalling($organization);

        $canUseWhatsappJourneys = $entitlements->allows($organization, 'whatsapp_journeys')
            && $entitlements->allowsWhatsApp($organization);
        $canUseWhatsappInbox = $entitlements->allows($organization, 'whatsapp_inbox')
            && $entitlements->allowsWhatsApp($organization);
        $canUseWhatsappAiReplies = $entitlements->allows($organization, 'whatsapp_ai_replies')
            && $entitlements->allowsWhatsApp($organization);
        $canUseWhatsappReengagement = $entitlements->allows($organization, 'whatsapp_reengagement')
            && $entitlements->allowsWhatsApp($organization);
        $canSendAppointmentWhatsappReminders = $entitlements->allows($organization, 'appointment_whatsapp_reminders')
            && $entitlements->allowsWhatsApp($organization);
        $canRecoverMissedVisitsByWhatsapp = $entitlements->allows($organization, 'missed_visit_whatsapp_recovery')
            && $entitlements->allowsWhatsApp($organization);
        $canUsePostCallWhatsapp = $entitlements->allows($organization, 'post_call_whatsapp')
            && $entitlements->allowsWhatsApp($organization);

        $canUseFestiveWhatsappCampaigns = $entitlements->allows($organization, 'festive_whatsapp_campaigns')
            && $entitlements->allowsWhatsApp($organization);

        $counts = [];
        $tables = [
            'appointments', 'automation_journeys', 'automation_enrollments',
            'meta_capi_events', 'referral_programs', 'referrals',
            'ai_reports', 'agent_configs', 'agent_activity_logs',
            'reengagement_campaigns', 'reengagement_executions',
        ];
        foreach ($tables as $t) {
            $counts[$t] = Schema::hasTable($t) ? DB::table($t)->where('org_id', $org)->count() : 0;
        }

        // CAPI stats
        $capiStats = Schema::hasTable('meta_capi_events') ? [
            'sent'    => DB::table('meta_capi_events')->where('org_id', $org)->where('status', 'sent')->count(),
            'pending' => DB::table('meta_capi_events')->where('org_id', $org)->where('status', 'pending')->count(),
            'failed'     => DB::table('meta_capi_events')->where('org_id', $org)->where('status', 'failed')->count(),
            'processing' => DB::table('meta_capi_events')->where('org_id', $org)->where('status', 'processing')->count(),
            'unknown'    => DB::table('meta_capi_events')->where('org_id', $org)->where('status', 'unknown')->count(),
            'skipped'    => DB::table('meta_capi_events')->where('org_id', $org)->where('status', 'skipped')->count(),
        ] : ['sent' => 0, 'pending' => 0, 'failed' => 0, 'processing' => 0, 'unknown' => 0, 'skipped' => 0];

        $appointments = Schema::hasTable('appointments')
            ? DB::table('appointments')->where('org_id', $org)->orderByDesc('starts_at')->limit(20)->get()
            : collect();

        $journeys = Schema::hasTable('automation_journeys')
            ? DB::table('automation_journeys')->where('org_id', $org)->orderBy('name')->get()
            : collect();

        $capiEvents = Schema::hasTable('meta_capi_events')
            ? DB::table('meta_capi_events')->where('org_id', $org)->latest()->limit(15)->get()
            : collect();

        $reengagementCampaigns = Schema::hasTable('reengagement_campaigns')
            ? DB::table('reengagement_campaigns')->where('org_id', $org)->get()
            : collect();

        $reengagementStats = Schema::hasTable('reengagement_executions') ? [
            'day21' => DB::table('reengagement_executions')->where('org_id', $org)->where('trigger_day', 21)->whereIn('status', ['sent', 'responded', 'converted'])->count(),
            'day45' => DB::table('reengagement_executions')->where('org_id', $org)->where('trigger_day', 45)->whereIn('status', ['sent', 'responded', 'converted'])->count(),
            'responded' => DB::table('reengagement_executions')->where('org_id', $org)->where('status', 'responded')->count(),
            'converted' => DB::table('reengagement_executions')->where('org_id', $org)->where('status', 'converted')->count(),
            'tasks_pending' => DB::table('reengagement_executions')->where('org_id', $org)->where('task_status', 'pending')->count(),
            'tasks_completed' => DB::table('reengagement_executions')->where('org_id', $org)->where('task_status', 'completed')->count(),
        ] : ['day21' => 0, 'day45' => 0, 'responded' => 0, 'converted' => 0, 'tasks_pending' => 0, 'tasks_completed' => 0];

        $programs = Schema::hasTable('referral_programs')
            ? DB::table('referral_programs')->where('org_id', $org)->get()
            : collect();

        $referrals = Schema::hasTable('referrals')
            ? DB::table('referrals')->where('org_id', $org)->latest()->limit(15)->get()
            : collect();

        $reports = Schema::hasTable('ai_reports')
            ? DB::table('ai_reports')->where('org_id', $org)->latest()->limit(10)->get()
            : collect();

        $agents  = Schema::hasTable('agent_configs')
            ? DB::table('agent_configs')->where('org_id', $org)->orderBy('name')->get()
            : collect();

        $leads       = Lead::where('org_id', $org)->latest()->limit(100)->get(['id', 'name', 'phone']);
        $teamMembers = User::where('org_id', $org)->orderBy('name')->get(['id', 'name']);

        return view('centers.index', compact(
            'center', 'counts', 'capiStats',
            'appointments', 'journeys', 'capiEvents',
            'reengagementCampaigns', 'reengagementStats',
            'programs', 'referrals',
            'reports', 'agents',
            'leads', 'teamMembers',
            'canUseAiCalling', 'canUseWhatsappJourneys', 'canUseWhatsappInbox', 'canUseWhatsappAiReplies',
            'canUseWhatsappReengagement', 'canSendAppointmentWhatsappReminders',
            'canRecoverMissedVisitsByWhatsapp', 'canUsePostCallWhatsapp',
            'canUseFestiveWhatsappCampaigns'
        ));
    }

    // ── Appointment ───────────────────────────────────────────────────
    public function appointment(Request $r)
    {
        $org = $this->org($r);
        $d = $r->validate([
            'lead_id'          => 'required|integer',
            'starts_at'        => 'required|date|after:now',
            'ends_at'          => 'nullable|date|after:starts_at',
            'assigned_user_id' => 'nullable|integer',
            'location'         => 'nullable|string|max:255',
            'notes'            => 'nullable|string|max:2000',
        ]);

        if (!empty($d['assigned_user_id']) &&
            !User::where('org_id', $org)->where('id', $d['assigned_user_id'])->exists()) {
            return back()->withErrors([
                'assigned_user_id' => 'The selected team member does not belong to this organization.'
            ])->withInput();
        }

        $result = DB::transaction(function () use ($org, $d, $r) {
            $lead = Lead::where('org_id', $org)
                ->lockForUpdate()
                ->findOrFail($d['lead_id']);

            abort_unless(in_array($lead->lead_status, [
                'new_lead', 'qualified', 'site_visit_scheduled',
            ], true), 422, 'This lead is not eligible for a site visit.');

            $activeAppointment = DB::table('appointments')
                ->where('org_id', $org)
                ->where('lead_id', $lead->id)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->lockForUpdate()
                ->exists();

            abort_if(
                $activeAppointment,
                409,
                'This lead already has an active visit. Change its date or time through the Site Visit Calendar.'
            );

            $appointmentId = DB::table('appointments')->insertGetId([
                'org_id'           => $org,
                'lead_id'          => $lead->id,
                'assigned_user_id' => $d['assigned_user_id'] ?? null,
                'type'             => 'site_visit',
                'status'           => 'scheduled',
                'starts_at'        => $d['starts_at'],
                'ends_at'          => $d['ends_at'] ?? null,
                'location'         => $d['location'] ?? null,
                'notes'            => $d['notes'] ?? null,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);

            // Keep the existing appointment centre and lead profile on one audit trail.
            if (Schema::hasTable('appointment_events')) {
                DB::table('appointment_events')->insert([
                    'org_id' => $org,
                    'appointment_id' => $appointmentId,
                    'lead_id' => $lead->id,
                    'actor_user_id' => $r->user()->id,
                    'actor_type' => 'user',
                    'action' => 'created',
                    'source' => 'appointment_centre',
                    'source_call_id' => null,
                    'old_starts_at' => null,
                    'new_starts_at' => $d['starts_at'],
                    'old_status' => null,
                    'new_status' => 'scheduled',
                    'details' => json_encode(['created_from' => 'appointment_centre']),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $statusChanged = false;

            if (in_array($lead->lead_status, ['qualified', 'new_lead'], true)) {
                $oldStatus = $lead->lead_status;
                $statusChanged = true;

                $lead->update([
                    'lead_status' => 'site_visit_scheduled',
                    'stage' => 'appointment',
                ]);

                \App\Models\LeadStatusHistory::create([
                    'lead_id'       => $lead->id,
                    'org_id'        => $org,
                    'changed_by'    => $r->user()->id,
                    'from_status'   => $oldStatus,
                    'to_status'     => 'site_visit_scheduled',
                    'changed_at'    => now(),
                    'change_source' => 'appointment',
                    'change_reason' => 'Appointment #'.$appointmentId.' scheduled.',
                ]);

                app(\App\Services\WhatsappJourneyTriggerService::class)
                    ->enrollForStatusChange($lead, 'site_visit_scheduled');
            }

            return [
                'lead' => $lead,
                'status_changed' => $statusChanged,
            ];
        });

        $lead = $result['lead'];

        if ($result['status_changed']) {
            try {
                app(MetaCapiService::class)->queueStatusEvent(
                    $lead->organization,
                    $lead,
                    'site_visit_scheduled'
                );
            } catch (\Throwable $e) {
                Log::info('CAPI queue skipped', ['reason' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'Site visit scheduled successfully.');
    }

    public function appointmentStatus(Request $r, int $id)
    {
        $org = $this->org($r);
        $d = $r->validate([
            'status' => 'required|in:confirmed,completed,cancelled,no_show'
        ]);
        $actorUserId = (int) $r->user()->id;

        // Read the tenant-scoped lead ID first; lock the lead before the appointment.
        $appointmentLeadId = DB::table('appointments')
            ->where('org_id', $org)
            ->where('id', $id)
            ->value('lead_id');

        abort_unless($appointmentLeadId, 404);

        $leadForCapi = DB::transaction(function () use ($org, $id, $d, $actorUserId, $appointmentLeadId) {
            $lead = Lead::where('org_id', $org)
                ->lockForUpdate()
                ->find($appointmentLeadId);

            abort_unless($lead, 404);

            $row = DB::table('appointments')
                ->where('org_id', $org)
                ->where('lead_id', $lead->id)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            abort_unless($row, 404);

            // Make repeated status callbacks harmless and protect final states.
            if ($row->status === $d['status']) {
                return null;
            }

            abort_if(
                in_array($row->status, ['completed', 'cancelled', 'no_show'], true),
                422,
                'This appointment is already in a final state.'
            );

            $updates = [
                'status' => $d['status'],
                'updated_at' => now(),
            ];

            if ($d['status'] === 'confirmed') $updates['confirmed_at'] = now();
            if ($d['status'] === 'completed') $updates['completed_at'] = now();
            if ($d['status'] === 'no_show') $updates['no_show_at'] = now();

            DB::table('appointments')
                ->where('org_id', $org)
                ->where('lead_id', $lead->id)
                ->where('id', $id)
                ->update($updates);

            if (Schema::hasTable('appointment_events')) {
                DB::table('appointment_events')->insert([
                    'org_id' => $org,
                    'appointment_id' => $id,
                    'lead_id' => $lead->id,
                    'actor_user_id' => $actorUserId,
                    'actor_type' => 'user',
                    'action' => $d['status'],
                    'source' => 'appointment_centre',
                    'source_call_id' => null,
                    'old_starts_at' => $row->starts_at,
                    'new_starts_at' => $row->starts_at,
                    'old_status' => $row->status,
                    'new_status' => $d['status'],
                    'details' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($d['status'] === 'no_show') {
                app(\App\Services\ManualNoShowRecoveryClaimService::class)
                    ->record($org, $lead, $id);
                return null;
            }

            if ($d['status'] !== 'completed') {
                return null;
            }

            if ($lead->lead_status !== 'site_visit_scheduled') {
                return null;
            }

            $lead->update([
                'lead_status' => 'site_visit_completed',
                'stage' => 'proposal',
            ]);

            \App\Models\LeadStatusHistory::create([
                'lead_id'       => $lead->id,
                'org_id'        => $org,
                'changed_by'    => $actorUserId,
                'from_status'   => 'site_visit_scheduled',
                'to_status'     => 'site_visit_completed',
                'changed_at'    => now(),
                'change_source' => 'appointment',
                'change_reason' => 'Appointment #'.$row->id.' marked completed.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForStatusChange($lead, 'site_visit_completed');

            return $lead;
        });

        if ($leadForCapi) {
            try {
                app(MetaCapiService::class)->queueStatusEvent(
                    $leadForCapi->organization,
                    $leadForCapi,
                    'site_visit_completed'
                );
            } catch (\Throwable $e) {
                Log::info('CAPI queue skipped', ['reason' => $e->getMessage()]);
            }
        }

        return back()->with('success', 'Appointment status updated.');
    }

    // ── CAPI: manual retry ────────────────────────────────────────────
    public function capiRetry(Request $r, int $id)
    {
        $org = $this->org($r);
        $event = DB::table('meta_capi_events')
            ->where('org_id', $org)
            ->where('id', $id)
            ->where('status', 'failed')
            ->where('attempts', '<', 3)
            ->first();

        abort_unless($event, 404);

        $updated = DB::table('meta_capi_events')
            ->where('org_id', $org)
            ->where('id', $id)
            ->where('status', 'failed')
            ->where('attempts', '<', 3)
            ->update([
                'status' => 'pending',
                'next_retry_at' => null,
                'error_message' => null,
                'updated_at' => now(),
            ]);

        abort_unless($updated === 1, 409);

        return back()->with('success', "CAPI event #{$id} queued for retry.");
    }

    // ── Re-engagement campaigns ───────────────────────────────────────
    public function reengagementCampaign(Request $r)
    {
        $org = $this->org($r);
        $d = $r->validate([
            'name'          => 'required|string|max:120',
            'trigger_days'  => 'required|integer|in:21,45',
            'channel'       => 'required|in:whatsapp,manual',
            'template_name' => 'required_if:channel,whatsapp|nullable|string|max:120',
            'message_text'  => 'nullable|string|max:1000',
            'is_active'     => 'nullable|boolean',
        ]);

        if ($d['channel'] === 'whatsapp') {
            $organization = Organization::findOrFail($org);
            abort_unless(
                app(OrganizationEntitlementService::class)->allows($organization, 'whatsapp_reengagement')
                && app(OrganizationEntitlementService::class)->allowsWhatsApp($organization),
                403,
                'WhatsApp re-engagement is available on AUTOLEAD PRO with WhatsApp enabled.'
            );
        }

        DB::table('reengagement_campaigns')->insert([
            'org_id'        => $org,
            'name'          => $d['name'],
            'trigger_days'  => $d['trigger_days'],
            'channel'       => $d['channel'],
            'template_name' => $d['template_name'] ?? null,
            'message_text'  => $d['message_text'] ?? null,
            'is_active'     => $d['is_active'] ?? true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        return back()->with('success', 'Re-engagement campaign created.');
    }

    // ── Referral programs + links ─────────────────────────────────────
    public function referralProgram(Request $r)
    {
        $org = $this->org($r);
        $d = $r->validate([
            'name'              => 'required|string|max:120',
            'reward_type'       => 'required|in:fixed,percentage,points',
            'reward_value'      => 'required|numeric|min:0',
            'reward_unit'       => 'nullable|string|max:20',
            'requires_approval' => 'nullable|boolean',
        ]);

        DB::table('referral_programs')->insert([
            'org_id'            => $org,
            'name'              => $d['name'],
            'reward_type'       => $d['reward_type'],
            'reward_value'      => $d['reward_value'],
            'reward_unit'       => $d['reward_unit'] ?? 'INR',
            'requires_approval' => $d['requires_approval'] ?? true,
            'is_active'         => true,
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        return back()->with('success', 'Referral reward program created.');
    }

    public function referralLink(Request $r)
    {
        $org     = $this->org($r);
        $d       = $r->validate(['program_id' => 'required|integer', 'referrer_lead_id' => 'nullable|integer']);
        $program = DB::table('referral_programs')->where('org_id', $org)->find($d['program_id']);
        abort_unless($program, 404);

        $code = strtoupper(Str::random(8));

        DB::table('referrals')->insert([
            'org_id'            => $org,
            'program_id'        => $program->id,
            'referrer_lead_id'  => $d['referrer_lead_id'] ?? null,
            'referral_code'     => $code,
            'reward_amount'     => $program->reward_value,
            'status'            => 'pending',
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        $link = url('/r/' . $code);
        return back()->with('success', "Referral link created: {$link}");
    }

    // ── Bi-weekly report (Gemini-powered) ────────────────────────────
    public function report(Request $r, GeminiService $gemini)
    {
        $org  = $this->org($r);
        $end  = now();
        $start = now()->subDays(13)->startOfDay();

        $leads     = DB::table('leads')->where('org_id', $org)->whereBetween('created_at', [$start, $end])->count();
        $qualified = DB::table('leads')->where('org_id', $org)->where('lead_status', 'qualified')->whereBetween('updated_at', [$start, $end])->count();
        $visits    = DB::table('leads')->where('org_id', $org)->where('lead_status', 'site_visit_scheduled')->whereBetween('updated_at', [$start, $end])->count();
        $booked    = DB::table('leads')->where('org_id', $org)->where('lead_status', 'booked')->whereBetween('updated_at', [$start, $end])->count();
        $appts     = Schema::hasTable('appointments') ? DB::table('appointments')->where('org_id', $org)->whereBetween('created_at', [$start, $end])->count() : 0;
        $noShows   = Schema::hasTable('appointments') ? DB::table('appointments')->where('org_id', $org)->where('status', 'no_show')->whereBetween('updated_at', [$start, $end])->count() : 0;
        $waMsgs    = Schema::hasTable('whatsapp_messages') ? DB::table('whatsapp_messages')->where('org_id', $org)->whereBetween('created_at', [$start, $end])->count() : 0;
        $aiCalls   = DB::table('leads')->where('org_id', $org)->whereNotNull('ai_initial_call_attempted_at')->whereBetween('ai_initial_call_attempted_at', [$start, $end])->count();
        $callConn  = DB::table('leads')->where('org_id', $org)->where('ai_initial_call_status', 'completed')->whereBetween('ai_initial_call_completed_at', [$start, $end])->count();

        $metrics = [
            'leads_created'         => $leads,
            'qualified_leads'       => $qualified,
            'site_visits_scheduled' => $visits,
            'booked_leads'          => $booked,
            'appointments'          => $appts,
            'no_shows'              => $noShows,
            'whatsapp_messages'     => $waMsgs,
            'ai_calls_initiated'    => $aiCalls,
            'ai_calls_connected'    => $callConn,
            'qualification_rate'    => $leads > 0 ? round($qualified / $leads * 100, 1) . '%' : '0%',
            'booking_rate'          => $leads > 0 ? round($booked / $leads * 100, 1) . '%' : '0%',
        ];

        $recommendations = 'AI recommendations require Gemini API key to be configured.';

        try {
            $orgModel = Organization::find($org);
            $recommendations = $gemini->generateBiweeklyReport($orgModel, $metrics);
        } catch (\Throwable $e) {
            Log::info('Gemini report generation skipped', ['reason' => $e->getMessage()]);
        }

        $id = DB::table('ai_reports')->insertGetId([
            'org_id'          => $org,
            'report_type'     => 'biweekly',
            'period_start'    => $start->toDateString(),
            'period_end'      => $end->toDateString(),
            'metrics'         => json_encode($metrics),
            'recommendations' => $recommendations,
            'status'          => 'generated',
            'created_by'      => $r->user()->id,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return redirect()->route('centers.index', ['center' => 'reports'])
            ->with('success', "Bi-weekly report #{$id} generated successfully.");
    }

    public function reportEmail(Request $r, int $id)
    {
        $org    = $this->org($r);
        $report = DB::table('ai_reports')->where('org_id', $org)->find($id);
        abort_unless($report, 404);

        $to      = $r->validate(['email' => 'required|email'])['email'];
        $metrics = json_decode($report->metrics, true) ?? [];

        $body = "AUTOLEADS PRO — Bi-Weekly Performance Report\n";
        $body .= "Period: {$report->period_start} to {$report->period_end}\n\n";
        $body .= "KEY METRICS\n" . str_repeat('─', 40) . "\n";
        $body .= collect($metrics)->map(fn ($v, $k) => ucwords(str_replace('_', ' ', $k)) . ': ' . $v)->implode("\n");
        $body .= "\n\nAI ANALYSIS & RECOMMENDATIONS\n" . str_repeat('─', 40) . "\n";
        $body .= $report->recommendations;
        $body .= "\n\n— Digilytixs AUTOLEADS PRO CRM";

        \Illuminate\Support\Facades\Mail::raw($body, function ($m) use ($to, $report) {
            $m->to($to)->subject("AUTOLEADS PRO — Bi-weekly report ({$report->period_start} to {$report->period_end})");
        });

        DB::table('ai_reports')->where('id', $id)->update(['emailed_at' => now(), 'updated_at' => now()]);
        return back()->with('success', "Report emailed to {$to}.");
    }

    // ── Agent control center ──────────────────────────────────────────
    public function agent(Request $r)
    {
        $org = $this->org($r);
        $d = $r->validate([
            'agent_key'   => 'required|string|max:80',
            'name'        => 'required|string|max:120',
            'is_enabled'  => 'required|boolean',
            'daily_limit' => 'nullable|integer|min:1|max:100000',
            'rules'       => 'nullable|array',
            'permissions' => 'nullable|array',
        ]);

        DB::table('agent_configs')->updateOrInsert(
            ['org_id' => $org, 'agent_key' => $d['agent_key']],
            [
                'name'        => $d['name'],
                'is_enabled'  => $d['is_enabled'],
                'daily_limit' => $d['daily_limit'] ?? null,
                'rules'       => json_encode($d['rules'] ?? []),
                'permissions' => json_encode($d['permissions'] ?? []),
                'updated_at'  => now(),
                'created_at'  => now(),
            ]
        );

        DB::table('agent_activity_logs')->insert([
            'org_id'     => $org,
            'user_id'    => $r->user()->id,
            'agent_key'  => $d['agent_key'],
            'action'     => 'configuration.updated',
            'status'     => 'success',
            'context'    => json_encode(['enabled' => $d['is_enabled']]),
            'message'    => 'Agent configuration updated by ' . $r->user()->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Agent configuration saved.');
    }
}
