@extends('layouts.app')

@section('title', 'Integrations & Readiness')
@section('heading', 'Integrations & Readiness')

@section('content')
<div class="space-y-6">

    <div class="bg-slate-900 border border-slate-700 rounded-xl p-5">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <div>
                <h2 class="text-lg font-semibold text-white">Central Dograh Configuration</h2>
                <p class="text-sm text-slate-400 mt-1">Provider credentials are checked securely. Values are never displayed here.</p>
            </div>
            <span class="text-xs text-slate-400">Read-only status</span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            @foreach($dograh as $label => $ready)
                <div class="rounded-lg border border-slate-700 bg-slate-800 p-3">
                    <div class="text-sm text-slate-300">{{ $label }}</div>
                    <div class="mt-2 font-semibold {{ $ready ? 'text-emerald-400' : 'text-amber-400' }}">
                        {{ $ready ? 'Configured' : 'Missing' }}
                    </div>
                </div>
            @endforeach
        </div>

        <p class="text-xs text-slate-400 mt-4">
            AI calling must remain disabled until all required provider settings and organization-level calling safeguards are verified.
        </p>
    </div>

    <div class="bg-slate-900 border border-slate-700 rounded-xl p-5">
        <h2 class="text-lg font-semibold text-white mb-1">Organization Integration Readiness</h2>
        <p class="text-sm text-slate-400 mb-4">Subscription eligibility, service switches, configuration and approved WhatsApp templates.</p>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm text-left">
                <thead class="text-xs uppercase text-slate-400 border-b border-slate-700">
                    <tr>
                        <th class="py-3 pr-4">Organization</th>
                        <th class="py-3 pr-4">Subscription</th>
                        <th class="py-3 pr-4">Access Switch</th>
                        <th class="py-3 pr-4">AI Calling</th>
                        <th class="py-3 pr-4">Calling Hours</th>
                        <th class="py-3 pr-4">WhatsApp</th>
                        <th class="py-3 pr-4">Approved Templates</th>
                        <th class="py-3">Post-call Template</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800 text-slate-200">
                    @forelse($rows as $row)
                        <tr>
                            <td class="py-3 pr-4">
                                <div class="font-medium">{{ $row['name'] }}</div>
                                <div class="text-xs text-slate-500">{{ $row['slug'] }}</div>
                            </td>
                            <td class="py-3 pr-4">
                                <div>{{ $row['package'] }}</div>
                                <div class="text-xs text-slate-400">
                                    {{ ucfirst($row['subscription_status']) }}
                                    @if($row['subscription_expiry'])
                                        · Expires {{ $row['subscription_expiry']->format('d M Y') }}
                                    @endif
                                </div>
                            </td>
                            <td class="py-3 pr-4">
                                {{ $row['active'] && $row['organization_switch'] ? 'Enabled' : 'Blocked' }}
                            </td>
                            <td class="py-3 pr-4">
                                <div>{{ $row['ai_entitled'] ? 'Eligible' : 'Not eligible' }}</div>
                                <div class="text-xs text-slate-400">
                                    {{ $row['ai_switch'] ? 'Switch ON' : 'Switch OFF' }}
                                </div>
                            </td>
                            <td class="py-3 pr-4">
                                {{ $row['calling_hours_ready'] ? 'Configured' : 'Missing' }}
                            </td>
                            <td class="py-3 pr-4">
                                <div>{{ $row['whatsapp_entitled'] ? 'Eligible' : 'Not eligible' }}</div>
                                <div class="text-xs text-slate-400">
                                    {{ $row['whatsapp_configured'] ? 'Credentials configured' : 'Configuration missing' }}
                                    · {{ $row['whatsapp_switch'] ? 'Switch ON' : 'Switch OFF' }}
                                </div>
                            </td>
                            <td class="py-3 pr-4">{{ $row['approved_templates'] }}</td>
                            <td class="py-3">
                                {{ $row['post_call_template_selected'] ? 'Selected' : 'Not selected' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-6 text-center text-slate-400">No organizations found.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="text-xs text-slate-500">
        This page is diagnostic only. It does not change subscriptions, service switches, credentials, consent records, or automation states.
    </div>
</div>
@endsection
