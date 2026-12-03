<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\CrmCall;
use App\Models\Campaign;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'from' => 'nullable|date',
            'to'   => 'nullable|date|after_or_equal:from',
        ]);

        $org  = $request->user()->org_id;
        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])->startOfDay()
            : now()->subDays(29)->startOfDay();
        $to = isset($filters['to'])
            ? Carbon::parse($filters['to'])->endOfDay()
            : now()->endOfDay();

        // ── Lead funnel (canonical 6-status) ───────────────────────────────
        $allLeads = Lead::where('org_id', $org)->whereBetween('created_at', [$from, $to]);

        $leadCount     = (clone $allLeads)->count();
        $newLeadCount  = (clone $allLeads)->where('lead_status', 'new_lead')->count();
        $qualified     = (clone $allLeads)->where('lead_status', 'qualified')->count();
        $notQualified  = (clone $allLeads)->where('lead_status', 'not_qualified')->count();
        $visitScheduled = (clone $allLeads)->where('lead_status', 'site_visit_scheduled')->count();
        $visitCompleted = (clone $allLeads)->where('lead_status', 'site_visit_completed')->count();
        $booked        = (clone $allLeads)->where('lead_status', 'booked')->count();
        $bookedValue   = (clone $allLeads)->where('lead_status', 'booked')->sum('bill_per_month');

        // Legacy compatibility
        $won  = $booked;
        $lost = $notQualified;
        $wonValue = $bookedValue;

        // Conversion rates
        $qualRate       = $leadCount  ? round($qualified     / $leadCount  * 100, 1) : 0;
        $visitRate      = $qualified  ? round($visitScheduled / $qualified  * 100, 1) : 0;
        $showRate       = $visitScheduled ? round($visitCompleted / $visitScheduled * 100, 1) : 0;
        $bookingRate    = $visitCompleted ? round($booked / $visitCompleted * 100, 1) : 0;
        $overallConversion = $leadCount ? round($booked / $leadCount * 100, 1) : 0;

        // ── AI initial call metrics ─────────────────────────────────────────
        $aiPending      = Lead::where('org_id', $org)->where('ai_initial_call_status', 'pending')->count();
        $aiInitiated    = Lead::where('org_id', $org)->whereBetween('ai_initial_call_attempted_at', [$from, $to])->whereNotNull('ai_initial_call_attempted_at')->count();
        $aiCompleted    = Lead::where('org_id', $org)->where('ai_initial_call_status', 'completed')->whereBetween('ai_initial_call_completed_at', [$from, $to])->count();
        $aiNoAnswer     = Lead::where('org_id', $org)->where('ai_initial_call_status', 'no-answer')->count();
        $aiFailed       = Lead::where('org_id', $org)->whereIn('ai_initial_call_status', ['failed', 'unknown'])->count();
        $aiIneligible   = Lead::where('org_id', $org)->where('ai_initial_call_status', 'ineligible')->count();

        // ── Call metrics ───────────────────────────────────────────────────
        $allCalls   = CrmCall::where('org_id', $org)->whereBetween('created_at', [$from, $to]);
        $callCount  = (clone $allCalls)->count();
        $connected  = (clone $allCalls)->whereIn('status', ['completed', 'in_progress'])->count();
        $aiCalls    = (clone $allCalls)->where('initiated_by', 'ai_initial')->count();
        $humanCalls = (clone $allCalls)->where('initiated_by', 'human')->count();
        $appointments = (clone $allCalls)->where('outcome', 'appointment')->count();

        $connRate   = $callCount ? round($connected / $callCount * 100, 1) : 0;

        // Average call duration
        $avgDuration = (clone $allCalls)->where('status', 'completed')->avg('duration_sec') ?? 0;

        // Daily call activity
        $daily = CrmCall::where('org_id', $org)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total,
                SUM(CASE WHEN status="completed" THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN initiated_by="ai_initial" THEN 1 ELSE 0 END) as ai_calls')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        // Daily lead trend
        $dailyLeads = Lead::where('org_id', $org)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        // Lead status funnel
        $statusFunnel = [
            ['label' => 'New Lead',              'value' => $newLeadCount,  'color' => '#3b82f6'],
            ['label' => 'Qualified',             'value' => $qualified,     'color' => '#10b981'],
            ['label' => 'Not Qualified',         'value' => $notQualified,  'color' => '#ef4444'],
            ['label' => 'Site Visit Scheduled',  'value' => $visitScheduled,'color' => '#f59e0b'],
            ['label' => 'Site Visit Completed',  'value' => $visitCompleted,'color' => '#8b5cf6'],
            ['label' => 'Booked',                'value' => $booked,        'color' => '#059669'],
        ];

        // Legacy stages (for backward compat with old analytics view sections)
        $stages = Lead::where('org_id', $org)
            ->select('lead_status as stage', DB::raw('COUNT(*) as total'))
            ->groupBy('lead_status')
            ->get();

        // Lead sources
        $sources = Lead::where('org_id', $org)
            ->whereBetween('created_at', [$from, $to])
            ->select('source', DB::raw('COUNT(*) as total'))
            ->groupBy('source')
            ->orderByDesc('total')
            ->get();

        // Lead score distribution
        $scoreDistribution = Lead::where('org_id', $org)
            ->selectRaw('
                SUM(CASE WHEN score >= 75 THEN 1 ELSE 0 END) as hot,
                SUM(CASE WHEN score >= 50 AND score < 75 THEN 1 ELSE 0 END) as warm,
                SUM(CASE WHEN score >= 25 AND score < 50 THEN 1 ELSE 0 END) as cold,
                SUM(CASE WHEN score < 25 OR score IS NULL THEN 1 ELSE 0 END) as junk
            ')
            ->first();

        // Top campaigns
        $campaigns = Campaign::where('org_id', $org)->withCount([
            'campaignLeads',
            'campaignLeads as calls_started_count' => fn ($q) => $q->whereNotNull('call_id'),
            'campaignLeads as completed_calls_count' => fn ($q) => $q->whereHas('call', fn ($c) => $c->where('status', 'completed')),
            'campaignLeads as appointment_count' => fn ($q) => $q->whereHas('call', fn ($c) => $c->where('outcome', 'appointment')),
        ])->latest()->limit(10)->get();

        // ── WhatsApp metrics ───────────────────────────────────────────────
        $waConversations = $waInbound = $waOutbound = $waDelivered = $waRead = $waAiConversations = 0;

        if (Schema::hasTable('whatsapp_conversations')) {
            $wq = DB::table('whatsapp_conversations')
                ->where('org_id', $org)
                ->whereBetween('created_at', [$from, $to]);
            $waConversations   = (clone $wq)->count();
            $waAiConversations = (clone $wq)->where('ai_enabled', true)->count();
        }

        if (Schema::hasTable('whatsapp_messages')) {
            $wm = DB::table('whatsapp_messages')
                ->where('org_id', $org)
                ->whereBetween('created_at', [$from, $to]);
            $waInbound   = (clone $wm)->where('direction', 'inbound')->count();
            $waOutbound  = (clone $wm)->where('direction', 'outbound')->count();
            $waDelivered = (clone $wm)->whereIn('status', ['delivered', 'read'])->count();
            $waRead      = (clone $wm)->where('status', 'read')->count();
        }

        // ── Appointment metrics ────────────────────────────────────────────
        $apptScheduled = $apptCompleted = $apptNoShow = $apptCancelled = 0;
        if (Schema::hasTable('appointments')) {
            $aq = DB::table('appointments')->where('org_id', $org)->whereBetween('created_at', [$from, $to]);
            $apptScheduled = (clone $aq)->count();
            $apptCompleted = (clone $aq)->where('status', 'completed')->count();
            $apptNoShow    = (clone $aq)->where('status', 'no_show')->count();
            $apptCancelled = (clone $aq)->where('status', 'cancelled')->count();
        }

        // ── Team performance ───────────────────────────────────────────────
        $teamPerformance = Lead::where('org_id', $org)
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('assigned_to')
            ->select(
                'assigned_to',
                DB::raw('COUNT(*) as total_leads'),
                DB::raw('SUM(CASE WHEN lead_status="qualified" THEN 1 ELSE 0 END) as qualified'),
                DB::raw('SUM(CASE WHEN lead_status="booked" THEN 1 ELSE 0 END) as booked')
            )
            ->groupBy('assigned_to')
            ->with('assignee:id,name')
            ->get();

        return view('analytics.index', compact(
            'from', 'to',
            // Funnel
            'leadCount', 'newLeadCount', 'qualified', 'notQualified',
            'visitScheduled', 'visitCompleted', 'booked', 'bookedValue',
            'won', 'lost', 'wonValue',
            'qualRate', 'visitRate', 'showRate', 'bookingRate', 'overallConversion',
            'statusFunnel',
            // AI calls
            'aiPending', 'aiInitiated', 'aiCompleted', 'aiNoAnswer', 'aiFailed', 'aiIneligible',
            // Calls
            'callCount', 'connected', 'aiCalls', 'humanCalls',
            'appointments', 'connRate', 'avgDuration',
            'daily', 'dailyLeads',
            // Misc
            'stages', 'sources', 'scoreDistribution', 'campaigns',
            // WhatsApp
            'waConversations', 'waInbound', 'waOutbound', 'waDelivered', 'waRead', 'waAiConversations',
            // Appointments
            'apptScheduled', 'apptCompleted', 'apptNoShow', 'apptCancelled',
            // Team
            'teamPerformance'
        ));
    }
}
