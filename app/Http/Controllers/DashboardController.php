<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\CrmCall;
use App\Models\Campaign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $user = auth()->user();
        $org = (int) $user->org_id;

        // Lead funnel counts using canonical lead_status field
        $leadCount        = Lead::where('org_id', $org)->count();
        $newLeads         = Lead::where('org_id', $org)->where('lead_status', 'new_lead')->count();
        $qualified        = Lead::where('org_id', $org)->where('lead_status', 'qualified')->count();
        $siteVisits       = Lead::where('org_id', $org)->where('lead_status', 'site_visit_scheduled')->count();
        $booked           = Lead::where('org_id', $org)->where('lead_status', 'booked')->count();
        $activeCampaigns  = Campaign::where('org_id', $org)->where('status', 'active')->count();

        // Call stats
        $callsToday       = CrmCall::where('org_id', $org)->whereDate('created_at', today())->count();
        $aiCallsToday     = CrmCall::where('org_id', $org)->whereDate('created_at', today())->where('initiated_by', 'ai_initial')->count();
        $connectedToday   = CrmCall::where('org_id', $org)->whereDate('created_at', today())->where('status', 'completed')->count();

        // AI initial call pipeline stats
        $aiPending        = Lead::where('org_id', $org)->where('ai_initial_call_status', 'pending')->count();
        $aiInitiated      = Lead::where('org_id', $org)->where('ai_initial_call_status', 'initiated')->count();
        $aiCompleted      = Lead::where('org_id', $org)->where('ai_initial_call_status', 'completed')->count();

        // Last 7 days lead trend
        $leadTrend = Lead::where('org_id', $org)
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('total', 'day');

        // Lead source breakdown
        $leadSources = Lead::where('org_id', $org)
            ->select('source', DB::raw('COUNT(*) as total'))
            ->groupBy('source')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        // Appointments today (if table exists)
        $appointmentsToday = 0;
        if (Schema::hasTable('appointments')) {
            $appointmentsToday = DB::table('appointments')
                ->where('org_id', $org)
                ->whereDate('starts_at', today())
                ->count();
        }


        // Operational follow-ups: appointments, booking follow-ups and WhatsApp.
        // All queries are tenant-scoped and read-only.

        $appointmentTasksToday = collect();
        $appointmentTasksTomorrow = collect();
        $appointmentTasksUpcoming = collect();

        if (Schema::hasTable('appointments')) {
            $appointmentQuery = DB::table('appointments as a')
                ->join('leads as l', function ($join) {
                    $join->on('l.id', '=', 'a.lead_id')
                        ->on('l.org_id', '=', 'a.org_id');
                })
                ->leftJoin('users as u', function ($join) {
                    $join->on('u.id', '=', 'a.assigned_user_id')
                        ->on('u.org_id', '=', 'a.org_id');
                })
                ->where('a.org_id', $org)
                ->where(function ($query) {
                    $query->whereIn('a.status', ['scheduled', 'confirmed'])
                        ->orWhere(function ($recovery) {
                            $recovery->where('a.status', 'no_show')
                                ->whereNull('a.recovery_sent_at');
                        });
                })
                ->select(
                    'a.id', 'a.lead_id', 'a.type', 'a.status',
                    'a.starts_at', 'a.location', 'a.assigned_user_id',
                    'a.recovery_sent_at',
                    'l.name as lead_name', 'l.phone as lead_phone',
                    'u.name as assignee_name'
                );

            if (!in_array($user->role, ['owner', 'admin'], true)) {
                $appointmentQuery->where('a.assigned_user_id', $user->id);
            }

            $appointmentTasksToday = (clone $appointmentQuery)
                ->whereDate('a.starts_at', '<=', today())
                ->orderBy('a.starts_at')
                ->limit(20)
                ->get();

            $appointmentTasksTomorrow = (clone $appointmentQuery)
                ->whereIn('a.status', ['scheduled', 'confirmed'])
                ->whereDate('a.starts_at', today()->addDay())
                ->orderBy('a.starts_at')
                ->limit(20)
                ->get();

            $appointmentTasksUpcoming = (clone $appointmentQuery)
                ->whereIn('a.status', ['scheduled', 'confirmed'])
                ->whereDate('a.starts_at', '>', today()->addDay())
                ->orderBy('a.starts_at')
                ->limit(20)
                ->get();
        }

        // Scheduled-status leads without appointment records need their visit details recorded.
        // This is a read-only fallback; it does not invent appointment dates or create records.
        $siteVisitLeadsMissingAppointment = collect();

        if (Schema::hasTable('appointments')) {
            $siteVisitLeadsMissingAppointment = DB::table('leads as l')
                ->leftJoin('users as u', function ($join) {
                    $join->on('u.id', '=', 'l.assigned_to')
                        ->on('u.org_id', '=', 'l.org_id');
                })
                ->where('l.org_id', $org)
                ->where('l.lead_status', 'site_visit_scheduled')
                ->whereNotExists(function ($appointment) {
                    $appointment->select(DB::raw(1))
                        ->from('appointments as existing_appointment')
                        ->whereColumn('existing_appointment.lead_id', 'l.id')
                        ->whereColumn('existing_appointment.org_id', 'l.org_id');
                })
                ->when(!in_array($user->role, ['owner', 'admin'], true), function ($query) use ($user) {
                    $query->where('l.assigned_to', $user->id);
                })
                ->select(
                    'l.id', 'l.name', 'l.phone', 'l.assigned_to',
                    'u.name as assignee_name'
                )
                ->orderByDesc('l.updated_at')
                ->limit(50)
                ->get();
        }

        // Booked leads appear here only when an actual follow-up date exists.
        $bookingQuery = DB::table('leads as l')
            ->leftJoin('users as u', function ($join) {
                $join->on('u.id', '=', 'l.assigned_to')
                    ->on('u.org_id', '=', 'l.org_id');
            })
            ->where('l.org_id', $org)
            ->where('l.lead_status', 'booked')
            ->whereNotNull('l.next_follow_up_at')
            ->select(
                'l.id', 'l.name', 'l.phone', 'l.assigned_to',
                'l.next_follow_up_at', 'u.name as assignee_name'
            );

        if (!in_array($user->role, ['owner', 'admin'], true)) {
            $bookingQuery->where('l.assigned_to', $user->id);
        }

        $bookingTasksToday = (clone $bookingQuery)
            ->whereDate('l.next_follow_up_at', '<=', today())
            ->orderBy('l.next_follow_up_at')
            ->limit(20)
            ->get();

        $bookingTasksTomorrow = (clone $bookingQuery)
            ->whereDate('l.next_follow_up_at', today()->addDay())
            ->orderBy('l.next_follow_up_at')
            ->limit(20)
            ->get();

        $bookingTasksUpcoming = (clone $bookingQuery)
            ->whereDate('l.next_follow_up_at', '>', today()->addDay())
            ->orderBy('l.next_follow_up_at')
            ->limit(20)
            ->get();

        // Scheduled WhatsApp actions are informational only.
        // This dashboard never sends, retries, or changes an automation execution.
        $whatsappTasksToday = collect();
        $whatsappTasksTomorrow = collect();
        $whatsappTasksUpcoming = collect();

        if (
            Schema::hasTable('automation_step_executions') &&
            Schema::hasTable('automation_enrollments') &&
            Schema::hasTable('automation_journeys') &&
            Schema::hasTable('automation_journey_steps')
        ) {
            $whatsappQuery = DB::table('automation_step_executions as e')
                ->join('automation_enrollments as en', function ($join) {
                    $join->on('en.id', '=', 'e.enrollment_id')
                        ->on('en.org_id', '=', 'e.org_id');
                })
                ->join('automation_journeys as j', function ($join) {
                    $join->on('j.id', '=', 'en.journey_id')
                        ->on('j.org_id', '=', 'en.org_id');
                })
                ->join('automation_journey_steps as s', 's.id', '=', 'e.step_id')
                ->join('leads as l', function ($join) {
                    $join->on('l.id', '=', 'en.lead_id')
                        ->on('l.org_id', '=', 'en.org_id');
                })
                ->leftJoin('users as u', function ($join) {
                    $join->on('u.id', '=', 'l.assigned_to')
                        ->on('u.org_id', '=', 'l.org_id');
                })
                ->where('e.org_id', $org)
                ->where('en.org_id', $org)
                ->where('j.org_id', $org)
                ->where('l.org_id', $org)
                ->where('en.status', 'active')
                ->where('j.is_active', true)
                ->where('e.status', 'pending')
                ->where('s.channel', 'whatsapp')
                ->select(
                    'e.id', 'e.scheduled_at',
                    'l.id as lead_id', 'l.name as lead_name',
                    'l.phone as lead_phone', 'l.assigned_to',
                    'u.name as assignee_name',
                    'j.name as journey_name',
                    's.step_number', 's.template_name'
                );

            if (!in_array($user->role, ['owner', 'admin'], true)) {
                $whatsappQuery->where('l.assigned_to', $user->id);
            }

            $whatsappTasksToday = (clone $whatsappQuery)
                ->whereDate('e.scheduled_at', '<=', today())
                ->orderBy('e.scheduled_at')
                ->limit(30)
                ->get();

            $whatsappTasksTomorrow = (clone $whatsappQuery)
                ->whereDate('e.scheduled_at', today()->addDay())
                ->orderBy('e.scheduled_at')
                ->limit(30)
                ->get();

            $whatsappTasksUpcoming = (clone $whatsappQuery)
                ->whereDate('e.scheduled_at', '>', today()->addDay())
                ->orderBy('e.scheduled_at')
                ->limit(30)
                ->get();
        }

        $recentLeads = Lead::where('org_id', $org)
            ->with('assignee')
            ->latest()
            ->take(10)
            ->get();

        // Pending re-engagement tasks, strictly scoped to this organization
        $taskQuery = DB::table('reengagement_executions as e')
            ->join('leads as l', function ($join) {
                $join->on('l.id', '=', 'e.lead_id')
                    ->on('l.org_id', '=', 'e.org_id');
            })
            ->join('reengagement_campaigns as c', function ($join) {
                $join->on('c.id', '=', 'e.campaign_id')
                    ->on('c.org_id', '=', 'e.org_id');
            })
            ->leftJoin('users as u', function ($join) {
                $join->on('u.id', '=', 'e.assigned_to')
                    ->on('u.org_id', '=', 'e.org_id');
            })
            ->where('e.org_id', $org)
            ->where('e.task_status', 'pending')
            ->select(
                'e.id',
                'e.lead_id',
                'e.trigger_day',
                'e.task_due_at',
                'e.assigned_to',
                'e.task_notes',
                'l.name as lead_name',
                'l.phone as lead_phone',
                'u.name as assignee_name',
                'c.name as campaign_name',
                'c.message_text as campaign_instructions'
            );

        // Managers see all organization tasks; team members see only their assignments
        if (!in_array($user->role, ['owner', 'admin'], true)) {
            $taskQuery->where('e.assigned_to', $user->id);
        }

        $todayTasks = (clone $taskQuery)
            ->whereDate('e.task_due_at', '<=', today())
            ->orderBy('e.task_due_at')
            ->limit(10)
            ->get();

        $tomorrowTasks = (clone $taskQuery)
            ->whereDate('e.task_due_at', today()->addDay())
            ->orderBy('e.task_due_at')
            ->limit(10)
            ->get();

        $upcomingTasks = (clone $taskQuery)
            ->whereDate('e.task_due_at', '>', today()->addDay())
            ->orderBy('e.task_due_at')
            ->limit(10)
            ->get();

        return view('dashboard', compact(
            'leadCount', 'newLeads', 'qualified', 'siteVisits', 'booked',
            'callsToday', 'aiCallsToday', 'connectedToday',
            'aiPending', 'aiInitiated', 'aiCompleted',
            'activeCampaigns', 'leadTrend', 'leadSources',
            'appointmentsToday', 'recentLeads',
            'appointmentTasksToday', 'appointmentTasksTomorrow', 'appointmentTasksUpcoming',
            'siteVisitLeadsMissingAppointment',
            'bookingTasksToday', 'bookingTasksTomorrow', 'bookingTasksUpcoming',
            'whatsappTasksToday', 'whatsappTasksTomorrow', 'whatsappTasksUpcoming',
            'todayTasks', 'tomorrowTasks', 'upcomingTasks'
        ));
    }
}
