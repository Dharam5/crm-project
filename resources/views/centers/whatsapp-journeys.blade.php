@extends('layouts.app')
@section('title', 'WhatsApp Journey Manager')
@section('heading', '14-Day WhatsApp Journey Manager')
@section('content')

@php
    $dayLabels = [
        0 => 'Immediately',
        1 => 'After 1 day',
        2 => 'After 2 days',
        3 => 'After 3 days',
        4 => 'After 4 days',
        5 => 'After 5 days',
        6 => 'After 6 days',
        7 => 'After 7 days',
        8 => 'After 8 days',
        9 => 'After 9 days',
        10 => 'After 10 days',
        11 => 'After 11 days',
        12 => 'After 12 days',
        13 => 'After 13 days',
        14 => 'After 14 days',
    ];
    $statusStyles = [
        'pending' => 'bg-amber-100 text-amber-800',
        'sent' => 'bg-green-100 text-green-800',
        'delivered' => 'bg-green-100 text-green-800',
        'failed' => 'bg-red-100 text-red-800',
        'skipped' => 'bg-slate-100 text-slate-700',
        'manual_required' => 'bg-amber-100 text-amber-900',
        'unknown' => 'bg-orange-100 text-orange-900',
        'stopped' => 'bg-slate-100 text-slate-700',
        'suspended' => 'bg-slate-100 text-slate-700',
    ];

    $statusLabels = [
        'manual_required' => 'Manual review required',
        'unknown' => 'Unknown — reconcile manually',
        'pending' => 'Pending',
        'processing' => 'Processing',
        'sent' => 'Sent',
        'delivered' => 'Delivered',
        'failed' => 'Failed',
        'skipped' => 'Skipped',
        'stopped' => 'Stopped',
        'suspended' => 'Suspended',
    ];
@endphp

<div class="space-y-6">

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-sm text-slate-600">
                Configure the message schedule, manage enrollment, and monitor every execution.
            </p>
        </div>
        <a href="{{ route('centers.index', ['center' => 'whatsapp']) }}"
           class="text-sm text-blue-700 hover:underline">
            ← Back to Automation Centers
        </a>
    </div>

    @if($errors->any())
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
            <div class="font-semibold mb-1">Please review the following:</div>
            <ul class="list-disc pl-5 space-y-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif


    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
        <div>
            <h2 class="font-semibold text-sm">WhatsApp Template Library</h2>
            <p class="text-xs text-slate-500 mt-1">
                Fetch the latest approved templates and their media header formats from this organization's WhatsApp account.
            </p>
        </div>
        <form method="POST" action="{{ route('centers.whatsapp-journeys.templates.sync') }}">
            @csrf
            <button type="submit"
                    class="rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-800">
                Sync WhatsApp Templates
            </button>
        </form>
    </div>

    <div class="rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
        <strong>WhatsApp sending safeguards</strong>
        <ul class="list-disc pl-5 mt-2 space-y-1 text-xs">
            <li>Only approved English templates registered to this organization can activate a journey.</li>
            <li>Customer opt-in must be verified before a message is sent.</li>
            <li>Saved fallback text is an internal draft only; it is not sent as a proactive journey message.</li>
            <li>Journeys stop on customer reply when configured, and the worker also checks consent and lead status.</li>
            <li>Saving or activating a journey does not enroll every existing lead. New enrollments happen only through selected automatic triggers or manual enrollment.</li>
        </ul>
    </div>

    <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
        <strong>Journey setup rules — read before configuring</strong>
        <ul class="list-disc pl-5 mt-2 space-y-1 text-xs">
            <li><strong>New Lead:</strong> do not create a WhatsApp journey for this status. The initial AI call is handled separately.</li>
            <li><strong>Not Qualified:</strong> do not enroll this status in a WhatsApp journey.</li>
            <li><strong>Status ownership:</strong> the Relationship Manager (RM) updates the CRM status. An AI call outcome is not a CRM status change.</li>
            <li><strong>Site Visit Scheduled:</strong> appointment-relative steps are timed from the active appointment. Rescheduling must move pending appointment-linked steps to the new visit time; already-sent messages remain in history.</li>
            <li><strong>Visit reminders:</strong> the design uses two separate reminders — 24 hours and 3 hours before the visit. Each has its own delivery claim.</li>
            <li><strong>No Show:</strong> only an RM's explicit manual No Show action can start recovery. Silence, an unanswered message, or a missed reply is not a No Show.</li>
            <li><strong>Proactive delivery:</strong> use an approved template registered to this organization's WhatsApp account and verified customer opt-in. Saved fallback text is an internal draft only, not a proactive-send fallback.</li>
            <li><strong>Template synchronization:</strong> leave synchronization until the final implementation/setup stage. Do not sync templates as part of this stage.</li>
            <li><strong>Missing setup:</strong> if the required approved template, media, consent, or integration configuration is unavailable, keep the affected automation inactive/manual-required.</li>
        </ul>
    </div>

    {{-- CREATE JOURNEY --}}
    <div class="bg-white border rounded-xl p-5">
        <div class="flex flex-wrap justify-between items-center gap-2 mb-4">
            <div>
                <h2 class="font-semibold text-lg">Create a 14-Day Journey</h2>
                <p class="text-xs text-slate-500 mt-1">Configure any of the 15 schedule positions, from Day 0 to Day 14.</p>
            </div>
            <span class="text-xs rounded-full bg-slate-100 px-3 py-1 text-slate-700">New journey starts paused</span>
        </div>

        <form method="POST" action="{{ route('centers.whatsapp-journeys.save') }}" enctype="multipart/form-data" class="space-y-4">
            @csrf

            <div class="max-w-xl">
                <label class="block text-sm font-medium mb-1">Journey name *</label>
                <input name="name" required maxlength="120"
                       value="{{ old('name') }}"
                       placeholder="Example: Property Lead 14-Day Follow-up"
                       class="w-full rounded-lg border p-2.5 text-sm">
            </div>

            <div class="rounded-lg border border-blue-200 bg-blue-50 p-4 space-y-3">
                <div>
                    <h3 class="text-sm font-semibold text-blue-900">Automatic enrollment triggers</h3>
                    <p class="text-xs text-blue-800 mt-1">Select any combination. Leave everything unchecked for Manual Only.</p>
                </div>

                <div>
                    <p class="text-xs font-semibold text-slate-700 mb-2">Enroll when CRM status changes to:</p>
                    <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-2 text-sm">
                        @foreach([
                            'qualified' => 'Qualified',
                            'site_visit_scheduled' => 'Site Visit Scheduled',
                            'site_visit_completed' => 'Site Visit Completed',
                        ] as $value => $label)
                            <label class="flex items-center gap-2">
                                <input type="checkbox" name="trigger_statuses[]" value="{{ $value }}"
                                       @checked(in_array($value, old('trigger_statuses', [])))>
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-3">
                @foreach($dayLabels as $day => $label)
                    <div class="border rounded-lg p-3 space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="font-semibold text-sm">Day {{ $day }}</span>
                            <span class="text-xs text-slate-500">{{ $label }}</span>
                        </div>

                        <label class="block text-xs font-medium text-slate-600">Schedule relative to</label>
                        <select name="steps[{{ $day }}][schedule_anchor]" class="w-full rounded-lg border p-2 text-sm">
                            <option value="enrollment" @selected(old('steps.'.$day.'.schedule_anchor', $existingStep->schedule_anchor ?? 'enrollment') === 'enrollment')>Journey enrollment</option>
                            <option value="appointment" @selected(old('steps.'.$day.'.schedule_anchor', $existingStep->schedule_anchor ?? 'enrollment') === 'appointment')>Active site visit appointment</option>
                        </select>
                        <label class="block text-xs font-medium text-slate-600">Appointment offset in minutes</label>
                        <input type="number" name="steps[{{ $day }}][appointment_offset_minutes]"
                               min="-10080" max="10080" step="1"
                               value="{{ old('steps.'.$day.'.appointment_offset_minutes', $existingStep->appointment_offset_minutes ?? '') }}"
                               placeholder="-1440 = 24h before; -180 = 3h before"
                               class="w-full rounded-lg border p-2 text-sm">
                        <p class="text-xs text-slate-500">Negative = before visit; positive = after visit. Leave blank for enrollment-relative steps.</p>
                        <label class="block text-xs font-medium text-slate-600">Approved WhatsApp template</label>
                        <select name="steps[{{ $day }}][template_name]"
                                class="w-full rounded-lg border p-2 text-sm">
                            <option value="">No template selected</option>
                            @foreach($templates as $template)
                                @php
                                    $templateComponents = json_decode($template->components ?? '[]', true) ?: [];
                                    $templateHeader = collect($templateComponents)->first(fn ($component) => strtoupper($component['type'] ?? '') === 'HEADER');
                                    $templateHeaderFormat = strtoupper($templateHeader['format'] ?? '');
                                @endphp
                                <option value="{{ $template->name }}"
                                    @selected(old("steps.$day.template_name") === $template->name)>
                                    {{ $template->name }} ({{ $template->language }})@if($templateHeaderFormat !== '') — {{ $templateHeaderFormat }} HEADER @endif
                                </option>
                            @endforeach
                        </select>

                        <label class="block text-xs font-medium text-slate-600">Optional image, video or PDF attachment</label>
                        <input type="file" name="steps[{{ $day }}][media]"
                               accept=".jpg,.jpeg,.png,.mp4,.pdf,image/jpeg,image/png,video/mp4,application/pdf"
                               class="w-full rounded-lg border p-2 text-xs">

                        <label class="block text-xs font-medium text-slate-600">Internal draft only — never sent automatically</label>
                        <textarea name="steps[{{ $day }}][fallback_text]"
                                  rows="3" maxlength="4096"
                                  placeholder="Write the message or internal draft for this day..."
                                  class="w-full rounded-lg border p-2 text-sm">{{ old("steps.$day.fallback_text") }}</textarea>

                        <p class="text-xs text-slate-400">
                            Template is used first. Fallback is not a substitute for an approved template outside the 24-hour window.
                        </p>
                    </div>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="rounded-lg bg-blue-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-800">
                    Save Journey Draft
                </button>
                <span class="text-xs text-slate-500">At least one day must contain a template or fallback message.</span>
            </div>
        </form>
    </div>

    {{-- EXISTING JOURNEYS --}}
    <div class="space-y-4">
        <div class="flex items-center justify-between">
            <h2 class="font-semibold text-lg">Saved Journeys</h2>
            <span class="text-xs text-slate-500">{{ $journeys->count() }} journey(s)</span>
        </div>

        @forelse($journeys as $journey)
            @php
                $journeySteps = $steps->get($journey->id, collect())->keyBy('step_number');
                $journeyRules = json_decode((string) ($journey->rules ?? ''), true);
                $journeyRules = is_array($journeyRules) ? $journeyRules : [];
                $journeyRules['trigger_new_lead'] = !empty($journeyRules['trigger_new_lead']);
                $journeyRules['trigger_statuses'] = is_array($journeyRules['trigger_statuses'] ?? null)
                    ? $journeyRules['trigger_statuses'] : [];
                $journeyRules['trigger_ai_outcomes'] = is_array($journeyRules['trigger_ai_outcomes'] ?? null)
                    ? $journeyRules['trigger_ai_outcomes'] : [];
                $journeyEnrollments = $enrollments->where('journey_id', $journey->id);
                $journeyExecutions = $executions->where('journey_id', $journey->id);
            @endphp

            <div class="bg-white border rounded-xl p-5 space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold text-lg">{{ $journey->name }}</h3>
                        <p class="text-xs text-slate-500 mt-1">
                            {{ $journey->duration_days }}-day journey · {{ $journeySteps->count() }} configured day(s)
                        </p>
                    </div>

                    <span class="rounded-full px-3 py-1 text-xs font-semibold
                        {{ $journey->is_active ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700' }}">
                        {{ $journey->is_active ? 'Active' : 'Paused' }}
                    </span>
                </div>

                <div class="grid grid-cols-2 md:grid-cols-4 gap-2 text-sm">
                    <div class="rounded-lg bg-slate-50 p-3">
                        <div class="text-xs text-slate-500">Enrolled leads shown</div>
                        <div class="font-semibold text-xl">{{ $journeyEnrollments->count() }}</div>
                    </div>
                    <div class="rounded-lg bg-slate-50 p-3">
                        <div class="text-xs text-slate-500">Executions shown</div>
                        <div class="font-semibold text-xl">{{ $journeyExecutions->count() }}</div>
                    </div>
                    <div class="rounded-lg bg-green-50 p-3">
                        <div class="text-xs text-green-700">Sent</div>
                        <div class="font-semibold text-xl">{{ $journeyExecutions->where('status', 'sent')->count() }}</div>
                    </div>
                    <div class="rounded-lg bg-red-50 p-3">
                        <div class="text-xs text-red-700">Failed</div>
                        <div class="font-semibold text-xl">{{ $journeyExecutions->where('status', 'failed')->count() }}</div>
                    </div>
                </div>

                <div>
                    <h4 class="text-sm font-semibold mb-2">Configured schedule</h4>
                    <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-2">
                        @forelse($journeySteps as $step)
                            <div class="rounded-lg border p-3 text-sm">
                                <div class="font-semibold">Day {{ $step->step_number }}</div>
                                <div class="text-xs text-slate-500 mt-1">
                                    {{ $dayLabels[$step->step_number] ?? 'Scheduled step' }}
                                </div>
                                @if($step->template_name)
                                    <div class="mt-2 text-xs text-green-700 break-all">
                                        Template: {{ $step->template_name }}
                                    </div>
                                @else
                                    <div class="mt-2 text-xs text-amber-700">No approved template selected</div>
                                @endif
                                @if($step->fallback_text)
                                    <p class="mt-2 text-xs text-slate-600 whitespace-pre-line break-words">{{ $step->fallback_text }}</p>
                                @endif
                            </div>
                        @empty
                            <p class="text-sm text-slate-500">No configured steps.</p>
                        @endforelse
                    </div>
                </div>

                <div class="flex flex-wrap gap-2">
                    @if($journey->is_active)
                        <form method="POST" action="{{ route('centers.whatsapp-journeys.pause', $journey->id) }}">
                            @csrf
                            <button class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-2 text-xs font-semibold text-amber-800">
                                Pause Journey
                            </button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('centers.whatsapp-journeys.activate', $journey->id) }}">
                            @csrf
                            <button class="rounded-lg bg-green-700 px-4 py-2 text-xs font-semibold text-white">
                                Activate Journey
                            </button>
                        </form>
                    @endif
                </div>

                {{-- EDIT EXISTING JOURNEY --}}
                <details class="rounded-lg border">
                    <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-blue-700">
                        Edit this journey's Day 0–14 messages
                    </summary>
                    <div class="border-t p-4">
                        <div class="mb-3 rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-900">
                            Editing is allowed only while paused and before any lead has been enrolled. Existing enrollment history and schedules are protected.
                        </div>

                        <form method="POST" action="{{ route('centers.whatsapp-journeys.update', $journey->id) }}" enctype="multipart/form-data" class="space-y-4">
                            @csrf
                            @method('PUT')

                            <div class="max-w-xl">
                                <label class="block text-sm font-medium mb-1">Journey name</label>
                                <input name="name" required maxlength="120" value="{{ $journey->name }}"
                                       class="w-full rounded-lg border p-2.5 text-sm">
                            </div>

                            <div class="rounded-lg border border-blue-200 bg-blue-50 p-4 space-y-3">
                                <div>
                                    <h3 class="text-sm font-semibold text-blue-900">Automatic enrollment triggers</h3>
                                    <p class="text-xs text-blue-800 mt-1">Select any combination. Leave everything unchecked for Manual Only.</p>
                                </div>

                                <div>
                                    <p class="text-xs font-semibold text-slate-700 mb-2">Enroll when CRM status changes to:</p>
                                    <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-2 text-sm">
                                        @foreach([
                                            'qualified' => 'Qualified',
                                            'site_visit_scheduled' => 'Site Visit Scheduled',
                                            'site_visit_completed' => 'Site Visit Completed',
                                        ] as $value => $label)
                                            <label class="flex items-center gap-2">
                                                <input type="checkbox" name="trigger_statuses[]" value="{{ $value }}"
                                                       @checked(in_array($value, $journeyRules['trigger_statuses'] ?? [], true))>
                                                {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            </div>

                            <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-3">
                                @foreach($dayLabels as $day => $label)
                                    @php $existingStep = $journeySteps->get($day); @endphp
                                    <div class="border rounded-lg p-3 space-y-2">
                                        <div class="flex items-center justify-between">
                                            <span class="font-semibold text-sm">Day {{ $day }}</span>
                                            <span class="text-xs text-slate-500">{{ $label }}</span>
                                        </div>

                                        <label class="block text-xs font-medium text-slate-600">Schedule relative to</label>
                                        <select name="steps[{{ $day }}][schedule_anchor]" class="w-full rounded-lg border p-2 text-sm">
                                            <option value="enrollment" @selected(old('steps.'.$day.'.schedule_anchor', $existingStep->schedule_anchor ?? 'enrollment') === 'enrollment')>Journey enrollment</option>
                                            <option value="appointment" @selected(old('steps.'.$day.'.schedule_anchor', $existingStep->schedule_anchor ?? 'enrollment') === 'appointment')>Active site visit appointment</option>
                                        </select>
                                        <label class="block text-xs font-medium text-slate-600">Appointment offset in minutes</label>
                                        <input type="number" name="steps[{{ $day }}][appointment_offset_minutes]"
                                               min="-10080" max="10080" step="1"
                                               value="{{ old('steps.'.$day.'.appointment_offset_minutes', $existingStep->appointment_offset_minutes ?? '') }}"
                                               placeholder="-1440 = 24h before; -180 = 3h before"
                                               class="w-full rounded-lg border p-2 text-sm">
                                        <p class="text-xs text-slate-500">Negative = before visit; positive = after visit. Leave blank for enrollment-relative steps.</p>
                                        <label class="block text-xs font-medium text-slate-600">Approved WhatsApp template</label>
                                        <select name="steps[{{ $day }}][template_name]" class="w-full rounded-lg border p-2 text-sm">
                                            <option value="">No template selected</option>
                                            @foreach($templates as $template)
                                                @php
                                                    $templateComponents = json_decode($template->components ?? '[]', true) ?: [];
                                                    $templateHeader = collect($templateComponents)->first(fn ($component) => strtoupper($component['type'] ?? '') === 'HEADER');
                                                    $templateHeaderFormat = strtoupper($templateHeader['format'] ?? '');
                                                @endphp
                                                <option value="{{ $template->name }}"
                                                    @selected(($existingStep->template_name ?? '') === $template->name)>
                                                    {{ $template->name }} ({{ $template->language }})@if($templateHeaderFormat !== '') — {{ $templateHeaderFormat }} HEADER @endif
                                                </option>
                                            @endforeach
                                        </select>

                                        @if(!empty($existingStep->media_path))
                                            <div class="rounded-lg border border-blue-200 bg-blue-50 p-2 text-xs text-blue-900">
                                                <strong>Current attachment:</strong>
                                                {{ $existingStep->media_original_name ?? 'Stored attachment' }}
                                                <span class="block mt-1">
                                                    {{ strtoupper($existingStep->media_type ?? 'FILE') }}
                                                    · {{ number_format(($existingStep->media_size ?? 0) / 1048576, 2) }} MB
                                                </span>
                                            </div>
                                            <label class="flex items-center gap-2 text-xs text-red-700">
                                                <input type="checkbox" name="steps[{{ $day }}][remove_media]" value="1">
                                                Remove existing attachment
                                            </label>
                                        @endif

                                        <label class="block text-xs font-medium text-slate-600">Optional replacement image, video or PDF</label>
                                        <input type="file" name="steps[{{ $day }}][media]"
                                               accept=".jpg,.jpeg,.png,.mp4,.pdf,image/jpeg,image/png,video/mp4,application/pdf"
                                               class="w-full rounded-lg border p-2 text-xs">

                                        <label class="block text-xs font-medium text-slate-600">Internal draft only — never sent automatically</label>
                                        <textarea name="steps[{{ $day }}][fallback_text]" rows="3" maxlength="4096"
                                                  class="w-full rounded-lg border p-2 text-sm"
                                                  placeholder="Write this day's message...">{{ $existingStep->fallback_text ?? '' }}</textarea>
                                    </div>
                                @endforeach
                            </div>

                            <button type="submit" class="rounded-lg bg-blue-700 px-5 py-2.5 text-sm font-semibold text-white">
                                Save Journey Changes
                            </button>
                        </form>
                    </div>
                </details>

                {{-- ENROLL LEAD --}}
                @if($journey->is_active)
                    <div class="rounded-lg border border-green-200 bg-green-50 p-4">
                        <h4 class="text-sm font-semibold text-green-900 mb-2">Enroll a lead</h4>
                        <form method="POST" action="{{ route('centers.whatsapp-journeys.enroll', $journey->id) }}"
                              class="flex flex-wrap gap-2">
                            @csrf
                            <select name="lead_id" required class="min-w-0 flex-1 rounded-lg border p-2 text-sm">
                                <option value="">Select a lead from this organization</option>
                                @foreach($leads as $lead)
                                    <option value="{{ $lead->id }}">
                                        {{ $lead->name }}{{ $lead->phone ? ' · '.$lead->phone : '' }}
                                    </option>
                                @endforeach
                            </select>
                            <button type="submit" class="rounded-lg bg-green-700 px-4 py-2 text-xs font-semibold text-white">
                                Enroll Lead
                            </button>
                        </form>
                        <p class="text-xs text-green-800 mt-2">Enrollment schedules the configured steps. Actual sending still requires valid WhatsApp consent and integration checks.</p>
                    </div>
                @endif

                {{-- ENROLLMENT HISTORY --}}
                <details class="rounded-lg border">
                    <summary class="cursor-pointer px-4 py-3 text-sm font-semibold">
                        Enrollments (latest records shown)
                    </summary>
                    <div class="overflow-x-auto border-t">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 text-left text-xs text-slate-500">
                                <tr>
                                    <th class="p-3">Lead</th>
                                    <th class="p-3">Status</th>
                                    <th class="p-3">Successful sends</th>
                                    <th class="p-3">Next scheduled message</th>
                                    <th class="p-3">Stop reason</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($journeyEnrollments as $enrollment)
                                    <tr class="border-t">
                                        <td class="p-3">
                                            <div class="font-medium">{{ $enrollment->lead_name }}</div>
                                            <div class="text-xs text-slate-500">{{ $enrollment->lead_phone }}</div>
                                        </td>
                                        <td class="p-3">{{ $statusLabels[$enrollment->status] ?? \Illuminate\Support\Str::headline($enrollment->status) }}</td>
                                        <td class="p-3">{{ $enrollment->current_step }}</td>
                                        <td class="p-3 text-xs">
                                            {{ $enrollment->next_pending_at ? \Carbon\Carbon::parse($enrollment->next_pending_at)->format('d M Y, h:i A') : '—' }}
                                        </td>
                                        <td class="p-3 text-xs text-slate-500">{{ $enrollment->stop_reason ?: '—' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="p-5 text-center text-slate-500">No enrollments shown for this journey.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </details>

                {{-- EXECUTION HISTORY --}}
                <details class="rounded-lg border">
                    <summary class="cursor-pointer px-4 py-3 text-sm font-semibold">
                        Message execution history (latest records shown)
                    </summary>
                    <div class="overflow-x-auto border-t">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 text-left text-xs text-slate-500">
                                <tr>
                                    <th class="p-3">Lead</th>
                                    <th class="p-3">Day</th>
                                    <th class="p-3">Scheduled</th>
                                    <th class="p-3">Executed</th>
                                    <th class="p-3">Status</th>
                                    <th class="p-3">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($journeyExecutions as $execution)
                                    <tr class="border-t">
                                        <td class="p-3">{{ $execution->lead_name }}</td>
                                        <td class="p-3">Day {{ $execution->step_number }}</td>
                                        <td class="p-3 text-xs">{{ \Carbon\Carbon::parse($execution->scheduled_at)->format('d M Y, h:i A') }}</td>
                                        <td class="p-3 text-xs">
                                            {{ $execution->executed_at ? \Carbon\Carbon::parse($execution->executed_at)->format('d M Y, h:i A') : '—' }}
                                        </td>
                                        <td class="p-3">
                                            <span class="rounded-full px-2 py-1 text-xs font-medium {{ $statusStyles[$execution->status] ?? 'bg-slate-100 text-slate-700' }}">
                                                {{ $statusLabels[$execution->status] ?? \Illuminate\Support\Str::headline($execution->status) }}
                                            </span>
                                        </td>
                                        <td class="p-3 text-xs text-slate-500">{{ $execution->error_message ?: '—' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="p-5 text-center text-slate-500">No message executions recorded yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </details>
            </div>
        @empty
            <div class="rounded-xl border bg-white p-8 text-center">
                <div class="text-3xl mb-2">💬</div>
                <p class="font-semibold">No journeys created yet</p>
                <p class="text-sm text-slate-500 mt-1">Create your first 14-day journey using the editor above.</p>
            </div>
        @endforelse
    </div>
</div>
@endsection
