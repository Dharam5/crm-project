@extends('layouts.app')
@section('title','Settings & Integrations')
@section('heading','Settings & Integrations')
@section('content')

<h1 class="text-2xl font-bold mb-5">Settings & Integrations</h1>

@if(session('success'))
<div class="mb-4 rounded-lg bg-green-50 border border-green-200 text-green-800 p-3 flex justify-between">
    <span>{{ session('success') }}</span>
    <button onclick="this.parentElement.remove()">✕</button>
</div>
@endif
@if($errors->any())
<div class="mb-4 rounded-lg bg-red-50 border border-red-200 text-red-800 p-3">
    @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
</div>
@endif

{{-- Tab nav --}}
<div class="mb-6 border-b overflow-x-auto">
    <nav class="flex gap-1 min-w-max">
        @foreach([['dograh','📞 Dograh AI'],['gemini','🤖 Gemini AI'],['meta','📱 Meta Leads'],['whatsapp','💬 WhatsApp']] as [$tab,$label])
        <a href="#{{ $tab }}"
           onclick="showTab('{{ $tab }}'); return false;"
           id="tab-{{ $tab }}"
           class="px-4 py-2.5 text-sm font-medium border-b-2 transition whitespace-nowrap border-transparent text-slate-500 hover:text-slate-800">
            {{ $label }}
        </a>
        @endforeach
    </nav>
</div>

{{-- ── DOGRAH ─────────────────────────────────────────────────────── --}}
<div id="section-dograh" class="settings-section">
    <form method="post" action="{{ route('settings.dograh') }}" class="bg-white border rounded-xl p-6 space-y-4 max-w-2xl">
        @csrf
        <div>
            <h2 class="font-semibold text-lg">Dograh AI Calling</h2>
            <p class="text-sm text-slate-500 mt-1">Dograh provider credentials and caller numbers are managed centrally by Digilytixs. Configure your permitted calling window below. Each eligible lead receives at most <strong>one</strong> initial AI call.</p>
        </div>

        @php $cfg = is_array($org?->dograh_config) ? $org->dograh_config : []; @endphp

        <div class="grid md:grid-cols-2 gap-4">
            @foreach([
                ['calling_hours_start', 'Calling starts (HH:MM)',       'text'],
                ['calling_hours_end',   'Calling ends (HH:MM)',         'text'],
                ['calling_timezone',    'Calling timezone (e.g. Asia/Kolkata)', 'text'],
                ['max_concurrent',      'Max concurrent calls',         'number'],
            ] as [$key, $label, $type])
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ $label }}</label>
                <input type="{{ $type }}" name="{{ $key }}"
                       value="{{ in_array($type,['password']) ? '' : ($cfg[$key] ?? '') }}"
                       placeholder="{{ in_array($type,['password']) && !empty($cfg[$key]) ? 'Saved — leave blank to keep' : '' }}"
                       class="mt-1 w-full border rounded-lg p-2 text-sm">
            </div>
            @endforeach
        </div>

        <div class="pt-4 border-t">
            <h3 class="font-semibold text-sm text-slate-800">One-time WhatsApp after AI calls</h3>
            <p class="text-xs text-slate-500 mt-1 mb-3">Choose which final AI-call outcomes trigger one WhatsApp follow-up. Each call can trigger at most one send attempt. Verified WhatsApp opt-in and an approved template are required.</p>

            @if($canConfigurePostCallWhatsapp ?? false)
                @php
                    $defaultPostCallOutcomes = ['completed', 'no-answer', 'busy', 'voicemail'];
                    $selectedPostCallOutcomes = $cfg['post_call_whatsapp_outcomes'] ?? $defaultPostCallOutcomes;
                @endphp
                <input type="hidden" name="post_call_whatsapp_outcomes_submitted" value="1">
                <div class="mt-4">
                    <label class="block text-sm font-medium text-slate-700 mb-1">Approved WhatsApp template</label>
                    <select name="post_call_whatsapp_template" class="w-full border rounded-lg p-2 text-sm">
                        <option value="">Do not send until a template is selected</option>
                        @foreach(($postCallWhatsappTemplates ?? []) as $template)
                            @php $templateValue = $template->name . '|' . $template->language; @endphp
                            <option value="{{ $templateValue }}"
                                @selected(($cfg['post_call_whatsapp_template'] ?? '') === $template->name && ($cfg['post_call_whatsapp_language'] ?? '') === $template->language)>
                                {{ $template->name }} ({{ $template->language }})
                            </option>
                        @endforeach
                    </select>
                    @if(empty($postCallWhatsappTemplates) || count($postCallWhatsappTemplates) === 0)
                        <p class="text-xs text-amber-700 mt-1">No approved templates synced. Sync an approved template in WhatsApp Journeys first.</p>
                    @endif
                </div>

                <div class="grid sm:grid-cols-2 gap-2">
                    @foreach([
                        'completed' => 'Completed',
                        'no-answer' => 'No answer',
                        'busy' => 'Busy',
                        'voicemail' => 'Voicemail',
                        'failed' => 'Failed',
                    ] as $outcome => $label)
                        <label class="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox"
                                   name="post_call_whatsapp_outcomes[]"
                                   value="{{ $outcome }}"
                                   @checked(in_array($outcome, $selectedPostCallOutcomes, true))
                                   class="rounded border-slate-300">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
            @else
                <p class="text-xs text-slate-500">Available on eligible Scale and AUTOLEAD PRO subscriptions.</p>
            @endif
        </div>

        <div class="pt-2 border-t">
            <div class="text-xs text-slate-500 font-semibold mb-1">DOGRAH WEBHOOK CALLBACK URL</div>
            <code class="text-xs break-all bg-slate-50 rounded px-2 py-1">{{ url('/api/webhooks/dograh') }}</code>
            <p class="text-xs text-slate-500 mt-1">The platform administrator configures this callback and its signing secret.</p>
        </div>

        <button class="bg-blue-700 text-white rounded-lg px-5 py-2 font-medium">Save Dograh settings</button>
    </form>
</div>

{{-- ── GEMINI AI ───────────────────────────────────────────────────── --}}
<div id="section-gemini" class="settings-section hidden">
    <form method="post" action="{{ route('settings.gemini') }}" class="bg-white border rounded-xl p-6 space-y-4 max-w-2xl">
        @csrf
        <div>
            <h2 class="font-semibold text-lg">Google Gemini AI</h2>
            <p class="text-sm text-slate-500 mt-1">Powers AI call scripts, WhatsApp replies, 7-signal lead scoring, re-engagement messages, and bi-weekly performance reports.</p>
        </div>

        @php $gem = is_array($org->gemini_config) ? $org->gemini_config : []; @endphp

        <div>
            <label class="block text-sm font-medium text-slate-700">Gemini API Key</label>
            <input type="password" name="api_key"
                   placeholder="{{ !empty($gem['api_key']) ? 'Saved securely — leave blank to keep current' : 'Enter your Google AI Studio API key' }}"
                   class="mt-1 w-full border rounded-lg p-2 text-sm">
            <p class="text-xs text-slate-500 mt-1">Get your free API key at <a href="https://aistudio.google.com/app/apikey" target="_blank" class="text-blue-700 underline">aistudio.google.com</a></p>
        </div>

        <div>
            <label class="block text-sm font-medium text-slate-700">Model (default: gemini-2.0-flash)</label>
            <input type="text" name="model"
                   value="{{ $gem['model'] ?? 'gemini-2.0-flash' }}"
                   class="mt-1 w-full border rounded-lg p-2 text-sm">
            <p class="text-xs text-slate-500 mt-1">Recommended: <code>gemini-2.0-flash</code> (fast + cheap). Use <code>gemini-1.5-pro</code> for deeper analysis.</p>
        </div>

        <div class="p-4 bg-blue-50 border border-blue-200 rounded-xl text-sm">
            <div class="font-semibold text-blue-800 mb-2">What Gemini powers in AUTOLEADS PRO</div>
            <div class="grid sm:grid-cols-2 gap-1 text-blue-700 text-xs">
                @foreach([
                    'AI voice call scripts (auto-generated for each lead)',
                    'WhatsApp AI replies (per conversation)',
                    '7-signal lead scoring (every 15 min)',
                    'Day-21 & Day-45 re-engagement messages',
                    'Bi-weekly performance report analysis',
                    'AI-powered lead qualification insights',
                ] as $f)
                <div class="flex gap-1.5"><span class="text-green-600">✓</span> {{ $f }}</div>
                @endforeach
            </div>
        </div>

        @if(!empty($gem['api_key']))
        <div class="flex items-center gap-2 text-sm text-green-700 bg-green-50 border border-green-200 rounded-lg p-3">
            <span class="text-lg">✅</span> Gemini API key is configured. AI features are active.
        </div>
        @else
        <div class="flex items-center gap-2 text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg p-3">
            <span class="text-lg">⚠️</span> No API key saved. AI features will not run until a key is added.
        </div>
        @endif

        <button class="bg-blue-700 text-white rounded-lg px-5 py-2 font-medium">Save Gemini settings</button>
    </form>
</div>

{{-- ── META LEADS ──────────────────────────────────────────────────── --}}
<div id="section-meta" class="settings-section hidden">
    <section class="bg-white border rounded-xl p-6 space-y-4 max-w-2xl">
        <div>
            <h2 class="font-semibold text-lg">Facebook & Instagram Lead Ads</h2>
            <p class="text-sm text-slate-500 mt-1">Connect Meta once. New Instant Form submissions will be delivered to this organization's CRM automatically. Leads start as New and Unassigned.</p>
        </div>

        @php $meta = is_array($org->meta_config) ? $org->meta_config : []; @endphp

        @if(!empty($meta['selected_page']['id']))
        <div class="rounded-lg bg-green-50 border border-green-200 p-4">
            <div class="font-semibold text-green-800">✅ Meta account connected</div>
            <div class="text-sm text-green-700 mt-1">Page: {{ $meta['selected_page']['name'] ?? $meta['selected_page']['id'] }}</div>
            <div class="text-sm text-green-700">Lead form: {{ $meta['form_name'] ?? 'Not selected' }}</div>
        </div>
        @else
        <div class="rounded-lg bg-amber-50 border border-amber-200 p-4 text-sm text-amber-800">
            ⚠️ Meta account is not connected yet.
        </div>
        @endif

        @if(in_array(auth()->user()->role, ['owner','admin'], true))

        <a href="{{ route('meta.connect') }}" class="inline-flex rounded-lg bg-blue-700 text-white px-4 py-2 text-sm font-medium">
            {{ !empty($meta['pages']) ? 'Reconnect / refresh Meta' : 'Connect Meta account' }}
        </a>

        @if(!empty($meta['pages']))
        <form method="post" action="{{ route('meta.page') }}" class="space-y-2">
            @csrf
            <label class="block text-sm font-medium">Select Facebook Page
                <select name="page_id" required class="mt-1 w-full border rounded-lg p-2">
                    <option value="">Choose a Page</option>
                    @foreach($meta['pages'] as $page)
                    <option value="{{ $page['id'] }}" @selected(($meta['selected_page']['id'] ?? '') === $page['id'])>{{ $page['name'] ?? $page['id'] }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg border px-4 py-2 text-sm">Connect selected Page & load forms</button>
        </form>
        @endif

        @if(!empty($meta['forms']))
        <form method="post" action="{{ route('meta.form') }}" class="space-y-2">
            @csrf
            <label class="block text-sm font-medium">Select Lead Form
                <select name="form_id" required class="mt-1 w-full border rounded-lg p-2">
                    <option value="">Choose a Lead Form</option>
                    @foreach($meta['forms'] as $form)
                    <option value="{{ $form['id'] }}" @selected(($meta['form_id'] ?? '') === $form['id'])>{{ $form['name'] ?? $form['id'] }} ({{ $form['status'] ?? 'unknown' }})</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg border px-4 py-2 text-sm">Save Lead Form</button>
        </form>
        @endif

        @if(!empty($org->meta_page_id) || !empty($meta['selected_page']['id']) || !empty($meta['access_token']) || !empty($meta['pages']))
        <form method="post" action="{{ route('meta.disconnect') }}" onsubmit="return confirm('Disconnect Meta? Existing CRM leads will remain.');">
            @csrf
            @method('delete')
            <button type="submit" class="text-sm text-red-700 underline">Disconnect Meta account</button>
        </form>
        @endif

        @endif

        <div class="border-t pt-3">
            <div class="text-xs text-slate-500 font-semibold mb-1">WEBHOOK CALLBACK URL</div>
            <code class="text-xs break-all bg-slate-50 rounded px-2 py-1">{{ url('/api/webhooks/meta') }}</code>
            <p class="text-xs text-slate-500 mt-2">Subscribe the Meta app to the Page object and the leadgen field. HTTPS required.</p>
        </div>
    </section>

    @include('meta.sync-panel')
</div>

{{-- ── WHATSAPP ────────────────────────────────────────────────────── --}}
<div id="section-whatsapp" class="settings-section hidden">
    <section class="bg-white border rounded-xl p-6 space-y-4 max-w-3xl">
        <div>
            <h2 class="font-semibold text-lg">WhatsApp Business Cloud API & AI Chat</h2>
            <p class="text-sm text-slate-500 mt-1">Connect the official Meta WhatsApp Cloud API. Secrets are encrypted. Outbound messages require customer opt-in and approved templates outside the 24-hour window.</p>
        </div>

        @if(in_array(auth()->user()->role, ['owner','admin'], true))
        @php $wa = is_array($org->whatsapp_config) ? $org->whatsapp_config : []; @endphp

        <form method="post" action="{{ route('settings.whatsapp') }}" class="grid md:grid-cols-2 gap-4">
            @csrf
            @foreach([
                ['phone_number_id',  'WhatsApp Phone Number ID',         'text'],
                ['waba_id',          'WhatsApp Business Account ID',     'text'],
                ['access_token',     'Permanent Access Token',           'password'],
                ['verify_token',     'Webhook Verify Token',             'text'],
                ['graph_api_version','Graph API version (e.g. v23.0)',   'text'],
            ] as [$key, $label, $type])
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ $label }}</label>
                <input type="{{ $type }}" name="{{ $key }}"
                       value="{{ $type === 'password' ? '' : ($wa[$key] ?? '') }}"
                       placeholder="{{ $type === 'password' && !empty($wa[$key]) ? 'Saved — leave blank to keep' : '' }}"
                       class="mt-1 w-full border rounded-lg p-2 text-sm">
            </div>
            @endforeach

            <div class="md:col-span-2 border-t pt-3">
                <div class="text-sm font-semibold mb-2">AI Reply Settings (powered by Gemini)</div>
                <p class="text-xs text-slate-500 mb-3">These settings control the WhatsApp AI assistant. Gemini API key must be configured in the Gemini tab above.</p>
            </div>

            <div class="md:col-span-2">
                <label class="block text-sm font-medium text-slate-700">AI System Instructions</label>
                <textarea name="ai_system_prompt" rows="4"
                    class="mt-1 w-full border rounded-lg p-2 text-sm"
                    placeholder="You are a helpful real estate sales assistant. Use only verified project information. Never commit to prices or availability without confirmation. Escalate when unsure.">{{ $wa['ai_system_prompt'] ?? '' }}</textarea>
            </div>

            <div class="md:col-span-2">
                <button class="bg-green-700 text-white rounded-lg px-5 py-2 font-medium">Save WhatsApp settings</button>
            </div>
        </form>

        <form method="post" action="{{ route('settings.missed-visit-whatsapp') }}"
              class="border-t pt-4 space-y-3">
            @csrf
            <div>
                <h3 class="font-semibold text-sm">Manual No Show recovery template</h3>
                <p class="text-xs text-slate-500 mt-1">
                    Select an approved template owned by this organization. This only saves configuration;
                    it does not send messages or activate automated recovery.
                </p>
            </div>

            @if($canConfigureMissedVisitWhatsapp ?? false)
                <label class="block text-sm font-medium text-slate-700">
                    Approved missed-visit recovery template
                </label>
                <select name="missed_visit_whatsapp_template"
                        class="w-full border rounded-lg p-2 text-sm">
                    <option value="">No template selected</option>
                    @foreach(($missedVisitWhatsappTemplates ?? []) as $template)
                        @php $missedVisitValue = $template->name . '|' . $template->language; @endphp
                        <option value="{{ $missedVisitValue }}"
                            @selected(($wa['missed_visit_whatsapp_template'] ?? '') === $template->name
                                && ($wa['missed_visit_whatsapp_language'] ?? '') === $template->language)>
                            {{ $template->name }} ({{ $template->language }})
                        </option>
                    @endforeach
                </select>
                @if(empty($missedVisitWhatsappTemplates) || count($missedVisitWhatsappTemplates) === 0)
                    <p class="text-xs text-amber-700">
                        No approved templates are currently synced for this organization.
                        Template sync remains deferred.
                    </p>
                @endif
                <button class="bg-slate-800 text-white rounded-lg px-4 py-2 text-sm font-medium">
                    Save recovery template
                </button>
            @else
                <p class="text-xs text-slate-500">
                    Available only with the AUTOLEAD PRO missed-visit recovery entitlement and enabled WhatsApp service.
                </p>
            @endif
        </form>

        <form method="post" action="{{ route('settings.appointment-reminder-whatsapp') }}"
              class="border-t pt-4 space-y-3">
            @csrf
            <div>
                <h3 class="font-semibold text-sm">Site Visit Appointment Reminders</h3>
                <p class="text-xs text-slate-500 mt-1">
                    Configure separate approved templates for 24-hour and 3-hour reminders.
                    This saves settings only; automated sending remains paused.
                </p>
            </div>

            @if($canConfigureAppointmentReminders ?? false)
                @foreach(['24h' => '24-hour reminder', '3h' => '3-hour reminder'] as $slot => $label)
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ $label }} template</label>
                        <select name="appointment_reminder_{{ $slot }}_template"
                                class="mt-1 w-full border rounded-lg p-2 text-sm">
                            <option value="">No template selected</option>
                            @foreach(($appointmentReminderTemplates ?? []) as $template)
                                @php $reminderValue = $template->name . '|' . $template->language; @endphp
                                <option value="{{ $reminderValue }}"
                                    @selected(($wa["appointment_reminder_{$slot}_template"] ?? '') === $template->name
                                        && ($wa["appointment_reminder_{$slot}_language"] ?? '') === $template->language)>
                                    {{ $template->name }} ({{ $template->language }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endforeach

                @if(empty($appointmentReminderTemplates) || count($appointmentReminderTemplates) === 0)
                    <p class="text-xs text-amber-700">
                        No approved templates are synced for this organization. Template sync is deferred.
                    </p>
                @endif

                <button class="bg-slate-800 text-white rounded-lg px-4 py-2 text-sm font-medium">
                    Save appointment reminder templates
                </button>
            @else
                <p class="text-xs text-slate-500">
                    Available with the appointment WhatsApp reminder entitlement and enabled WhatsApp service.
                </p>
            @endif
        </form>

        <div class="border-t pt-4">
            <div class="text-xs text-slate-500 font-semibold mb-1">ORGANIZATION WEBHOOK CALLBACK URL</div>
            <code class="text-xs break-all bg-slate-50 rounded px-2 py-1">{{ url('/api/webhooks/whatsapp/'.$org->slug) }}</code>
            <p class="text-xs text-slate-500 mt-2">Add this in your Meta App Webhooks. Subscribe to the WhatsApp Business Account messages field. The verify token must match above.</p>
        </div>

        <div class="rounded-lg bg-amber-50 border border-amber-200 p-3 text-sm text-amber-900">
            Outbound messages require recorded customer opt-in. Free-form replies are restricted to the 24-hour customer service window; outside it, use an approved WhatsApp template.
        </div>

        @else
        <p class="text-sm text-slate-500">Only organization owners and admins can manage WhatsApp integration.</p>
        @endif
    </section>
</div>

@push('scripts')
<script>
function showTab(name) {
    document.querySelectorAll('.settings-section').forEach(s => s.classList.add('hidden'));
    document.querySelectorAll('[id^="tab-"]').forEach(t => {
        t.classList.remove('border-blue-700','text-blue-700');
        t.classList.add('border-transparent','text-slate-500');
    });
    document.getElementById('section-' + name).classList.remove('hidden');
    const tab = document.getElementById('tab-' + name);
    tab.classList.add('border-blue-700','text-blue-700');
    tab.classList.remove('border-transparent','text-slate-500');
}
// Auto-open tab from URL hash or default to dograh
const hash = window.location.hash.replace('#','') || 'dograh';
showTab(['dograh','gemini','meta','whatsapp'].includes(hash) ? hash : 'dograh');
</script>
@endpush

@endsection
