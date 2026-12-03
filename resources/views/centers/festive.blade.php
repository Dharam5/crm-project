@extends('layouts.app')
@section('title', 'Festive & Offers Campaigns')
@section('heading', 'Festive & Offers Campaigns')

@section('content')
<div class="mb-5">
    <a href="{{ route('centers.index', ['center' => 'whatsapp']) }}"
       class="text-sm text-blue-700 hover:underline">← Back to WhatsApp Automation</a>
    <p class="text-sm text-slate-500 mt-2">
        Manually create promotional WhatsApp campaigns. Nothing is scheduled or sent automatically.
    </p>
</div>

@if(session('success'))
    <div class="mb-4 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">
        {{ session('success') }}
    </div>
@endif

@if($errors->any())
    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
        <div class="font-semibold mb-1">Please correct the following:</div>
        <ul class="list-disc pl-5">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="grid xl:grid-cols-3 gap-5">
    <section class="xl:col-span-2 bg-white border rounded-xl p-5">
        <h2 class="font-semibold text-slate-900 mb-1">Create campaign draft</h2>
        <p class="text-xs text-slate-500 mb-5">
            Choose the lead statuses deliberately. Booked leads are included only when you select Booked.
            Not Qualified leads are excluded.
        </p>

        <form method="POST" action="{{ route('centers.festive.save') }}"
              enctype="multipart/form-data" class="space-y-5">
            @csrf

            <div>
                <label for="name" class="block text-sm font-medium text-slate-700 mb-1">Campaign name</label>
                <input id="name" name="name" type="text" maxlength="150" required
                       value="{{ old('name') }}"
                       class="w-full rounded-lg border-slate-300 text-sm"
                       placeholder="Diwali special offer">
            </div>

            <div>
                <label class="block text-sm font-medium text-slate-700 mb-2">Message format</label>
                <div class="flex flex-wrap gap-4 text-sm">
                    @foreach(['text' => 'Text', 'image' => 'Image', 'video' => 'Video'] as $value => $label)
                        <label class="inline-flex items-center gap-2">
                            <input type="radio" name="campaign_type" value="{{ $value }}"
                                   required {{ old('campaign_type', 'text') === $value ? 'checked' : '' }}>
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
                <p class="text-xs text-slate-500 mt-1">
                    Image: JPG, JPEG or PNG up to 5 MB. Video: MP4 up to 25 MB.
                </p>
            </div>

            <div>
                <div class="text-sm font-medium text-slate-700 mb-2">Select lead statuses</div>
                <div class="grid sm:grid-cols-2 gap-2">
                    @foreach([
                        'new_lead' => 'New Lead',
                        'qualified' => 'Qualified',
                        'site_visit_scheduled' => 'Site Visit Scheduled',
                        'site_visit_completed' => 'Site Visit Completed',
                        'booked' => 'Booked',
                    ] as $value => $label)
                        <label class="flex items-center gap-2 rounded-lg border p-3 text-sm">
                            <input type="checkbox" name="lead_statuses[]" value="{{ $value }}"
                                   {{ in_array($value, old('lead_statuses', []), true) ? 'checked' : '' }}>
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
                <p class="text-xs text-slate-500 mt-2">
                    Only selected statuses will be considered. Not Qualified is never selectable.
                </p>
            </div>

            <div class="border-t pt-4">
                <h3 class="text-sm font-semibold text-slate-800 mb-1">Meta template details</h3>
                <p class="text-xs text-slate-500 mb-3">
                    Template synchronization is deferred. You can save a draft now; launch will require
                    an exact approved marketing template and matching media header.
                </p>

                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label for="template_name" class="block text-sm font-medium text-slate-700 mb-1">
                            Approved marketing template
                        </label>
                        <input id="template_name" name="template_name" type="text"
                               value="{{ old('template_name') }}"
                               list="festive-template-list"
                               class="w-full rounded-lg border-slate-300 text-sm"
                               placeholder="Optional for draft">
                        <datalist id="festive-template-list">
                            @foreach($templates as $template)
                                <option value="{{ $template->name }}">
                                    {{ $template->name }} — {{ $template->language }}
                                </option>
                            @endforeach
                        </datalist>
                    </div>
                    <div>
                        <label for="template_language" class="block text-sm font-medium text-slate-700 mb-1">
                            Template language
                        </label>
                        <input id="template_language" name="template_language" type="text"
                               maxlength="35" value="{{ old('template_language', 'en') }}"
                               class="w-full rounded-lg border-slate-300 text-sm">
                    </div>
                </div>
            </div>

            <div>
                <label for="message_text" class="block text-sm font-medium text-slate-700 mb-1">
                    Campaign message / content notes
                </label>
                <textarea id="message_text" name="message_text" rows="4" maxlength="4096"
                          class="w-full rounded-lg border-slate-300 text-sm"
                          placeholder="Add campaign copy or content notes...">{{ old('message_text') }}</textarea>
                <p class="text-xs text-slate-500 mt-1">
                    Final outbound content must match the approved Meta template and its variables.
                </p>
            </div>

            <div>
                <label for="template_variables" class="block text-sm font-medium text-slate-700 mb-1">
                    Template variables (one value per line, in placeholder order)
                </label>
                <textarea id="template_variables" name="template_variables[]" rows="3"
                          class="w-full rounded-lg border-slate-300 text-sm"
                          placeholder="First placeholder value&#10;Second placeholder value">{{ old('template_variables.0') }}</textarea>
                <p class="text-xs text-slate-500 mt-1">
                    Variable mapping will be checked against the synced template before launch.
                </p>
            </div>

            <div>
                <label for="media" class="block text-sm font-medium text-slate-700 mb-1">
                    Campaign attachment
                </label>
                <input id="media" name="media" type="file"
                       accept=".jpg,.jpeg,.png,.mp4"
                       class="block w-full text-sm text-slate-600">
                <p class="text-xs text-slate-500 mt-1">
                    Required for Image and Video campaigns; not allowed for Text campaigns.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3 border-t pt-4">
                <button type="submit"
                        class="rounded-lg bg-purple-700 px-5 py-2.5 text-sm font-medium text-white hover:bg-purple-800">
                    Save draft
                </button>
                <span class="text-xs text-slate-500">
                    Saving a draft does not send any WhatsApp message.
                </span>
            </div>
        </form>
    </section>

    <aside class="space-y-4">
        <div class="rounded-xl border bg-white p-5">
            <h2 class="font-semibold text-slate-900 mb-3">Launch safeguards</h2>
            <ul class="space-y-2 text-sm text-slate-600">
                <li>• AUTOLEAD PRO entitlement and WhatsApp switch required.</li>
                <li>• Verified WhatsApp opt-in and valid phone required.</li>
                <li>• Opted-out contacts are suppressed.</li>
                <li>• Approved marketing template required before launch.</li>
                <li>• Media header must match the approved template.</li>
                <li>• No automatic scheduling or background campaign sending.</li>
            </ul>
            <div class="mt-4 rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-900">
                Campaign launch is not enabled on this draft screen.
            </div>
        </div>

        <div class="rounded-xl border bg-white p-5">
            <h2 class="font-semibold text-slate-900 mb-2">Audience rules</h2>
            <p class="text-sm text-slate-600">
                Audience preview will count only selected lead statuses. Eligibility will additionally
                require verified consent, a valid normalized phone number, and an existing opted-in
                WhatsApp conversation.
            </p>
        </div>
    </aside>
</div>

<section class="mt-6 rounded-xl border bg-white p-5">
    <div class="flex flex-wrap justify-between items-center gap-2 mb-4">
        <h2 class="font-semibold text-slate-900">Your campaign drafts and history</h2>
        <span class="text-xs text-slate-500">{{ $campaigns->count() }} recent campaigns</span>
    </div>

    @if(session()->has('festive_preview'))
        @php($preview = session('festive_preview'))
        <div class="mb-5 rounded-lg border border-indigo-200 bg-indigo-50 p-4">
            <h3 class="font-semibold text-slate-900">
                Audience preview: {{ $preview['campaign_name'] }}
            </h3>
            <div class="mt-3 grid grid-cols-2 md:grid-cols-4 gap-3">
                <div class="rounded-lg bg-white p-3">
                    <div class="text-xs text-slate-500">Selected leads</div>
                    <div class="text-xl font-semibold">{{ number_format($preview['audience_count']) }}</div>
                </div>
                <div class="rounded-lg bg-white p-3">
                    <div class="text-xs text-slate-500">Eligible contacts</div>
                    <div class="text-xl font-semibold text-green-700">{{ number_format($preview['eligible_count']) }}</div>
                </div>
                <div class="rounded-lg bg-white p-3">
                    <div class="text-xs text-slate-500">Duplicate phones</div>
                    <div class="text-xl font-semibold">{{ number_format($preview['duplicate_phone_count']) }}</div>
                </div>
            </div>

            <h4 class="mt-4 text-sm font-semibold text-slate-800">Selected lead statuses</h4>
            <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
                @foreach($preview['status_counts'] as $status => $count)
                    <div class="flex justify-between rounded bg-white px-3 py-2 text-sm">
                        <span>{{ ucwords(str_replace('_', ' ', $status)) }}</span>
                        <strong>{{ number_format($count) }}</strong>
                    </div>
                @endforeach
            </div>

            <h4 class="mt-4 text-sm font-semibold text-slate-800">Eligible contacts by status</h4>
            <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
                @foreach($preview['eligible_by_status'] as $status => $count)
                    <div class="flex justify-between rounded bg-white px-3 py-2 text-sm">
                        <span>{{ ucwords(str_replace('_', ' ', $status)) }}</span>
                        <strong>{{ number_format($count) }}</strong>
                    </div>
                @endforeach
            </div>

            <h4 class="mt-4 text-sm font-semibold text-slate-800">Excluded contacts</h4>
            <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-2">
                @foreach($preview['excluded'] as $reason => $count)
                    <div class="flex justify-between rounded bg-white px-3 py-2 text-sm">
                        <span>{{ ucwords(str_replace('_', ' ', $reason)) }}</span>
                        <strong>{{ number_format($count) }}</strong>
                    </div>
                @endforeach
            </div>
            <p class="mt-3 text-xs text-slate-600">
                Preview only. No messages were sent and no conversations were created.
            </p>
        </div>
    @endif

    @forelse($campaigns as $campaign)
        @php
            $selectedStatuses = is_array($campaign->lead_statuses)
                ? $campaign->lead_statuses
                : json_decode((string) $campaign->lead_statuses, true);
            $selectedStatuses = is_array($selectedStatuses) ? $selectedStatuses : [];
        @endphp
        <div class="border-t py-4 first:border-t-0">
            <div class="flex flex-wrap justify-between gap-3">
                <div>
                    <div class="font-medium text-slate-900">{{ $campaign->name }}</div>
                    <div class="text-xs text-slate-500 mt-1">
                        {{ ucfirst($campaign->campaign_type) }} ·
                        {{ implode(', ', array_map(fn($s) => ucwords(str_replace('_', ' ', $s)), $selectedStatuses)) }}
                    </div>
                    <div class="text-xs text-slate-400 mt-1">
                        Created {{ \Carbon\Carbon::parse($campaign->created_at)->format('d M Y, h:i A') }}
                    </div>
                </div>
                <div class="text-right">
                    <span class="inline-block rounded-full bg-slate-100 px-2.5 py-1 text-xs text-slate-700">
                        {{ ucfirst($campaign->status) }}
                    </span>
                    <div class="text-xs text-slate-500 mt-2">
                        Audience {{ number_format($campaign->audience_count) }} ·
                        Eligible {{ number_format($campaign->eligible_count) }}
                    </div>
                    <div class="mt-2 grid grid-cols-2 sm:grid-cols-5 gap-x-3 gap-y-1 text-xs text-slate-600">
                        <span>Sent: <strong>{{ number_format($campaign->sent_count) }}</strong></span>
                        <span>Delivered: <strong>{{ number_format($campaign->delivered_count) }}</strong></span>
                        <span>Failed: <strong>{{ number_format($campaign->failed_count) }}</strong></span>
                        <span>Unknown: <strong>{{ number_format($campaign->unknown_count) }}</strong></span>
                        <span>Replied: <strong>{{ number_format($campaign->replied_count) }}</strong></span>
                    </div>

                    @if((int) $campaign->unknown_count > 0)
                        <div class="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-left text-xs text-amber-900">
                            <strong>Unknown outcomes require manual verification.</strong>
                            These messages are never retried automatically. Check the provider using the recorded message reference where available.
                        </div>
                    @endif

                    @if((int) $campaign->stale_claim_count > 0)
                        <div class="mt-2 rounded-lg border border-orange-200 bg-orange-50 p-3 text-left text-xs text-orange-900">
                            <strong>{{ number_format($campaign->stale_claim_count) }} stale claim(s) detected.</strong>
                            These executions have remained pending with a claim for at least 30 minutes.
                        </div>
                    @endif

                    <div class="mt-3 flex flex-wrap justify-end gap-2">
                        @if(
                            in_array($campaign->status, ['launching', 'paused'], true)
                            && (int) $campaign->stale_claim_count > 0
                        )
                            <form method="POST"
                                  action="{{ route('centers.festive.reconcile-stale', $campaign->id) }}"
                                  onsubmit="return confirm('Mark {{ (int) $campaign->stale_claim_count }} pending claim(s) older than 30 minutes as UNKNOWN? This will NOT resend any message. Check provider outcomes manually before taking further action.');">
                                @csrf
                                <button type="submit"
                                        class="rounded-lg border border-orange-300 px-3 py-2 text-xs font-semibold text-orange-800 hover:bg-orange-100">
                                    Reconcile stale claims
                                </button>
                            </form>
                        @endif

                        <form method="POST"
                              action="{{ route('centers.festive.preview', $campaign->id) }}">
                            @csrf
                            <button type="submit"
                                    class="rounded-lg border border-indigo-300 px-3 py-2 text-xs font-medium text-indigo-700 hover:bg-indigo-50">
                                Preview audience
                            </button>
                        </form>

                        @if($campaign->status === 'draft')
                            <form method="POST"
                                  action="{{ route('centers.festive.launch', $campaign->id) }}"
                                  onsubmit="return confirm('Launch this campaign now? This will send messages to eligible opted-in contacts in a batch of up to 10.');">
                                @csrf
                                <button type="submit"
                                        class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-700">
                                    Launch campaign
                                </button>
                            </form>
                        @elseif($campaign->status === 'launching')
                            <form method="POST"
                                  action="{{ route('centers.festive.continue', $campaign->id) }}"
                                  onsubmit="return confirm('Process the next batch of up to 10 eligible contacts now?');">
                                @csrf
                                <button type="submit"
                                        class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-700">
                                    Continue batch
                                </button>
                            </form>
                            <form method="POST"
                                  action="{{ route('centers.festive.pause', $campaign->id) }}"
                                  onsubmit="return confirm('Pause this campaign? No further recipients will be claimed until you continue it.');">
                                @csrf
                                <button type="submit"
                                        class="rounded-lg border border-amber-300 px-3 py-2 text-xs font-medium text-amber-800 hover:bg-amber-50">
                                    Pause
                                </button>
                            </form>
                        @elseif($campaign->status === 'paused')
                            <form method="POST"
                                  action="{{ route('centers.festive.continue', $campaign->id) }}"
                                  onsubmit="return confirm('Resume this campaign and process the next batch of up to 10 eligible contacts?');">
                                @csrf
                                <button type="submit"
                                        class="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-700">
                                    Continue campaign
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @empty
        <p class="py-6 text-center text-sm text-slate-500">
            No campaigns yet. Create your first draft above.
        </p>
    @endforelse
</section>
@endsection
