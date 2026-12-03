<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PlatformAnalyticsController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->is_super_admin, 403);

        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = isset($filters['from'])
            ? Carbon::parse($filters['from'])->startOfDay()
            : now()->subDays(29)->startOfDay();

        $to = isset($filters['to'])
            ? Carbon::parse($filters['to'])->endOfDay()
            : now()->endOfDay();

        $organizations = DB::table('organizations')
            ->select('id', 'name', 'slug', 'is_active', 'meta_page_id', 'created_at')
            ->orderBy('name')
            ->get();

        $groupCounts = function (string $table, ?string $dateColumn = null) use ($from, $to) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'org_id')) {
                return collect();
            }

            $query = DB::table($table);

            if ($dateColumn && Schema::hasColumn($table, $dateColumn)) {
                $query->whereBetween($dateColumn, [$from, $to]);
            }

            return $query->select('org_id')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('org_id')
                ->pluck('total', 'org_id');
        };

        $users = $groupCounts('users');
        $leads = $groupCounts('leads', 'created_at');
        $calls = $groupCounts('calls', 'created_at');
        $campaigns = $groupCounts('campaigns', 'created_at');
        $appointments = $groupCounts('appointments', 'created_at');
        $conversations = $groupCounts('whatsapp_conversations', 'created_at');
        $messages = $groupCounts('whatsapp_messages', 'created_at');

        $aiStatuses = collect();
        if (Schema::hasTable('leads') && Schema::hasColumn('leads', 'ai_initial_call_status')) {
            $aiStatuses = DB::table('leads')
                ->whereBetween('created_at', [$from, $to])
                ->select('org_id', 'ai_initial_call_status')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('org_id', 'ai_initial_call_status')
                ->get()
                ->groupBy('org_id');
        }

        $callStatuses = collect();
        if (Schema::hasTable('calls')) {
            $callStatuses = DB::table('calls')
                ->whereBetween('created_at', [$from, $to])
                ->select('org_id', 'status')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('org_id', 'status')
                ->get()
                ->groupBy('org_id');
        }

        $campaignStatuses = collect();
        if (Schema::hasTable('campaigns')) {
            $campaignStatuses = DB::table('campaigns')
                ->whereBetween('created_at', [$from, $to])
                ->select('org_id', 'status')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('org_id', 'status')
                ->get()
                ->groupBy('org_id');
        }

        $activity = collect();
        if (Schema::hasTable('agent_activity_logs')) {
            $activity = DB::table('agent_activity_logs')
                ->select('org_id')
                ->selectRaw('MAX(created_at) as last_activity')
                ->groupBy('org_id')
                ->pluck('last_activity', 'org_id');
        }

        $lastSessions = collect();
        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            $lastSessions = DB::table('sessions')
                ->join('users', 'sessions.user_id', '=', 'users.id')
                ->whereNotNull('users.org_id')
                ->select('users.org_id')
                ->selectRaw('MAX(sessions.last_activity) as last_activity')
                ->groupBy('users.org_id')
                ->pluck('last_activity', 'users.org_id');
        }

        $tenantRows = $organizations->map(function ($org) use (
            $users, $leads, $calls, $campaigns, $appointments,
            $conversations, $messages, $aiStatuses, $callStatuses,
            $campaignStatuses, $activity, $lastSessions
        ) {
            $id = $org->id;
            $ai = $aiStatuses->get($id, collect());
            $callState = $callStatuses->get($id, collect());
            $campaignState = $campaignStatuses->get($id, collect());

            $aiCounts = [];
            foreach ($ai as $item) {
                $aiCounts[$item->ai_initial_call_status ?? 'unknown'] = (int) $item->total;
            }

            $callStateCounts = [];
            foreach ($callState as $item) {
                $callStateCounts[$item->status ?? 'unknown'] = (int) $item->total;
            }

            $campaignStateCounts = [];
            foreach ($campaignState as $item) {
                $campaignStateCounts[$item->status ?? 'unknown'] = (int) $item->total;
            }

            $lastActivity = $activity->get($id);
            $sessionTimestamp = $lastSessions->get($id);

            if ($sessionTimestamp) {
                $sessionDate = Carbon::createFromTimestamp((int) $sessionTimestamp);
                if (!$lastActivity || $sessionDate->gt(Carbon::parse($lastActivity))) {
                    $lastActivity = $sessionDate->toDateTimeString();
                }
            }

            return [
                'id' => $id,
                'name' => $org->name,
                'slug' => $org->slug,
                'active' => (bool) $org->is_active,
                'meta_connected' => !empty($org->meta_page_id),
                'created_at' => $org->created_at,
                'users' => (int) $users->get($id, 0),
                'leads' => (int) $leads->get($id, 0),
                'calls' => (int) $calls->get($id, 0),
                'campaigns' => (int) $campaigns->get($id, 0),
                'appointments' => (int) $appointments->get($id, 0),
                'conversations' => (int) $conversations->get($id, 0),
                'messages' => (int) $messages->get($id, 0),
                'ai_pending' => $aiCounts['pending'] ?? 0,
                'ai_completed' => $aiCounts['completed'] ?? 0,
                'ai_failed' => ($aiCounts['failed'] ?? 0) + ($aiCounts['unknown'] ?? 0),
                'call_statuses' => $callStateCounts,
                'campaign_statuses' => $campaignStateCounts,
                'last_activity' => $lastActivity,
            ];
        });

        $totals = [
            'organizations' => $organizations->count(),
            'active' => $organizations->where('is_active', 1)->count(),
            'disabled' => $organizations->where('is_active', 0)->count(),
            'users' => $tenantRows->sum('users'),
            'leads' => $tenantRows->sum('leads'),
            'calls' => $tenantRows->sum('calls'),
            'campaigns' => $tenantRows->sum('campaigns'),
            'appointments' => $tenantRows->sum('appointments'),
        ];

        $queueStats = [
            'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
        ];

        return view('admin.analytics', compact(
            'from', 'to', 'tenantRows', 'totals', 'queueStats'
        ));
    }
}
