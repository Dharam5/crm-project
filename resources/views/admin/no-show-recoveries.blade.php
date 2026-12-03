@extends('layouts.app')

@section('content')
<div class="max-w-7xl mx-auto p-4 space-y-5">
    <h1 class="text-2xl font-bold">Manual No Show Recovery Review</h1>
    <p class="text-sm text-slate-500">Read-only queue. No WhatsApp messages are sent from this screen.</p>

    <div class="flex flex-wrap gap-3">
        @forelse($counts as $status => $total)
            <div class="rounded-lg border p-3">
                <div class="text-xs text-slate-500">{{ ucfirst(str_replace('_', ' ', $status)) }}</div>
                <div class="text-xl font-bold">{{ $total }}</div>
            </div>
        @empty
            <p class="text-sm text-slate-500">No recovery records yet.</p>
        @endforelse
    </div>

    <form method="GET" class="flex gap-2">
        <select name="status" class="rounded-lg border-slate-300 text-sm">
            <option value="">All statuses</option>
            @foreach($counts as $status => $total)
                <option value="{{ $status }}" @selected(request('status') === $status)>
                    {{ ucfirst(str_replace('_', ' ', $status)) }}
                </option>
            @endforeach
        </select>
        <button class="rounded-lg bg-slate-800 px-4 py-2 text-sm text-white">Filter</button>
        <a href="{{ route('admin.no-show-recoveries') }}" class="px-3 py-2 text-sm">Reset</a>
    </form>

    <div class="overflow-x-auto rounded-lg border">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-100 text-left">
                <tr>
                    <th class="p-3">Organization / Lead</th>
                    <th class="p-3">Appointment</th>
                    <th class="p-3">Recovery</th>
                    <th class="p-3">Template</th>
                    <th class="p-3">Reason / Status</th>
                    <th class="p-3">Created</th>
                </tr>
            </thead>
            <tbody class="divide-y">
                @forelse($rows as $row)
                    <tr>
                        <td class="p-3">
                            <div class="font-medium">{{ $row->organization }}</div>
                            <div class="text-slate-500">{{ $row->lead_name ?: 'Lead #'.($row->lead_id) }}</div>
                        </td>
                        <td class="p-3">
                            {{ $row->starts_at ?: '—' }}
                            <div class="text-slate-500">{{ $row->appointment_status ?: '—' }}</div>
                        </td>
                        <td class="p-3">
                            {{ $row->status }}
                            <div class="text-slate-500">Attempts: {{ $row->attempt_number }}</div>
                        </td>
                        <td class="p-3">
                            {{ $row->template_name ?: '—' }}
                            <div class="text-slate-500">{{ $row->template_language }}</div>
                        </td>
                        <td class="p-3 max-w-xs whitespace-normal">{{ $row->last_error ?: '—' }}</td>
                        <td class="p-3">{{ $row->created_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-6 text-center text-slate-500">No matching recovery records.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $rows->links() }}
</div>
@endsection
