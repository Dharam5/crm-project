@extends('layouts.app')
@section('title', $lead->name)
@section('heading', 'Lead Details')
@section('content')

@php
$statusLabels = [
    'new_lead'             => 'New Lead',
    'qualified'            => 'Qualified',
    'not_qualified'        => 'Not Qualified',
    'site_visit_scheduled' => 'Site Visit Scheduled',
    'site_visit_completed' => 'Site Visit Completed',
    'booked'               => 'Booked',
];
$statusColors = [
    'new_lead'             => 'bg-blue-100 text-blue-800',
    'qualified'            => 'bg-green-100 text-green-800',
    'not_qualified'        => 'bg-red-100 text-red-700',
    'site_visit_scheduled' => 'bg-yellow-100 text-yellow-800',
    'site_visit_completed' => 'bg-purple-100 text-purple-800',
    'booked'               => 'bg-emerald-100 text-emerald-800',
];
$score = $lead->score ?? 0;
$tier  = $score >= 75 ? 'HOT' : ($score >= 50 ? 'WARM' : ($score >= 25 ? 'COLD' : 'JUNK'));
$tierColor = ['HOT'=>'text-green-700 bg-green-50','WARM'=>'text-yellow-700 bg-yellow-50','COLD'=>'text-orange-700 bg-orange-50','JUNK'=>'text-slate-500 bg-slate-50'][$tier];
@endphp

{{-- Header --}}
<div class="flex flex-wrap justify-between gap-4 mb-5">
    <div class="flex items-center gap-4">
        <div>
            <div class="flex items-center gap-3 flex-wrap">
                <h1 class="text-2xl font-bold">{{ $lead->name }}</h1>
                <span class="text-sm px-3 py-1 rounded-full {{ $statusColors[$lead->lead_status ?? 'new_lead'] ?? 'bg-slate-100 text-slate-700' }}">
                    {{ $statusLabels[$lead->lead_status ?? 'new_lead'] ?? 'New Lead' }}
                </span>
                <span class="text-sm font-bold px-3 py-1 rounded-full {{ $tierColor }}">
                    {{ $tier }} {{ $score }}/100
                </span>
            </div>
            <p class="text-slate-500 text-sm mt-1">{{ $lead->phone }} @if($lead->email) · {{ $lead->email }} @endif · Lead #{{ $lead->id }}</p>
        </div>
    </div>
    <div class="flex gap-2 flex-wrap">
        @if(auth()->user()->role==='owner'||auth()->user()->role==='admin'||in_array('calls.initiate',auth()->user()->permissions??[]))
        <form method="post" action="{{ route('leads.call', $lead) }}">
            @csrf
            <button class="bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">📞 Manual call</button>
        </form>
        @endif
        <a href="#lead-site-visit"
           class="bg-yellow-600 text-white px-4 py-2 rounded-lg text-sm font-medium">📅 Schedule visit</a>
        <a href="{{ route('leads.index') }}" class="border px-4 py-2 rounded-lg text-sm">← Back</a>
    </div>
</div>

<div class="grid lg:grid-cols-3 gap-5 mb-5">

    {{-- ── Col 1: Lead info ─────────────────────────────────────────── --}}
    <div class="space-y-5">
        <form method="post" action="{{ route('leads.update', $lead) }}" class="bg-white border rounded-xl p-5">
            @csrf @method('put')
            <h2 class="font-semibold mb-4">Lead Information</h2>
            <div class="space-y-3">
                <div>
                    <label class="text-xs font-medium text-slate-700">Full name</label>
                    <input name="name" value="{{ $lead->name }}" class="mt-1 w-full border rounded-lg p-2 text-sm">
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Phone</label>
                    <input name="phone" value="{{ $lead->phone }}" class="mt-1 w-full border rounded-lg p-2 text-sm">
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">City</label>
                    <input name="location_city" value="{{ $lead->location_city }}" class="mt-1 w-full border rounded-lg p-2 text-sm">
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">State</label>
                    <input name="location_state" value="{{ $lead->location_state }}" class="mt-1 w-full border rounded-lg p-2 text-sm">
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Property interest</label>
                    <input value="{{ $lead->property_requirement }}" readonly class="mt-1 w-full border rounded-lg p-2 text-sm bg-slate-50">
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Buying timeframe</label>
                    <input value="{{ $lead->buying_timeframe }}" readonly class="mt-1 w-full border rounded-lg p-2 text-sm bg-slate-50">
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Lead score (manual override)</label>
                    <input type="number" name="score" value="{{ $lead->score }}" min="0" max="100"
                        @disabled(!($scoreEditingEnabled ?? false))
                        class="mt-1 w-full border rounded-lg p-2 text-sm disabled:bg-slate-100 disabled:text-slate-500">
                    @if(!($scoreEditingEnabled ?? false))
                        <p class="mt-1 text-xs text-amber-700">Manual score editing will be enabled after lead scoring is initialized.</p>
                    @else
                        <p class="mt-1 text-xs text-slate-500">Changing this value marks the score as manual and stops automatic recalculation.</p>
                    @endif
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Assign to</label>
                    <select name="assigned_to" class="mt-1 w-full border rounded-lg p-2 text-sm">
                        <option value="">Unassigned</option>
                        @foreach($teamMembers as $u)
                        <option value="{{ $u->id }}" @selected($lead->assigned_to == $u->id)>{{ $u->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Next follow-up</label>
                    <input type="datetime-local" name="next_follow_up_at" value="{{ $lead->next_follow_up_at?->format('Y-m-d\TH:i') }}" class="mt-1 w-full border rounded-lg p-2 text-sm">
                </div>
            </div>
            <button class="mt-4 bg-slate-900 text-white px-4 py-2 rounded-lg text-sm w-full">Save changes</button>
        </form>

        {{-- Score signals --}}
        <div class="bg-white border rounded-xl p-5">
            <div class="flex items-center justify-between gap-2 mb-3">
                <h2 class="font-semibold">Lead Score Breakdown</h2>
                <span class="text-xs text-slate-500">{{ ucfirst($scoreSource ?? 'legacy') }} score</span>
            </div>
            @if(isset($scoreSignals) && $scoreSignals->count())
            <div class="space-y-2">
                @foreach($scoreSignals as $sig)
                <div class="flex justify-between items-center text-sm">
                    <span class="text-slate-600 capitalize">{{ str_replace('_',' ',$sig->signal) }}</span>
                    <span class="font-semibold {{ $sig->points > 0 ? 'text-green-700' : 'text-red-700' }}">
                        {{ $sig->points > 0 ? '+' : '' }}{{ $sig->points }}
                    </span>
                </div>
                @endforeach
                <div class="border-t pt-2 flex justify-between font-bold">
                    <span>Total score</span>
                    <span class="{{ $tierColor }} px-2 py-0.5 rounded text-sm">{{ $score }} — {{ $tier }}</span>
                </div>
            </div>
            @else
                <p class="text-sm text-slate-500">No automatic score breakdown is available yet. The score will be calculated after scoring is enabled.</p>
            @endif
        </div>
    </div>

    {{-- ── Col 2: Status + AI call + history ───────────────────────── --}}
    <div class="space-y-5">
        <section class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">Lead Status</h2>
            <p class="text-xs text-slate-500 mb-3">AI changes status only when real customer conversation provides evidence. No answer or busy leaves status unchanged.</p>
            <form method="post" action="{{ route('leads.status', $lead) }}" class="space-y-2">
                @csrf @method('patch')
                <select name="lead_status" class="w-full border rounded-lg p-2 text-sm">
                    @foreach($statusLabels as $key => $label)
                    <option value="{{ $key }}" @selected(($lead->lead_status ?: 'new_lead') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <input name="change_reason" class="w-full border rounded-lg p-2 text-sm" placeholder="Reason for change (optional)">
                <button class="w-full bg-blue-700 text-white px-4 py-2 rounded-lg text-sm">Update status</button>
            </form>
        </section>

        {{-- AI Call status --}}
        <section class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">AI Initial Call</h2>
            @php
            $aiStatus = $lead->ai_initial_call_status ?? 'not_applicable';
            $aiStatusColors = ['pending'=>'bg-blue-100 text-blue-800','initiated'=>'bg-yellow-100 text-yellow-800','completed'=>'bg-green-100 text-green-800','no-answer'=>'bg-slate-100 text-slate-700','failed'=>'bg-red-100 text-red-700','ineligible'=>'bg-orange-100 text-orange-700','not_applicable'=>'bg-slate-100 text-slate-500'];
            @endphp
            <div class="flex justify-between items-center mb-2">
                <span class="text-sm text-slate-600">Status</span>
                <span class="text-xs px-2 py-0.5 rounded-full {{ $aiStatusColors[$aiStatus] ?? 'bg-slate-100 text-slate-700' }}">{{ ucfirst(str_replace(['-','_'],' ',$aiStatus)) }}</span>
            </div>
            <div class="flex justify-between items-center mb-2">
                <span class="text-sm text-slate-600">Attempts</span>
                <span class="font-semibold">{{ $lead->ai_initial_call_count ?? 0 }} / 1</span>
            </div>
            @if($lead->ai_initial_call_attempted_at)
            <div class="flex justify-between items-center mb-2">
                <span class="text-sm text-slate-600">Attempted at</span>
                <span class="text-xs text-slate-500">{{ $lead->ai_initial_call_attempted_at->format('d M, h:i A') }}</span>
            </div>
            @endif
            @if($lead->ai_initial_call_outcome)
            <div class="mt-2 p-2 bg-slate-50 rounded text-xs text-slate-700">
                Outcome: {{ $lead->ai_initial_call_outcome }}
            </div>
            @endif
            <div class="mt-3 text-xs text-slate-500 bg-amber-50 border border-amber-200 rounded p-2">
                One-time rule: AI never re-dials or follows up. Subsequent contact via WhatsApp or manual call only.
            </div>
        </section>

        {{-- Phone Call Consent & DND --}}
        <section class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">Phone Call Consent & DND</h2>

            <div class="flex justify-between items-center mb-3">
                <span class="text-sm text-slate-600">Active phone suppression</span>
                <span class="text-xs px-2 py-1 rounded-full {{ $phoneCallSuppressed ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700' }}">
                    {{ $phoneCallSuppressed ? 'Blocked' : 'Not blocked' }}
                </span>
            </div>

            @if($phoneCallSuppression)
                <div class="border border-red-200 bg-red-50 rounded-lg p-3 mb-3 text-xs">
                    <strong class="text-red-800">Suppression reason: {{ $phoneCallSuppression->reason }}</strong>
                    <p class="text-slate-600 mt-1">
                        Recorded: {{ $phoneCallSuppression->suppressed_at?->format('d M Y, h:i A') }}
                    </p>
                    @if($phoneCallSuppression->notes)
                        <p class="text-slate-700 mt-1 whitespace-pre-line">{{ $phoneCallSuppression->notes }}</p>
                    @endif

                    @if(in_array(auth()->user()->role, ['owner', 'admin'], true))
                        <form method="POST"
                              action="{{ route('phone-suppressions.release', [$lead->id, $phoneCallSuppression->id]) }}"
                              class="border-t border-red-200 mt-3 pt-3 space-y-2">
                            @csrf
                            @method('PATCH')
                            <label class="block font-semibold text-slate-700">Reason for releasing suppression (required)</label>
                            <textarea name="release_notes" required minlength="5" maxlength="5000"
                                      class="w-full border rounded-lg p-2"
                                      placeholder="Document verification and reason for release"></textarea>
                            <button type="submit" class="bg-amber-700 text-white rounded-lg px-3 py-2">
                                Release suppression
                            </button>
                            <p class="text-slate-500">Releasing DND does not restore phone-call consent.</p>
                        </form>
                    @endif
                </div>
            @endif

            <h3 class="text-sm font-semibold mb-2">Suppression audit history</h3>
            @forelse($phoneCallSuppressionHistory as $suppressionRecord)
                <div class="border rounded-lg p-3 mb-2 text-xs">
                    <div class="flex justify-between items-center gap-2">
                        <strong>{{ ucfirst(str_replace('_', ' ', $suppressionRecord->reason)) }}</strong>
                        <span class="px-2 py-1 rounded-full {{ $suppressionRecord->is_active ? 'bg-red-100 text-red-700' : 'bg-slate-100 text-slate-700' }}">
                            {{ $suppressionRecord->is_active ? 'Active / blocked' : 'Released' }}
                        </span>
                    </div>
                    <p class="text-slate-600 mt-1">
                        Suppressed: {{ $suppressionRecord->suppressed_at?->format('d M Y, h:i A') ?? 'Not recorded' }}
                        @if($suppressionRecord->recorder)
                            · By {{ $suppressionRecord->recorder->name }}
                        @endif
                    </p>
                    @if($suppressionRecord->source)
                        <p class="text-slate-600">Source: {{ $suppressionRecord->source }}</p>
                    @endif
                    @if($suppressionRecord->notes)
                        <p class="text-slate-700 mt-1 whitespace-pre-line">{{ $suppressionRecord->notes }}</p>
                    @endif

                    @if(!$suppressionRecord->is_active)
                        <div class="border-t mt-2 pt-2">
                            <p class="text-slate-700 font-semibold">
                                Released: {{ $suppressionRecord->released_at?->format('d M Y, h:i A') ?? 'Timestamp unavailable' }}
                                @if($suppressionRecord->releasedBy)
                                    · By {{ $suppressionRecord->releasedBy->name }}
                                @endif
                            </p>
                            @if($suppressionRecord->release_notes)
                                <p class="text-slate-600 mt-1 whitespace-pre-line">
                                    Release reason: {{ $suppressionRecord->release_notes }}
                                </p>
                            @endif
                        </div>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500 mb-3">No phone suppression history for this number.</p>
            @endforelse

            <h3 class="text-sm font-semibold mb-2">Consent evidence</h3>
            @forelse($phoneCallConsents as $consent)
                <div class="border rounded-lg p-3 mb-2 text-xs">
                    <div class="flex justify-between gap-2">
                        <strong>{{ ucfirst($consent->status) }}</strong>
                        <span class="text-slate-500">{{ $consent->created_at?->format('d M Y, h:i A') }}</span>
                    </div>
                    <div class="text-slate-600 mt-1">Source: {{ $consent->source }}</div>
                    @if($consent->evidence_reference)
                        <div class="text-slate-600 break-all">Reference: {{ $consent->evidence_reference }}</div>
                    @endif
                    @if($consent->evidence_notes)
                        <p class="text-slate-600 mt-1 whitespace-pre-line">{{ $consent->evidence_notes }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500 mb-3">No phone-call consent evidence recorded. AI calls remain blocked.</p>
            @endforelse

            @if(!$phoneCallSuppressed)
                <form method="POST" action="{{ route('leads.phone-consent.revoke', $lead->id) }}" class="border-t pt-3 mt-3 space-y-2">
                    @csrf
                    <h3 class="text-sm font-semibold">Record customer opt-out / revoke consent</h3>
                    <select name="source" required class="w-full border rounded-lg p-2 text-sm">
                        <option value="">Select opt-out source</option>
                        <option value="inbound_call">Inbound call</option>
                        <option value="inbound_message">Inbound message</option>
                        <option value="customer_request">Customer request</option>
                        <option value="other">Other</option>
                    </select>
                    <input name="evidence_reference" class="w-full border rounded-lg p-2 text-sm" placeholder="Evidence reference (optional)">
                    <textarea name="evidence_notes" required minlength="5" maxlength="5000" class="w-full border rounded-lg p-2 text-sm" placeholder="Record how and when the customer opted out"></textarea>
                    <button class="bg-red-600 text-white rounded-lg px-3 py-2 text-sm">Revoke consent and block calls</button>
                </form>
            @endif

            @if(!$phoneCallSuppressed)
                <form method="POST" action="{{ route('leads.phone-suppression.store', $lead->id) }}" class="border-t pt-3 mt-3 space-y-2">
                    @csrf
                    <h3 class="text-sm font-semibold">Add internal / regulatory DND</h3>
                    <select name="reason" required class="w-full border rounded-lg p-2 text-sm">
                        <option value="">Select suppression reason</option>
                        <option value="internal_dnd">Internal DND</option>
                        <option value="regulatory_dnd">Regulatory DND</option>
                        <option value="other">Other</option>
                    </select>
                    <select name="source" required class="w-full border rounded-lg p-2 text-sm">
                        <option value="">Select source</option>
                        <option value="inbound_call">Inbound call</option>
                        <option value="inbound_message">Inbound message</option>
                        <option value="customer_request">Customer request</option>
                        <option value="compliance_review">Compliance review</option>
                        <option value="other">Other</option>
                    </select>
                    <input name="evidence_reference" class="w-full border rounded-lg p-2 text-sm" placeholder="Evidence reference (optional)">
                    <textarea name="notes" required minlength="5" maxlength="5000" class="w-full border rounded-lg p-2 text-sm" placeholder="Reason and supporting details"></textarea>
                    <button class="bg-slate-800 text-white rounded-lg px-3 py-2 text-sm">Add call suppression</button>
                </form>
            @endif
        </section>

        {{-- Status history --}}
        <section class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">Status History</h2>
            @forelse($lead->statusHistory ?? [] as $h)
            <div class="text-sm py-2 border-b last:border-0">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="text-slate-500">{{ $statusLabels[$h->from_status] ?? 'Created' }}</span>
                    <span class="text-slate-400">→</span>
                    <strong>{{ $statusLabels[$h->to_status] ?? $h->to_status }}</strong>
                </div>
                <div class="text-xs text-slate-400 mt-0.5">
                    {{ $h->user?->name ?? ($h->change_source === 'ai_conversation' ? 'AI' : 'System') }}
                    · {{ \Carbon\Carbon::parse($h->changed_at)->format('d M Y, h:i A') }}
                    @if($h->change_reason) · {{ $h->change_reason }} @endif
                </div>
            </div>
            @empty
            <p class="text-sm text-slate-500">No status changes yet.</p>
            @endforelse
        </section>
    </div>

    {{-- ── Col 3: Visit selection + Meta attribution + CAPI ─────────── --}}
    <div class="space-y-5">

        @if(auth()->user()->role === 'owner' || auth()->user()->role === 'admin' || in_array('leads.edit', auth()->user()->permissions ?? []))
            @if(\Illuminate\Support\Facades\Schema::hasTable('appointments') && \Illuminate\Support\Facades\Schema::hasTable('appointment_events'))
            <section id="lead-site-visit" class="bg-white border border-yellow-200 rounded-xl p-4 scroll-mt-6">
                <div class="flex items-start justify-between gap-2 mb-3">
                    <div>
                        <h2 class="font-semibold">Site Visit Calendar</h2>
                        <p class="text-xs text-slate-500 mt-1">Select a date and visit time</p>
                    </div>
                    <span class="text-xs rounded-full bg-blue-50 text-blue-700 px-2 py-1 whitespace-nowrap">IST</span>
                </div>

                @if(session('success'))
                    <div class="mb-3 rounded-lg bg-green-50 text-green-800 text-xs p-2">{{ session('success') }}</div>
                @endif

                @if($errors->any())
                    <div class="mb-3 rounded-lg bg-red-50 text-red-700 text-xs p-2">
                        @foreach($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                @endif

                @php
                    $activeVisit = $appointments->first(fn ($appointment) =>
                        in_array($appointment->status, ['scheduled', 'confirmed'], true)
                    );
                @endphp

                <form method="POST" action="{{ route('leads.appointments.store', $lead) }}" class="space-y-3">
                    @csrf

                    <div class="flex items-center justify-between gap-2">
                        <button type="button" id="visit-prev-month" class="border rounded-lg px-3 py-1 text-sm" aria-label="Previous month">‹</button>
                        <div id="visit-month-label" class="font-semibold text-sm text-center"></div>
                        <button type="button" id="visit-next-month" class="border rounded-lg px-3 py-1 text-sm" aria-label="Next month">›</button>
                    </div>

                    <div class="grid grid-cols-7 gap-1 text-center text-xs text-slate-500">
                        <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
                    </div>
                    <div id="visit-calendar-days" class="grid grid-cols-7 gap-1"></div>

                    <div class="border-t pt-3">
                        <label class="block text-xs font-semibold text-slate-700 mb-2">Quick time selection</label>
                        <div id="visit-time-slots" class="grid grid-cols-3 gap-1.5"></div>
                    </div>

                    <div>
                        <label for="visit-custom-time" class="block text-xs font-semibold text-slate-700 mb-1">Or choose a custom time</label>
                        <input id="visit-custom-time" type="time" step="60"
                            class="w-full border rounded-lg px-3 py-2 text-sm">
                        <p class="text-xs text-slate-400 mt-1">Use any available time in Indian Standard Time.</p>
                    </div>

                    <div>
                        <label for="visit-starts-at" class="block text-xs font-semibold text-slate-700 mb-1">Selected visit date and time</label>
                        <input id="visit-starts-at" name="starts_at" type="datetime-local" required readonly
                            value="{{ old('starts_at', $activeVisit && $activeVisit->starts_at ? \Carbon\Carbon::parse($activeVisit->starts_at, config('app.timezone', 'Asia/Kolkata'))->format('Y-m-d\\TH:i') : '') }}"
                            class="w-full border rounded-lg px-3 py-2 text-sm bg-slate-50">
                    </div>

                    <details class="border rounded-lg p-2">
                        <summary class="cursor-pointer text-xs font-medium text-slate-700">Assignment and visit details (optional)</summary>
                        <div class="space-y-2 mt-3">
                            <div>
                                <label class="block text-xs text-slate-600 mb-1" for="visit-assignee">Assigned team member</label>
                                <select id="visit-assignee" name="assigned_user_id" class="w-full border rounded-lg px-3 py-2 text-sm">
                                    <option value="">Unassigned</option>
                                    @foreach($teamMembers as $member)
                                        <option value="{{ $member->id }}" @selected(old('assigned_user_id', $activeVisit?->assigned_user_id) == $member->id)>{{ $member->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs text-slate-600 mb-1" for="visit-location">Visit location</label>
                                <input id="visit-location" name="location" maxlength="191" value="{{ old('location', $activeVisit?->location) }}"
                                    class="w-full border rounded-lg px-3 py-2 text-sm" placeholder="Project / site location">
                            </div>
                            <div>
                                <label class="block text-xs text-slate-600 mb-1" for="visit-notes">Notes</label>
                                <textarea id="visit-notes" name="notes" rows="2" maxlength="2000"
                                    class="w-full border rounded-lg px-3 py-2 text-sm"
                                    placeholder="Customer preference or instructions">{{ old('notes', $activeVisit?->notes) }}</textarea>
                            </div>
                        </div>
                    </details>

                    <button type="submit" class="w-full bg-yellow-600 hover:bg-yellow-700 text-white rounded-lg px-4 py-2.5 text-sm font-semibold">
                        {{ $activeVisit ? 'Update site visit' : 'Save site visit' }}
                    </button>
                </form>
            </section>
            @else
                <section class="bg-white border rounded-xl p-4">
                    <h2 class="font-semibold">Site Visit Calendar</h2>
                    <p class="text-xs text-amber-700 mt-2">Booking is unavailable until appointment-history setup is complete.</p>
                </section>
            @endif
        @endif

        <section class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">Meta Ads Attribution</h2>
            <div class="space-y-2 text-sm">
                @foreach([
                    'Platform'      => $lead->meta_platform,
                    'Campaign'      => $lead->meta_campaign_name,
                    'Ad Set'        => $lead->meta_adset_name,
                    'Ad'            => $lead->meta_ad_name,
                    'Form'          => $lead->meta_form_name,
                    'Organic'       => is_null($lead->meta_is_organic) ? null : ($lead->meta_is_organic ? 'Yes' : 'No'),
                    'Lead created'  => $lead->meta_created_time,
                ] as $label => $value)
                @if($value)
                <div class="flex justify-between gap-2">
                    <span class="text-slate-500">{{ $label }}</span>
                    <span class="font-medium text-right max-w-[55%] truncate" title="{{ $value }}">{{ $value }}</span>
                </div>
                @endif
                @endforeach
            </div>
            <div class="mt-3 text-xs text-slate-400 border-t pt-2">
                Meta Lead ID: {{ $lead->meta_lead_id ?: '—' }}
            </div>
        </section>

        {{-- CAPI events for this lead --}}
        @if(isset($capiEvents) && $capiEvents->count())
        <section class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">CAPI Event History</h2>
            @foreach($capiEvents as $e)
            <div class="flex justify-between items-center py-1.5 border-b last:border-0 text-sm">
                <span class="font-mono text-xs text-blue-800 bg-blue-50 px-2 py-0.5 rounded">{{ $e->event_name }}</span>
                <span class="text-xs {{ match($e->status){'sent'=>'text-green-700','pending'=>'text-yellow-700','processing'=>'text-blue-700','failed'=>'text-red-700','unknown'=>'text-orange-700','skipped'=>'text-slate-500',default=>'text-slate-500'} }}">{{ $e->status === 'unknown' ? 'Unknown — verify delivery' : ucfirst($e->status) }}</span>
                <span class="text-xs text-slate-400">{{ $e->sent_at ? \Carbon\Carbon::parse($e->sent_at)->format('d M') : 'Pending' }}</span>
            </div>
            @endforeach
        </section>
        @endif

    </div>
</div>


{{-- Full-width appointment history --}}
<section class="bg-white border rounded-xl p-5 mb-5">
    <div class="pt-1">
        <h3 class="font-semibold text-sm mb-3">Appointment history</h3>
        @forelse($appointments as $a)
            <div class="border rounded-lg p-3 mb-2">
                <div class="flex flex-wrap justify-between gap-2">
                    <div>
                        <div class="font-medium text-sm">
                            {{ \Carbon\Carbon::parse($a->starts_at, config('app.timezone'))->format('D, d M Y · h:i A') }}
                        </div>
                        <div class="text-xs text-slate-500 mt-1">
                            @if($a->location)📍 {{ $a->location }} · @endif
                            Appointment #{{ $a->id }}
                        </div>
                        @if($a->notes)
                            <div class="text-xs text-slate-500 mt-1">{{ $a->notes }}</div>
                        @endif
                    </div>
                    <span class="text-xs px-2 py-1 rounded-full h-fit
                        {{ match($a->status){'completed'=>'bg-green-100 text-green-800','cancelled'=>'bg-slate-100 text-slate-600','no_show'=>'bg-red-100 text-red-700','confirmed'=>'bg-blue-100 text-blue-800',default=>'bg-yellow-100 text-yellow-800'} }}">
                        {{ ucfirst(str_replace('_',' ',$a->status)) }}
                    </span>
                </div>

                @if(auth()->user()->role === 'owner' || auth()->user()->role === 'admin' || in_array('leads.edit', auth()->user()->permissions ?? []))
                    @if(in_array($a->status, ['scheduled','confirmed'], true))
                        <div class="flex flex-wrap gap-2 mt-3">
                            <form method="POST" action="{{ route('leads.appointments.status', [$lead, $a->id]) }}">
                                @csrf @method('PATCH')
                                <input type="hidden" name="status" value="confirmed">
                                <button class="border rounded px-2 py-1 text-xs">Confirm</button>
                            </form>
                            <form method="POST" action="{{ route('leads.appointments.status', [$lead, $a->id]) }}">
                                @csrf @method('PATCH')
                                <input type="hidden" name="status" value="completed">
                                <button class="border rounded px-2 py-1 text-xs">Mark completed</button>
                            </form>
                            <form method="POST" action="{{ route('leads.appointments.status', [$lead, $a->id]) }}"
                                onsubmit="return confirm('Cancel this appointment? Its history will be retained.')">
                                @csrf @method('PATCH')
                                <input type="hidden" name="status" value="cancelled">
                                <button class="border rounded px-2 py-1 text-xs text-red-700">Cancel</button>
                            </form>
                        </div>
                    @endif
                @endif

                @php($eventsForAppointment = $appointmentEvents->where('appointment_id', $a->id))
                @if($eventsForAppointment->count())
                    <details class="mt-3">
                        <summary class="cursor-pointer text-xs text-slate-600">View change history ({{ $eventsForAppointment->count() }})</summary>
                        <div class="mt-2 space-y-1">
                            @foreach($eventsForAppointment as $event)
                                <div class="text-xs text-slate-500">
                                    {{ ucfirst(str_replace('_',' ', $event->action)) }}
                                    · {{ $event->actor_name ?: ucfirst($event->actor_type) }}
                                    · {{ \Carbon\Carbon::parse($event->created_at)->format('d M Y, h:i A') }}
                                    · {{ $event->source }}
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endif
            </div>
        @empty
            <p class="text-sm text-slate-500">No site visit has been scheduled for this lead yet.</p>
        @endforelse
    </div>
</section>

<script>
(function () {
    const input = document.getElementById('visit-starts-at');
    const days = document.getElementById('visit-calendar-days');
    const label = document.getElementById('visit-month-label');
    const previous = document.getElementById('visit-prev-month');
    const next = document.getElementById('visit-next-month');
    const slots = document.getElementById('visit-time-slots');
    const customTime = document.getElementById('visit-custom-time');

    if (!input || !days || !label || !previous || !next || !slots || !customTime) return;

    const presetTimes = [
        '09:00', '09:30', '10:00',
        '10:30', '11:00', '11:30',
        '12:00', '12:30', '14:00',
        '14:30', '15:00', '15:30',
        '16:00', '16:30', '17:00',
        '17:30'
    ];

    function indiaNow() {
        const parts = new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Asia/Kolkata',
            year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
        }).formatToParts(new Date());

        const values = {};
        parts.forEach(part => { values[part.type] = part.value; });

        return {
            date: values.year + '-' + values.month + '-' + values.day,
            time: values.hour + ':' + values.minute
        };
    }

    function dateKey(year, monthIndex, day) {
        return year + '-' + String(monthIndex + 1).padStart(2, '0') + '-' + String(day).padStart(2, '0');
    }

    const now = indiaNow();
    let selected = input.value ? input.value.slice(0, 10) : now.date;
    let month = new Date(Number(selected.slice(0, 4)), Number(selected.slice(5, 7)) - 1, 1);

    function currentTime() {
        const value = input.value;
        return value && value.length >= 16 ? value.slice(11, 16) : '';
    }

    function isPast(date, time) {
        const current = indiaNow();
        return date < current.date || (date === current.date && time <= current.time);
    }

    function firstAvailableTime(date) {
        return presetTimes.find(time => !isPast(date, time)) || '';
    }

    function updateDateTime(date, time) {
        selected = date;
        input.value = time ? date + 'T' + time : '';
        customTime.value = '';
        customTime.min = date === indiaNow().date ? indiaNow().time : '00:00';
        render();
        renderSlots();
    }

    function chooseDate(date) {
        let time = currentTime();
        if (!time || isPast(date, time)) time = firstAvailableTime(date);
        updateDateTime(date, time);
    }

    function render() {
        const year = month.getFullYear();
        const monthIndex = month.getMonth();
        const today = indiaNow().date;

        label.textContent = month.toLocaleDateString(undefined, {
            month: 'long', year: 'numeric'
        });
        days.replaceChildren();

        const firstDay = new Date(year, monthIndex, 1).getDay();
        const totalDays = new Date(year, monthIndex + 1, 0).getDate();

        for (let i = 0; i < firstDay; i++) {
            const blank = document.createElement('span');
            blank.className = 'h-8';
            days.appendChild(blank);
        }

        for (let day = 1; day <= totalDays; day++) {
            const key = dateKey(year, monthIndex, day);
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = day;
            button.className = 'h-8 rounded-lg text-xs border hover:bg-yellow-50';

            if (key < today) {
                button.disabled = true;
                button.className += ' bg-slate-100 text-slate-400 cursor-not-allowed opacity-50';
            } else if (key === selected) {
                button.className += ' bg-yellow-600 text-white border-yellow-600';
            } else if (key === today) {
                button.className += ' border-blue-500 text-blue-700 font-semibold';
            }

            if (key >= today) {
                button.addEventListener('click', function () {
                    chooseDate(key);
                });
            }

            days.appendChild(button);
        }
    }

    function renderSlots() {
        slots.replaceChildren();

        const date = selected;
        const selectedTime = currentTime();

        presetTimes.forEach(time => {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = new Date('2000-01-01T' + time).toLocaleTimeString([], {
                hour: 'numeric', minute: '2-digit'
            });
            button.className = 'border rounded-lg px-1 py-2 text-xs';

            if (isPast(date, time)) {
                button.disabled = true;
                button.className += ' bg-slate-100 text-slate-400 cursor-not-allowed';
            } else if (selectedTime === time) {
                button.className += ' bg-yellow-600 text-white border-yellow-600';
            } else {
                button.className += ' hover:bg-yellow-50';
            }

            button.addEventListener('click', function () {
                if (button.disabled) return;
                input.value = date + 'T' + time;
                customTime.value = '';
                renderSlots();
            });

            slots.appendChild(button);
        });

        customTime.min = date === indiaNow().date ? indiaNow().time : '00:00';
    }

    previous.addEventListener('click', function () {
        const today = indiaNow().date;
        const candidate = new Date(month.getFullYear(), month.getMonth() - 1, 1);
        const firstAllowedMonth = new Date(Number(today.slice(0, 4)), Number(today.slice(5, 7)) - 1, 1);

        if (candidate >= firstAllowedMonth) {
            month = candidate;
            render();
        }
    });

    next.addEventListener('click', function () {
        month = new Date(month.getFullYear(), month.getMonth() + 1, 1);
        render();
    });

    customTime.addEventListener('change', function () {
        const time = customTime.value;
        if (!time) return;

        if (isPast(selected, time)) {
            alert('Please choose a future time in Asia/Kolkata.');
            customTime.value = '';
            return;
        }

        input.value = selected + 'T' + time;
        renderSlots();
    });

    if (!input.value) {
        input.value = selected + 'T' + (firstAvailableTime(selected) || '');
    }

    if (!currentTime() || isPast(selected, currentTime())) {
        input.value = selected + 'T' + (firstAvailableTime(selected) || '');
    }

    render();
    renderSlots();
})();
</script>


{{-- Call history --}}
<section class="bg-white border rounded-xl p-5 mb-5">
    <h2 class="font-semibold mb-4">Call History</h2>
    @forelse($lead->calls as $call)
    <div class="border-b py-3 flex justify-between gap-4">
        <div>
            <a class="font-medium text-blue-700" href="{{ route('calls.show', $call) }}">
                {{ ucfirst($call->status) }} · {{ ucfirst(str_replace('_',' ',$call->initiated_by)) }}
            </a>
            <div class="text-xs text-slate-500 mt-0.5">
                {{ $call->created_at->format('d M Y, h:i A') }} · {{ $call->duration_sec ?? 0 }}s
                @if($call->dograh_call_id) · ID: {{ $call->dograh_call_id }} @endif
            </div>
            @if($call->ai_summary)
            <p class="text-sm text-slate-700 mt-2 bg-slate-50 rounded p-2">{{ $call->ai_summary }}</p>
            @endif
        </div>
        <span class="text-xs px-2 py-0.5 h-fit rounded-full whitespace-nowrap
            {{ match($call->status){ 'completed'=>'bg-green-100 text-green-800','dialing'=>'bg-yellow-100 text-yellow-800','no-answer'=>'bg-slate-100 text-slate-700','failed'=>'bg-red-100 text-red-700',default=>'bg-slate-100 text-slate-700' } }}">
            {{ ucfirst($call->status) }}
        </span>
    </div>
    @empty
    <p class="text-slate-500 text-sm">No calls recorded yet.</p>
    @endforelse
</section>

@endsection
