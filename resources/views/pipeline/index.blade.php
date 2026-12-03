@extends('layouts.app')
@section('title', 'Lead Pipeline')
@section('heading', 'Lead Pipeline')
@section('content')

@php
$statuses = [
    'new_lead'             => ['New Lead',             'bg-blue-100 text-blue-800',   'border-blue-200'],
    'qualified'            => ['Qualified',             'bg-green-100 text-green-800', 'border-green-200'],
    'not_qualified'        => ['Not Qualified',         'bg-red-100 text-red-700',     'border-red-200'],
    'site_visit_scheduled' => ['Site Visit Scheduled',  'bg-yellow-100 text-yellow-800','border-yellow-200'],
    'site_visit_completed' => ['Site Visit Completed',  'bg-purple-100 text-purple-800','border-purple-200'],
    'booked'               => ['Booked',                'bg-emerald-100 text-emerald-800','border-emerald-200'],
];
@endphp

<div class="flex justify-between items-center mb-5">
    <div>
        <h1 class="text-2xl font-bold">Lead Pipeline</h1>
        <p class="text-sm text-slate-500">Drag cards to change stage, or use the dropdown inside each card.</p>
    </div>
    <a href="{{ route('leads.create') }}" class="bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">+ Add lead</a>
</div>

{{-- Pipeline totals row --}}
<div class="grid grid-cols-3 xl:grid-cols-6 gap-2 mb-5">
    @foreach($statuses as $key => [$label, $badge, $border])
    <div class="bg-white border {{ $border }} rounded-xl p-3 text-center">
        <div class="text-xs text-slate-500 mb-0.5">{{ $label }}</div>
        <div class="text-xl font-bold">{{ ($leads[$key] ?? collect())->count() }}</div>
    </div>
    @endforeach
</div>

{{-- Kanban board --}}
<div class="flex gap-4 overflow-x-auto pb-6" id="pipeline-board">
    @foreach($statuses as $statusKey => [$label, $badge, $border])
    <div class="flex-shrink-0 w-64">
        <div class="flex items-center gap-2 mb-3">
            <span class="text-xs font-semibold px-2 py-0.5 rounded-full {{ $badge }}">{{ $label }}</span>
            <span class="text-xs text-slate-400">({{ ($leads[$statusKey] ?? collect())->count() }})</span>
        </div>

        <div class="pipeline-column space-y-2 min-h-24 p-2 rounded-xl bg-slate-100 border {{ $border }}"
             data-status="{{ $statusKey }}"
             id="col-{{ $statusKey }}">

            @foreach(($leads[$statusKey] ?? collect()) as $lead)
            <div class="pipeline-card bg-white rounded-lg p-3 shadow-sm cursor-grab active:cursor-grabbing border border-transparent hover:border-blue-300 hover:shadow-md transition"
                 data-lead-id="{{ $lead->id }}"
                 data-status="{{ $statusKey }}">

                <a href="{{ route('leads.show', $lead) }}" class="block font-medium text-sm text-blue-700 hover:underline mb-1">{{ $lead->name }}</a>
                <div class="text-xs text-slate-400 mb-2">{{ $lead->phone }}</div>

                {{-- Score badge --}}
                @if($lead->score)
                @php $tier = $lead->score >= 75 ? ['HOT','text-green-700 bg-green-50'] : ($lead->score >= 50 ? ['WARM','text-yellow-700 bg-yellow-50'] : ($lead->score >= 25 ? ['COLD','text-orange-600 bg-orange-50'] : ['JUNK','text-slate-500 bg-slate-50'])); @endphp
                <div class="flex justify-between items-center mb-2">
                    <span class="text-xs {{ $tier[1] }} px-1.5 py-0.5 rounded">{{ $tier[0] }}</span>
                    <span class="text-xs text-slate-500">{{ $lead->score }}/100</span>
                </div>
                @endif

                <div class="text-xs text-slate-500 mb-2">{{ $lead->assignee?->name ?? 'Unassigned' }}</div>

                {{-- Status change dropdown (fallback for non-drag) --}}
                <form class="pipeline-status-form" data-lead-id="{{ $lead->id }}">
                    @csrf
                    @method('patch')
                    <select name="lead_status"
                            data-lead-id="{{ $lead->id }}"
                            class="pipeline-select w-full border rounded-lg p-1.5 text-xs bg-white"
                            onchange="submitStatusChange(this)">
                        @foreach($statuses as $opt => [$optLabel])
                        <option value="{{ $opt }}" @selected($statusKey === $opt)>{{ $optLabel }}</option>
                        @endforeach
                    </select>
                </form>
            </div>
            @endforeach
        </div>
    </div>
    @endforeach
</div>

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<script>
const csrfToken = document.querySelector('meta[name=csrf-token]')?.content
    ?? '{{ csrf_token() }}';

// ── Drag-and-drop ──────────────────────────────────────────────────────
document.querySelectorAll('.pipeline-column').forEach(col => {
    Sortable.create(col, {
        group:     'pipeline',
        animation: 150,
        ghostClass:'opacity-40',
        onEnd: async function(evt) {
            const leadId    = evt.item.dataset.leadId;
            const newStatus = evt.to.dataset.status;
            const oldStatus = evt.from.dataset.status;

            if (newStatus === oldStatus) return;

            // Update the hidden select to match
            const sel = evt.item.querySelector('.pipeline-select');
            if (sel) sel.value = newStatus;

            // Show spinner
            evt.item.style.opacity = '0.6';

            try {
                const res = await fetch(`/pipeline/${leadId}`, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ lead_status: newStatus }),
                });

                if (!res.ok) {
                    // Revert
                    evt.from.insertBefore(evt.item, evt.from.children[evt.oldIndex] || null);
                    if (sel) sel.value = oldStatus;
                    console.error('Status update failed', await res.text());
                } else {
                    // Update column counts
                    updateCount(oldStatus, -1);
                    updateCount(newStatus, +1);
                }
            } catch (err) {
                evt.from.insertBefore(evt.item, evt.from.children[evt.oldIndex] || null);
                console.error('Status update error', err);
            } finally {
                evt.item.style.opacity = '1';
            }
        }
    });
});

// ── Dropdown change ───────────────────────────────────────────────────
async function submitStatusChange(select) {
    const leadId    = select.dataset.leadId;
    const newStatus = select.value;
    const card      = select.closest('.pipeline-card');
    const fromCol   = card.closest('.pipeline-column');
    const oldStatus = fromCol.dataset.status;

    if (newStatus === oldStatus) return;

    card.style.opacity = '0.6';

    try {
        const res = await fetch(`/pipeline/${leadId}`, {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json',
            },
            body: JSON.stringify({ lead_status: newStatus }),
        });

        if (res.ok) {
            // Move card to target column
            const targetCol = document.getElementById('col-' + newStatus);
            if (targetCol) {
                card.dataset.status = newStatus;
                targetCol.prepend(card);
                updateCount(oldStatus, -1);
                updateCount(newStatus, +1);
            }
        } else {
            select.value = oldStatus;
        }
    } catch (err) {
        select.value = oldStatus;
        console.error(err);
    } finally {
        card.style.opacity = '1';
    }
}

// ── Update column count badge ─────────────────────────────────────────
function updateCount(status, delta) {
    const col = document.getElementById('col-' + status);
    if (!col) return;
    const badge = col.closest('.flex-shrink-0').querySelector('.text-xs.text-slate-400');
    if (badge) {
        const current = parseInt(badge.textContent.replace(/\D/g,'')) || 0;
        badge.textContent = '(' + Math.max(0, current + delta) + ')';
    }
}
</script>
@endpush

@endsection
