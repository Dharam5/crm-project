@extends('layouts.app')

@section('title', 'SaaS Owner Dashboard')
@section('heading', 'SaaS Owner Dashboard')

@section('content')
@php
    $metaLabels = [
        'not_connected' => 'Not connected',
        'setup_incomplete' => 'Setup incomplete',
        'connected_not_synced' => 'Connected · Not synced',
        'sync_recorded' => 'Sync recorded',
    ];
@endphp

<div class="space-y-6">
    <div class="flex flex-col xl:flex-row xl:items-end xl:justify-between gap-4">
        <div>
            <div class="text-xs font-semibold uppercase tracking-wider text-indigo-600">Platform control centre</div>
            <h1 class="text-2xl font-bold text-slate-900 mt-1">SaaS Owner Dashboard</h1>
            <p class="text-sm text-slate-500 mt-1">A platform-wide view of tenant growth, usage and operational health.</p>
        </div>
        <form method="GET" action="{{ route('admin.analytics') }}" class="flex flex-wrap items-end gap-2 bg-white border rounded-xl p-3">
            <label class="text-xs text-slate-500">From
                <input type="date" name="from" value="{{ $from->toDateString() }}" class="block mt-1 border rounded-lg p-2 text-sm text-slate-800">
            </label>
            <label class="text-xs text-slate-500">To
                <input type="date" name="to" value="{{ $to->toDateString() }}" class="block mt-1 border rounded-lg p-2 text-sm text-slate-800">
            </label>
            <button class="bg-slate-900 hover:bg-slate-700 text-white rounded-lg px-4 py-2 text-sm font-medium">Apply</button>
            <a href="{{ route('admin.analytics') }}" class="text-sm text-slate-500 px-2 py-2">Reset</a>
        </form>
    </div>

    <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
        @foreach([
            ['Total tenants', $totals['organizations'], 'All registered organizations'],
            ['Active tenants', $totals['active'], 'Currently enabled'],
            ['Disabled tenants', $totals['disabled'], 'Currently disabled'],
            ['Team members', $totals['users'], 'Tenant users · current total'],
            ['Leads received', $totals['leads'], 'Selected date range'],
            ['AI calls', $totals['calls'], 'Selected date range'],
            ['Campaigns', $totals['campaigns'], 'Selected date range'],
            ['Appointments', $totals['appointments'], 'Selected date range'],
            ['WhatsApp chats', $totals['conversations'], 'Selected date range'],
            ['WhatsApp messages', $totals['messages'], 'Selected date range'],
            ['Meta connected', $totals['meta_connected'], 'Page configured on tenant'],
            ['Dograh configured', $totals['dograh_configured'], 'Configuration present'],
        ] as [$label, $value, $hint])
            <div class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm">
                <div class="text-xs font-medium text-slate-500">{{ $label }}</div>
                <div class="text-2xl font-bold text-slate-900 mt-2">{{ number_format($value) }}</div>
                <div class="text-xs text-slate-400 mt-1">{{ $hint }}</div>
            </div>
        @endforeach
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
        <div class="bg-white border rounded-xl p-4">
            <div class="flex items-center justify-between gap-3">
                <div class="text-sm font-semibold text-slate-700">Queue waiting</div>
                <span class="text-xs rounded-full px-2 py-1 bg-amber-50 text-amber-700">Pending</span>
            </div>
            <div class="text-3xl font-bold mt-2">{{ number_format($queueStats['pending_jobs']) }}</div>
            <p class="text-xs text-slate-400 mt-1">Jobs not currently reserved.</p>
        </div>
        <div class="bg-white border rounded-xl p-4">
            <div class="flex items-center justify-between gap-3">
                <div class="text-sm font-semibold text-slate-700">Queue processing</div>
                <span class="text-xs rounded-full px-2 py-1 bg-blue-50 text-blue-700">Reserved</span>
            </div>
            <div class="text-3xl font-bold mt-2">{{ number_format($queueStats['reserved_jobs']) }}</div>
            <p class="text-xs text-slate-400 mt-1">Jobs currently marked as reserved.</p>
        </div>
        <div class="bg-white border rounded-xl p-4">
            <div class="flex items-center justify-between gap-3">
                <div class="text-sm font-semibold text-slate-700">Failed queue jobs</div>
                <span class="text-xs rounded-full px-2 py-1 {{ $queueStats['failed_jobs'] ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700' }}">{{ $queueStats['failed_jobs'] ? 'Needs review' : 'Clear' }}</span>
            </div>
            <div class="text-3xl font-bold mt-2 {{ $queueStats['failed_jobs'] ? 'text-red-700' : 'text-slate-900' }}">{{ number_format($queueStats['failed_jobs']) }}</div>
            <p class="text-xs text-slate-400 mt-1">Count only; exception details are not exposed.</p>
        </div>
    </div>

    <div class="bg-white border border-slate-200 rounded-xl overflow-hidden">
        <div class="p-5 border-b flex flex-col md:flex-row md:items-center md:justify-between gap-2">
            <div>
                <h2 class="font-semibold text-slate-900">Tenant operations and health</h2>
                <p class="text-xs text-slate-500 mt-1">Activity window: {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}. Account and team counts are current totals.</p>
            </div>
            <div class="text-xs text-slate-400">{{ number_format($tenantRows->count()) }} tenant accounts</div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wide">
                    <tr>
                        <th class="p-3 text-left">Tenant</th>
                        <th class="p-3 text-left">Account</th>
                        <th class="p-3 text-right">Users</th>
                        <th class="p-3 text-right">Leads</th>
                        <th class="p-3 text-right">AI pending</th>
                        <th class="p-3 text-right">AI done</th>
                        <th class="p-3 text-right">AI failed / unknown</th>
                        <th class="p-3 text-right">Calls</th>
                        <th class="p-3 text-right">Campaigns</th>
                        <th class="p-3 text-right">Appointments</th>
                        <th class="p-3 text-left">Meta lead sync</th>
                        <th class="p-3 text-left">AI provider</th>
                        <th class="p-3 text-right">WhatsApp chats</th>
                        <th class="p-3 text-right">Messages</th>
                        <th class="p-3 text-right">Automation runs</th>
                        <th class="p-3 text-right">CAPI events</th>
                        <th class="p-3 text-left">Last activity</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($tenantRows as $tenant)
                        @php
                            $automationCount = array_sum($tenant['automation_statuses'] ?? []);
                            $capiCount = array_sum($tenant['capi_statuses'] ?? []);
                            $metaStatus = $tenant['meta_status'] ?? 'not_connected';
                        @endphp
                        <tr class="hover:bg-slate-50 align-top">
                            <td class="p-3 min-w-44">
                                <div class="font-semibold text-slate-900">{{ $tenant['name'] }}</div>
                                <div class="text-xs text-slate-400">{{ $tenant['slug'] }}</div>
                                <div class="text-xs text-slate-400 mt-1">Since {{ $tenant['created_at'] ? \Illuminate\Support\Carbon::parse($tenant['created_at'])->format('d M Y') : '—' }}</div>
                            </td>
                            <td class="p-3 whitespace-nowrap">
                                @if($tenant['active'])
                                    <span class="inline-flex rounded-full px-2 py-1 text-xs bg-green-50 text-green-700">Enabled</span>
                                @else
                                    <span class="inline-flex rounded-full px-2 py-1 text-xs bg-red-50 text-red-700">Disabled</span>
                                @endif
                            </td>
                            <td class="p-3 text-right">{{ number_format($tenant['users']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['leads']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['ai_pending']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['ai_completed']) }}</td>
                            <td class="p-3 text-right {{ $tenant['ai_failed'] ? 'text-red-700 font-semibold' : '' }}">{{ number_format($tenant['ai_failed']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['calls']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['campaigns']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['appointments']) }}</td>
                            <td class="p-3 min-w-44">
                                <div class="font-medium {{ $metaStatus === 'sync_recorded' ? 'text-green-700' : ($metaStatus === 'not_connected' ? 'text-slate-500' : 'text-amber-700') }}">{{ $metaLabels[$metaStatus] ?? ucfirst(str_replace('_', ' ', $metaStatus)) }}</div>
                                @if($tenant['meta_last_sync'])
                                    <div class="text-xs text-slate-400 mt-1">{{ \Illuminate\Support\Carbon::parse($tenant['meta_last_sync'])->format('d M Y, H:i') }}</div>
                                    <div class="text-xs text-slate-400">Last sync: {{ number_format($tenant['meta_imported_last_sync']) }} imported · {{ number_format($tenant['meta_failed_last_sync']) }} failed</div>
                                    @if($tenant['meta_has_more'])<div class="text-xs text-amber-600">More pages available</div>@endif
                                @endif
                            </td>
                            <td class="p-3 whitespace-nowrap">
                                @if($tenant['dograh_configured'])
                                    <span class="text-green-700">Configured</span>
                                @else
                                    <span class="text-amber-700">Not configured</span>
                                @endif
                            </td>
                            <td class="p-3 text-right">{{ number_format($tenant['conversations']) }}</td>
                            <td class="p-3 text-right">{{ number_format($tenant['messages']) }}</td>
                            <td class="p-3 text-right">{{ number_format($automationCount) }}</td>
                            <td class="p-3 text-right">{{ number_format($capiCount) }}</td>
                            <td class="p-3 min-w-36 whitespace-nowrap text-xs text-slate-500">
                                {{ $tenant['last_activity'] ? \Illuminate\Support\Carbon::parse($tenant['last_activity'])->format('d M Y, H:i') : 'No activity recorded' }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="17" class="p-10 text-center text-slate-500">No tenant organizations found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="bg-slate-50 border border-slate-200 rounded-xl p-4">
        <h3 class="text-sm font-semibold text-slate-700">Platform monitoring and privacy</h3>
        <p class="text-xs text-slate-500 mt-1">This dashboard displays aggregate operational metrics only. It does not expose passwords, access tokens, API keys, lead contact details, WhatsApp message bodies, recordings, transcripts, raw webhook payloads, queue payloads or exception contents. Meta sync time means the last successfully recorded sync; provider configuration does not prove live provider connectivity.</p>
    </div>
</div>
@endsection
