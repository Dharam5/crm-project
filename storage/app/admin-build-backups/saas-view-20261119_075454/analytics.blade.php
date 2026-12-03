@extends('layouts.app')

@section('title', 'Platform Analytics')
@section('heading', 'Platform Analytics & Monitoring')

@section('content')
<div class="flex flex-wrap items-start justify-between gap-4 mb-6">
    <div>
        <h1 class="text-2xl font-bold">Platform Analytics & Monitoring</h1>
        <p class="text-sm text-slate-500 mt-1">
            Cross-tenant operational overview. Tenant contact records and integration secrets are not displayed.
        </p>
    </div>

    <form method="GET" action="{{ route('admin.analytics') }}" class="flex flex-wrap items-center gap-2">
        <input type="date" name="from" value="{{ $from->toDateString() }}" class="border rounded-lg p-2 text-sm">
        <input type="date" name="to" value="{{ $to->toDateString() }}" class="border rounded-lg p-2 text-sm">
        <button class="bg-slate-900 text-white rounded-lg px-4 py-2 text-sm">Apply</button>
        <a href="{{ route('admin.analytics') }}" class="text-sm text-slate-500 underline">Reset</a>
    </form>
</div>

<div class="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-8 gap-3 mb-6">
    @foreach([
        ['Organizations', $totals['organizations']],
        ['Active', $totals['active']],
        ['Disabled', $totals['disabled']],
        ['Team members', $totals['users']],
        ['Leads', $totals['leads']],
        ['Calls', $totals['calls']],
        ['Campaigns', $totals['campaigns']],
        ['Appointments', $totals['appointments']],
    ] as [$label, $value])
        <div class="bg-white border rounded-xl p-4">
            <div class="text-xs text-slate-500">{{ $label }}</div>
            <div class="text-2xl font-bold mt-1">{{ number_format($value) }}</div>
        </div>
    @endforeach
</div>

<div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-6">
    <div class="bg-white border rounded-xl p-4">
        <div class="text-xs text-slate-500">Queued jobs across platform</div>
        <div class="text-2xl font-bold mt-1">{{ number_format($queueStats['pending_jobs']) }}</div>
        <p class="text-xs text-slate-400 mt-1">Aggregate count only; job payloads are not inspected or displayed.</p>
    </div>
    <div class="bg-white border rounded-xl p-4">
        <div class="text-xs text-slate-500">Failed jobs across platform</div>
        <div class="text-2xl font-bold mt-1 {{ $queueStats['failed_jobs'] ? 'text-red-700' : 'text-green-700' }}">
            {{ number_format($queueStats['failed_jobs']) }}
        </div>
        <p class="text-xs text-slate-400 mt-1">Aggregate count only; exception text and payloads are kept private.</p>
    </div>
</div>

<div class="bg-white border rounded-xl overflow-hidden">
    <div class="p-5 border-b">
        <h2 class="font-semibold">Tenant account health</h2>
        <p class="text-xs text-slate-500 mt-1">
            Metrics use the selected date range: {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}.
            User and organization counts are current totals.
        </p>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 text-slate-500 text-left">
                <tr>
                    <th class="p-3">Organization</th>
                    <th class="p-3">Account</th>
                    <th class="p-3">Users</th>
                    <th class="p-3">Leads</th>
                    <th class="p-3">Calls</th>
                    <th class="p-3">AI pending</th>
                    <th class="p-3">AI completed</th>
                    <th class="p-3">AI failed/unknown</th>
                    <th class="p-3">Campaigns</th>
                    <th class="p-3">Appointments</th>
                    <th class="p-3">Meta</th>
                    <th class="p-3">Last activity</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse($tenantRows as $tenant)
                    <tr class="hover:bg-slate-50">
                        <td class="p-3">
                            <div class="font-semibold">{{ $tenant['name'] }}</div>
                            <div class="text-xs text-slate-400">{{ $tenant['slug'] }}</div>
                        </td>
                        <td class="p-3">
                            @if($tenant['active'])
                                <span class="text-green-700 font-medium">Enabled</span>
                            @else
                                <span class="text-red-700 font-medium">Disabled</span>
                            @endif
                        </td>
                        <td class="p-3">{{ number_format($tenant['users']) }}</td>
                        <td class="p-3">{{ number_format($tenant['leads']) }}</td>
                        <td class="p-3">{{ number_format($tenant['calls']) }}</td>
                        <td class="p-3">{{ number_format($tenant['ai_pending']) }}</td>
                        <td class="p-3">{{ number_format($tenant['ai_completed']) }}</td>
                        <td class="p-3 {{ $tenant['ai_failed'] ? 'text-red-700 font-semibold' : '' }}">
                            {{ number_format($tenant['ai_failed']) }}
                        </td>
                        <td class="p-3">{{ number_format($tenant['campaigns']) }}</td>
                        <td class="p-3">{{ number_format($tenant['appointments']) }}</td>
                        <td class="p-3">
                            @if($tenant['meta_connected'])
                                <span class="text-green-700">Page linked</span>
                            @else
                                <span class="text-amber-700">Not linked</span>
                            @endif
                        </td>
                        <td class="p-3 whitespace-nowrap text-xs text-slate-500">
                            {{ $tenant['last_activity'] ? \Illuminate\Support\Carbon::parse($tenant['last_activity'])->format('d M Y, H:i') : 'No activity recorded' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="12" class="p-8 text-center text-slate-500">No tenant organizations found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="mt-4 text-xs text-slate-500">
    Monitoring is aggregate-only. This dashboard does not expose passwords, access tokens, API keys,
    lead contact details, message bodies, recordings, transcripts, raw webhook payloads or job exceptions.
</div>
@endsection
