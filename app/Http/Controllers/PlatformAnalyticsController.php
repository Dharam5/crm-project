<?php

namespace App\Http\Controllers;

use App\Models\Organization;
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

        // Load only integration settings needed for safe status indicators.
        $organizations = Organization::query()
            ->select('id', 'name', 'slug', 'is_active', 'meta_page_id',
                'meta_config', 'whatsapp_config', 'created_at')
            ->orderBy('name')
            ->get();

        $groupCounts = function (
            string $table,
            ?string $dateColumn = null
        ) use ($from, $to) {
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

        $statusCounts = function (
            string $table,
            string $statusColumn,
            ?string $dateColumn = 'created_at'
        ) use ($from, $to) {
            if (
                !Schema::hasTable($table) ||
                !Schema::hasColumn($table, 'org_id') ||
                !Schema::hasColumn($table, $statusColumn)
            ) {
                return collect();
            }

            $query = DB::table($table);

            if ($dateColumn && Schema::hasColumn($table, $dateColumn)) {
                $query->whereBetween($dateColumn, [$from, $to]);
            }

            return $query->select('org_id', $statusColumn)
                ->selectRaw('COUNT(*) as total')
                ->groupBy('org_id', $statusColumn)
                ->get()
                ->groupBy('org_id');
        };

        $users = $groupCounts('users');
        $leads = $groupCounts('leads', 'created_at');
        $calls = $groupCounts('calls', 'created_at');
        $campaigns = $groupCounts('campaigns', 'created_at');
        $appointments = $groupCounts('appointments', 'created_at');
        $conversations = $groupCounts('whatsapp_conversations', 'created_at');
        $messages = $groupCounts('whatsapp_messages', 'created_at');

        $aiStatuses = $statusCounts('leads', 'ai_initial_call_status');
        $callStatuses = $statusCounts('calls', 'status');
        $campaignStatuses = $statusCounts('campaigns', 'status');
        $appointmentStatuses = $statusCounts('appointments', 'status');
        $messageStatuses = $statusCounts('whatsapp_messages', 'status');
        $automationStatuses = $statusCounts('automation_step_executions', 'status');
        $enrollmentStatuses = $statusCounts('automation_enrollments', 'status');
        $capiStatuses = $statusCounts('meta_capi_events', 'status');

        $activity = collect();

        if (Schema::hasTable('agent_activity_logs')) {
            $activity = DB::table('agent_activity_logs')
                ->select('org_id')
                ->selectRaw('MAX(created_at) as last_activity')
                ->groupBy('org_id')
                ->pluck('last_activity', 'org_id');
        }

        $lastSessions = collect();

        if (
            Schema::hasTable('sessions') &&
            Schema::hasColumn('sessions', 'user_id')
        ) {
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
            $campaignStatuses, $appointmentStatuses, $messageStatuses,
            $automationStatuses, $enrollmentStatuses, $capiStatuses,
            $activity, $lastSessions
        ) {
            $id = $org->id;

            $toStatusMap = function ($collection, $column) use ($id) {
                $result = [];

                foreach ($collection->get($id, collect()) as $item) {
                    $key = $item->{$column} ?? 'unknown';
                    $result[$key] = (int) $item->total;
                }

                return $result;
            };

            $aiCounts = $toStatusMap($aiStatuses, 'ai_initial_call_status');
            $callStateCounts = $toStatusMap($callStatuses, 'status');
            $campaignStateCounts = $toStatusMap($campaignStatuses, 'status');

            $appointmentStateCounts = $toStatusMap($appointmentStatuses, 'status');
            $messageStateCounts = $toStatusMap($messageStatuses, 'status');
            $automationStateCounts = $toStatusMap($automationStatuses, 'status');
            $enrollmentStateCounts = $toStatusMap($enrollmentStatuses, 'status');
            $capiStateCounts = $toStatusMap($capiStatuses, 'status');

            $meta = is_array($org->meta_config) ? $org->meta_config : [];
            $sync = is_array($meta['lead_sync'] ?? null)
                ? $meta['lead_sync']
                : [];

            $hasMetaPage = !empty($org->meta_page_id);
            $hasMetaForm = !empty($meta['form_id']);
            $hasMetaToken = !empty(
                $meta['page_access_token'] ?? $meta['access_token'] ?? null
            );

            if (!$hasMetaPage) {
                $metaStatus = 'not_connected';
            } elseif (!$hasMetaForm || !$hasMetaToken) {
                $metaStatus = 'setup_incomplete';
            } elseif (!empty($sync['last_sync_at'])) {
                $metaStatus = 'sync_recorded';
            } else {
                $metaStatus = 'connected_not_synced';
            }

            $dograhConfigured = !empty(config('services.dograh.api_key'))
                && !empty(config('services.dograh.agent_id'))
                && !empty(config('services.dograh.base_url'));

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
                'ai_failed' => ($aiCounts['failed'] ?? 0)
                    + ($aiCounts['unknown'] ?? 0),
                'ai_statuses' => $aiCounts,

                'call_statuses' => $callStateCounts,
                'campaign_statuses' => $campaignStateCounts,
                'appointment_statuses' => $appointmentStateCounts,
                'message_statuses' => $messageStateCounts,
                'automation_statuses' => $automationStateCounts,
                'enrollment_statuses' => $enrollmentStateCounts,
                'capi_statuses' => $capiStateCounts,

                'meta_status' => $metaStatus,
                'meta_last_sync' => $sync['last_sync_at'] ?? null,
                'meta_imported_last_sync' => (int) ($sync['imported'] ?? 0),
                'meta_failed_last_sync' => (int) ($sync['failed'] ?? 0),
                'meta_has_more' => (bool) ($sync['has_more'] ?? false),

                'dograh_configured' => $dograhConfigured,
                'last_activity' => $lastActivity,
            ];
        });

        $totals = [
            'organizations' => $organizations->count(),
            'active' => $organizations->where('is_active', true)->count(),
            'disabled' => $organizations->where('is_active', false)->count(),
            'users' => $tenantRows->sum('users'),
            'leads' => $tenantRows->sum('leads'),
            'calls' => $tenantRows->sum('calls'),
            'campaigns' => $tenantRows->sum('campaigns'),
            'appointments' => $tenantRows->sum('appointments'),
            'conversations' => $tenantRows->sum('conversations'),
            'messages' => $tenantRows->sum('messages'),
            'meta_connected' => $tenantRows->whereNotIn(
                'meta_status', ['not_connected']
            )->count(),
            'meta_sync_failures' => $tenantRows->sum('meta_failed_last_sync'),
            'dograh_configured' => $tenantRows->where('dograh_configured', true)->count(),
        ];

        $queueStats = [
            'pending_jobs' => Schema::hasTable('jobs')
                ? DB::table('jobs')->whereNull('reserved_at')->count() : 0,
            'reserved_jobs' => Schema::hasTable('jobs')
                ? DB::table('jobs')->whereNotNull('reserved_at')->count() : 0,
            'failed_jobs' => Schema::hasTable('failed_jobs')
                ? DB::table('failed_jobs')->count() : 0,
        ];

        return view('admin.analytics', compact(
            'from', 'to', 'tenantRows', 'totals', 'queueStats'
        ));
    }
}
