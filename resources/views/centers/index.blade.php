@extends('layouts.app')
@section('title','Automation Centers')
@section('heading','AUTOLEADS PRO Centers')
@section('content')

{{-- Tab nav --}}
<div class="mb-5 border-b overflow-x-auto">
    <nav class="flex gap-1 min-w-max pb-0.5">
        @foreach([
            ['overview',      '⚡', 'Overview'],
            ['whatsapp',      '💬', 'WhatsApp'],
            ['appointments',  '📅', 'Appointments'],
            ['capi',          '📡', 'Meta CAPI'],
            ['reengagement',  '🔄', 'Re-engagement'],
            ['referrals',     '🎁', 'Referrals'],
            ['reports',       '📋', 'Reports'],
            ['agents',        '🤖', 'Agents'],
        ] as [$key, $icon, $label])
        <a href="{{ route('centers.index', ['center' => $key]) }}"
           class="flex items-center gap-1.5 px-4 py-2.5 text-sm font-medium border-b-2 transition whitespace-nowrap
                  {{ $center === $key ? 'border-blue-700 text-blue-700' : 'border-transparent text-slate-500 hover:text-slate-800' }}">
            {{ $icon }} {{ $label }}
        </a>
        @endforeach
    </nav>
</div>

{{-- ══════════════════════════════════════════════════════════════════
     OVERVIEW
══════════════════════════════════════════════════════════════════ --}}
@if($center === 'overview')
<div class="grid sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
    @foreach([
        ['Appointments',     $counts['appointments']??0,          'appointments', '📅', 'bg-yellow-50 text-yellow-700'],
        ['WA Journeys',      $counts['automation_journeys']??0,   'whatsapp',     '💬', 'bg-green-50 text-green-700'],
        ['CAPI Events Sent', $capiStats['sent']??0,               'capi',         '📡', 'bg-blue-50 text-blue-700'],
        ['Re-engagements',   ($counts['reengagement_executions']??0), 'reengagement','🔄','bg-purple-50 text-purple-700'],
        ['Referrals',        $counts['referrals']??0,             'referrals',    '🎁', 'bg-pink-50 text-pink-700'],
        ['Reports Generated',$counts['ai_reports']??0,            'reports',      '📋', 'bg-slate-50 text-slate-700'],
        ['CAPI Pending',     $capiStats['pending']??0,            'capi',         '⏳', 'bg-orange-50 text-orange-700'],
        ['CAPI Failed',      $capiStats['failed']??0,             'capi',         '⚠️', 'bg-red-50 text-red-700'],
        ['CAPI Processing',  $capiStats['processing']??0,         'capi',         '🔄', 'bg-blue-50 text-blue-700'],
        ['CAPI Unknown',     $capiStats['unknown']??0,            'capi',         '❔', 'bg-orange-50 text-orange-700'],
    ] as [$label, $count, $link, $icon, $style])
    <a href="{{ route('centers.index',['center'=>$link]) }}" class="{{ $style }} border rounded-xl p-4 hover:shadow-sm transition">
        <div class="text-xs opacity-70 mb-1">{{ $icon }} {{ $label }}</div>
        <div class="text-3xl font-bold">{{ number_format($count) }}</div>
    </a>
    @endforeach
</div>

<div class="grid xl:grid-cols-2 gap-5">
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Phase 3 Engine Status</h2>
        @foreach([
            ['Gemini AI Integration', 'Configured in Settings → Gemini API Key', 'bg-green-100 text-green-800', 'Active'],
            ['7-Signal Lead Scoring', 'Runs every 15 min on new leads', 'bg-green-100 text-green-800', 'Active'],
            ['AI WhatsApp Replies', $canUseWhatsappAiReplies ? 'Enable per conversation in WA Inbox' : 'Requires AUTOLEAD PRO with WhatsApp enabled', $canUseWhatsappAiReplies ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700', $canUseWhatsappAiReplies ? 'Available' : 'Locked'],
            ['AI Call Script Generation', $canUseAiCalling ? 'Available when AI initial calling is enabled' : 'Requires Scale or AUTOLEAD PRO with AI calling enabled', $canUseAiCalling ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700', $canUseAiCalling ? 'Available' : 'Locked'],
            ['Meta CAPI Events', 'Fires on status changes automatically', 'bg-green-100 text-green-800', 'Active'],
            ['45-Day Re-engagement', $canUseWhatsappReengagement ? 'WhatsApp campaigns available; manual tasks remain available' : 'WhatsApp campaigns require AUTOLEAD PRO; manual tasks remain available', $canUseWhatsappReengagement ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700', $canUseWhatsappReengagement ? 'Available' : 'Manual only'],
            ['60-Day Re-engagement', $canUseWhatsappReengagement ? 'WhatsApp campaigns available; manual tasks remain available' : 'WhatsApp campaigns require AUTOLEAD PRO; manual tasks remain available', $canUseWhatsappReengagement ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700', $canUseWhatsappReengagement ? 'Available' : 'Manual only'],
            ['Bi-weekly AI Reports', 'Generate manually → email delivery ready', 'bg-green-100 text-green-800', 'Active'],
        ] as [$feature, $desc, $style, $status])
        <div class="flex items-start gap-3 py-2 border-t first:border-t-0">
            <span class="text-xs font-medium {{ $style }} rounded-full px-2 py-0.5 mt-0.5 whitespace-nowrap">{{ $status }}</span>
            <div>
                <div class="text-sm font-medium">{{ $feature }}</div>
                <div class="text-xs text-slate-500">{{ $desc }}</div>
            </div>
        </div>
        @endforeach
    </div>
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-3">Recent Appointments</h2>
        @forelse($appointments->take(6) as $a)
        <div class="border-t py-2.5 text-sm flex justify-between gap-2">
            <div>
                <div class="font-medium">Lead #{{ $a->lead_id }}</div>
                <div class="text-xs text-slate-500">{{ \Carbon\Carbon::parse($a->starts_at)->format('d M, h:i A') }} · {{ $a->location ?? 'No location' }}</div>
            </div>
            <span class="text-xs px-2 py-0.5 rounded-full h-fit
                {{ match($a->status){ 'completed'=>'bg-green-100 text-green-800','no_show'=>'bg-red-100 text-red-700','cancelled'=>'bg-slate-100 text-slate-700',default=>'bg-yellow-100 text-yellow-800' } }}">
                {{ ucfirst(str_replace('_',' ',$a->status)) }}
            </span>
        </div>
        @empty
        <p class="text-sm text-slate-500">No appointments yet. <a href="{{ route('centers.index',['center'=>'appointments']) }}" class="text-blue-700">Schedule one →</a></p>
        @endforelse
    </div>
</div>

{{-- ══ WHATSAPP JOURNEYS ══════════════════════════════════════════════ --}}
@elseif($center === 'whatsapp')
<div class="grid xl:grid-cols-3 gap-5">
    <div class="xl:col-span-2 bg-white border rounded-xl p-5">
        <div class="flex justify-between items-center mb-4">
            <h2 class="font-semibold">14-Day Nurture Journeys</h2>
            <div class="flex flex-wrap gap-2">
                @if($canUseWhatsappJourneys)
                    <a href="{{ route('centers.whatsapp-journeys') }}" class="text-sm bg-blue-700 text-white px-4 py-2 rounded-lg">Manage 14-Day Journeys →</a>
                @endif
                @if($canUseWhatsappInbox)
                    <a href="{{ route('whatsapp.index') }}" class="text-sm bg-green-700 text-white px-4 py-2 rounded-lg">Open WA Inbox →</a>
                @endif
            </div>
        </div>
        @forelse($journeys as $j)
        <div class="border rounded-lg p-4 mb-3">
            <div class="flex justify-between items-start">
                <div>
                    <div class="font-medium">{{ $j->name }}</div>
                    <div class="text-xs text-slate-500 mt-0.5">{{ ucfirst($j->journey_type) }} · {{ $j->duration_days }}-day journey</div>
                </div>
                <span class="text-xs px-2 py-0.5 rounded-full {{ $j->is_active ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700' }}">
                    {{ $j->is_active ? 'Active' : 'Paused' }}
                </span>
            </div>
        </div>
        @empty
        <div class="text-center py-8 text-slate-500">
            <div class="text-3xl mb-2">💬</div>
            <p class="text-sm mb-3">No journeys configured yet.</p>
            <p class="text-xs text-slate-400">Create and edit your daily message schedule in the Journey Manager.</p>
            @if($canUseWhatsappJourneys)
                <a href="{{ route('centers.whatsapp-journeys') }}" class="inline-block mt-3 text-sm font-medium text-blue-700">Open Journey Manager →</a>
            @else
                <p class="text-xs text-amber-700 mt-3">14-Day WhatsApp Journeys are available on AUTOLEAD PRO.</p>
            @endif
        </div>
        @endforelse

        <div class="mt-5 bg-blue-50 border border-blue-200 rounded-xl p-4 text-sm">
            <div class="font-semibold text-blue-800 mb-2">How 14-Day WhatsApp Nurture Works</div>
            <div class="text-blue-700 space-y-1 text-xs">
                <div>• Day 0: Instant welcome after lead capture (requires opt-in + approved template)</div>
                <div>• Day 1: Property interest follow-up</div>
                <div>• Day 3: Social proof / testimonial</div>
                <div>• Day 7: Site visit invitation</div>
                <div>• Day 14: Final nudge with limited availability</div>
                <div>• Journey stops when: lead books, opts out, or replies (human takes over)</div>
            </div>
        </div>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-3">WhatsApp Stats</h2>
        <div class="space-y-3 text-sm">
            @foreach([
                ['Active journeys',    $counts['automation_journeys']??0],
                ['Enrolled leads',     $counts['automation_enrollments']??0],
                ['Step executions',    isset($counts['automation_step_executions']) ? $counts['automation_step_executions'] : '—'],
            ] as [$label, $value])
            <div class="flex justify-between border-b pb-2">
                <span class="text-slate-600">{{ $label }}</span>
                <span class="font-semibold">{{ $value }}</span>
            </div>
            @endforeach
        </div>
        <div class="mt-5 p-3 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-900">
            <strong>Reminder:</strong> All outbound WhatsApp messages must use Meta-approved templates unless sent within a 24-hour customer service window.
        </div>
    </div>
</div>

<div class="mt-5 bg-white border rounded-xl p-5">
    <div class="flex flex-wrap justify-between items-center gap-3">
        <div>
            <h2 class="font-semibold text-slate-900">🎉 Festive &amp; Offers Campaigns</h2>
            <p class="text-sm text-slate-500 mt-1">
                Create and manually launch promotional WhatsApp campaigns for selected lead statuses.
            </p>
            <p class="text-xs text-slate-400 mt-1">
                Separate from automated journeys and re-engagement. No scheduled campaign sending.
            </p>
        </div>
        @if($canUseFestiveWhatsappCampaigns)
            <a href="{{ route('centers.festive.index') }}"
               class="text-sm bg-purple-700 text-white px-4 py-2 rounded-lg">
                Manage Festive Campaigns →
            </a>
        @else
            <span class="text-xs bg-slate-100 text-slate-600 px-3 py-2 rounded-lg">
                AUTOLEAD PRO feature
            </span>
        @endif
    </div>
</div>

{{-- ══ APPOINTMENTS ═══════════════════════════════════════════════════ --}}
@elseif($center === 'appointments')
<div class="grid xl:grid-cols-3 gap-5">
    <div class="xl:col-span-2 bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Scheduled Site Visits</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-slate-500 border-b">
                    <tr><th class="pb-2">Lead</th><th>Date & Time</th><th>Location</th><th>Assigned</th><th>Status</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse($appointments as $a)
                    @php
                        $lead = $leads->firstWhere('id', $a->lead_id);
                        $assignee = $teamMembers->firstWhere('id', $a->assigned_user_id);
                        $statusStyle = match($a->status){
                            'completed' => 'bg-green-100 text-green-800',
                            'no_show'   => 'bg-red-100 text-red-700',
                            'cancelled' => 'bg-slate-100 text-slate-600',
                            'confirmed' => 'bg-blue-100 text-blue-800',
                            default     => 'bg-yellow-100 text-yellow-800',
                        };
                    @endphp
                    <tr class="border-t">
                        <td class="py-3">
                            @if($lead)
                            <a href="{{ route('leads.show', $lead->id) }}" class="font-medium text-blue-700">{{ $lead->name }}</a>
                            <div class="text-xs text-slate-400">{{ $lead->phone }}</div>
                            @else
                            <span class="text-slate-500">Lead #{{ $a->lead_id }}</span>
                            @endif
                        </td>
                        <td class="text-slate-700">{{ \Carbon\Carbon::parse($a->starts_at)->format('d M Y, h:i A') }}</td>
                        <td class="text-slate-500">{{ $a->location ?? '—' }}</td>
                        <td class="text-slate-500">{{ $assignee?->name ?? 'Unassigned' }}</td>
                        <td><span class="text-xs px-2 py-0.5 rounded-full {{ $statusStyle }}">{{ ucfirst(str_replace('_',' ',$a->status)) }}</span></td>
                        <td class="py-3">
                            @if(!in_array($a->status,['completed','cancelled','no_show']))
                            <form method="post" action="{{ route('centers.appointment.status', $a->id) }}" class="flex gap-1">
                                @csrf @method('PATCH')
                                <select name="status" class="text-xs border rounded p-1">
                                    <option value="confirmed">Confirm</option>
                                    <option value="completed">Mark Done</option>
                                    <option value="no_show">No-show</option>
                                    <option value="cancelled">Cancel</option>
                                </select>
                                <button class="text-xs bg-slate-800 text-white px-2 rounded">Update</button>
                            </form>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="py-8 text-center text-slate-500">No appointments yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Schedule Site Visit</h2>
        <form method="post" action="{{ route('centers.appointment') }}" class="space-y-3">
            @csrf
            <div>
                <label class="text-xs font-medium text-slate-700">Lead *</label>
                <select name="lead_id" required class="mt-1 w-full border rounded-lg p-2 text-sm">
                    <option value="">Select a lead</option>
                    @foreach($leads as $l)
                    <option value="{{ $l->id }}">{{ $l->name }} {{ $l->phone ? '· '.$l->phone : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Date & Time *</label>
                <input type="datetime-local" name="starts_at" required class="mt-1 w-full border rounded-lg p-2 text-sm" min="{{ now()->addMinutes(30)->format('Y-m-d\TH:i') }}">
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Location</label>
                <input name="location" class="mt-1 w-full border rounded-lg p-2 text-sm" placeholder="Site address / office">
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Assign to</label>
                <select name="assigned_user_id" class="mt-1 w-full border rounded-lg p-2 text-sm">
                    <option value="">Unassigned</option>
                    @foreach($teamMembers as $u)
                    <option value="{{ $u->id }}">{{ $u->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Notes</label>
                <textarea name="notes" rows="2" class="mt-1 w-full border rounded-lg p-2 text-sm" placeholder="Any notes for the team..."></textarea>
            </div>
            <button class="w-full bg-yellow-600 text-white rounded-lg py-2 font-medium text-sm">Schedule Visit</button>
        </form>
        <div class="mt-4 text-xs text-slate-500 bg-slate-50 rounded-lg p-3">
            @if($canSendAppointmentWhatsappReminders)
                An automatic WhatsApp site-visit reminder is enabled for eligible leads with verified opt-in consent.
            @else
                Appointment scheduling is available on your package. Automatic WhatsApp reminders require AUTOLEAD PRO with WhatsApp enabled.
            @endif
        </div>
    </div>
</div>

{{-- ══ META CAPI ══════════════════════════════════════════════════════ --}}
@elseif($center === 'capi')
<div class="grid xl:grid-cols-4 gap-4 mb-5">
    @foreach([
        ['Events Sent',    $capiStats['sent'],       'bg-green-50 text-green-700'],
        ['Pending',        $capiStats['pending'],    'bg-yellow-50 text-yellow-700'],
        ['Processing',     $capiStats['processing'], 'bg-blue-50 text-blue-700'],
        ['Failed',         $capiStats['failed'],     'bg-red-50 text-red-700'],
        ['Unknown',        $capiStats['unknown'],    'bg-orange-50 text-orange-700'],
        ['Skipped',        $capiStats['skipped'],    'bg-slate-50 text-slate-700'],
        ['Total',          ($capiStats['sent']+$capiStats['pending']+$capiStats['processing']+$capiStats['failed']+$capiStats['unknown']+$capiStats['skipped']), 'bg-slate-50 text-slate-700'],
    ] as [$label, $count, $style])
    <div class="{{ $style }} border rounded-xl p-4">
        <div class="text-xs opacity-70">{{ $label }}</div>
        <div class="text-3xl font-bold mt-1">{{ number_format($count) }}</div>
    </div>
    @endforeach
</div>

<div class="bg-white border rounded-xl p-5 mb-5">
    <div class="flex justify-between items-center mb-2">
        <h2 class="font-semibold">Event Mapping</h2>
        <span class="text-xs text-slate-500">Events fire automatically on lead status changes</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-slate-500 border-b">
                <tr><th class="pb-2">CRM Status Change</th><th>Meta Event Fired</th><th>Notes</th></tr>
            </thead>
            <tbody>
                @foreach([
                    ['New Lead created',          'Lead',              'On webhook or manual creation'],
                    ['Status → Qualified',         'ViewContent',       'Signals intent to Meta'],
                    ['Status → Site Visit Sched.', 'Schedule',          'High-value signal for ROAS'],
                    ['Status → Site Visit Done',   'InitiateCheckout',  'Near-conversion signal'],
                    ['Status → Booked',            'Purchase',          'Revenue event — includes value if set'],
                    ['Status → Not Qualified',     '(no event)',        'Excluded to avoid noise'],
                ] as [$crm, $event, $note])
                <tr class="border-t">
                    <td class="py-2.5 font-medium">{{ $crm }}</td>
                    <td><span class="text-xs font-mono bg-blue-50 text-blue-800 px-2 py-0.5 rounded">{{ $event }}</span></td>
                    <td class="text-slate-500 text-xs">{{ $note }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4 p-3 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-900">
        <strong>Setup required:</strong> Add your Meta Pixel ID and access token in
        <a href="{{ route('settings') }}" class="underline">Settings → Meta Integration</a>. CAPI events will not send until these are configured.
    </div>
</div>

<div class="bg-white border rounded-xl p-5">
    <h2 class="font-semibold mb-4">Recent CAPI Events</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-slate-500 border-b">
                <tr><th class="pb-2">Event</th><th>Lead</th><th>Status</th><th>Attempts</th><th>Sent At</th><th>Error</th><th></th></tr>
            </thead>
            <tbody>
                @forelse($capiEvents as $e)
                <tr class="border-t">
                    <td class="py-2.5"><span class="font-mono text-xs bg-blue-50 text-blue-800 px-2 py-0.5 rounded">{{ $e->event_name }}</span></td>
                    <td class="text-slate-600">Lead #{{ $e->lead_id }}</td>
                    <td>
                        <span class="text-xs px-2 py-0.5 rounded-full {{ match($e->status){'sent'=>'bg-green-100 text-green-800','pending'=>'bg-yellow-100 text-yellow-800','processing'=>'bg-blue-100 text-blue-800','failed'=>'bg-red-100 text-red-700','unknown'=>'bg-orange-100 text-orange-800','skipped'=>'bg-slate-100 text-slate-700',default=>'bg-slate-100 text-slate-700'} }}">
                            {{ $e->status === 'unknown' ? 'Unknown — verify delivery' : ucfirst($e->status) }}
                        </span>
                    </td>
                    <td class="text-center">{{ $e->attempts }}</td>
                    <td class="text-xs text-slate-500">{{ $e->sent_at ? \Carbon\Carbon::parse($e->sent_at)->format('d M, H:i') : '—' }}</td>
                    <td class="text-xs text-red-600 max-w-xs truncate">{{ $e->error_message ?? '—' }}</td>
                    <td>
                        @if(in_array($e->status, ['failed']))
                        <form method="post" action="{{ route('centers.capi.retry', $e->id) }}">@csrf
                            <button class="text-xs text-blue-700 underline">Retry</button>
                        </form>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="7" class="py-6 text-center text-slate-500">No CAPI events yet. Configure Meta Pixel in Settings to start.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- ══ RE-ENGAGEMENT ══════════════════════════════════════════════════ --}}
@elseif($center === 'reengagement')
<div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-4 mb-5">
    @foreach([
        ['Day-21 WhatsApp Sent', $reengagementStats['day21'], 'bg-purple-50 text-purple-700'],
        ['Day-45 WhatsApp Sent', $reengagementStats['day45'], 'bg-indigo-50 text-indigo-700'],
        ['Responded', $reengagementStats['responded'], 'bg-green-50 text-green-700'],
        ['Re-converted', $reengagementStats['converted'], 'bg-emerald-50 text-emerald-700'],
        ['Manual Tasks Pending', $reengagementStats['tasks_pending'], 'bg-amber-50 text-amber-700'],
        ['Manual Tasks Completed', $reengagementStats['tasks_completed'], 'bg-teal-50 text-teal-700'],
    ] as [$label, $count, $style])
    <div class="{{ $style }} border rounded-xl p-4">
        <div class="text-xs opacity-70">{{ $label }}</div>
        <div class="text-3xl font-bold mt-1">{{ number_format($count) }}</div>
    </div>
    @endforeach
</div>

<div class="grid xl:grid-cols-2 gap-5">
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Create Re-engagement Campaign</h2>
        <form method="post" action="{{ route('centers.reengagement.campaign') }}" class="space-y-3">
            @csrf
            <div>
                <label class="text-xs font-medium text-slate-700">Campaign name *</label>
                <input name="name" required placeholder="e.g. Day-21 Cold Lead Revival" class="mt-1 w-full border rounded-lg p-2 text-sm">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="text-xs font-medium text-slate-700">Trigger day *</label>
                    <select name="trigger_days" required class="mt-1 w-full border rounded-lg p-2 text-sm">
                        <option value="21">Day 21</option>
                        <option value="45">Day 45</option>
                    </select>
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Channel *</label>
                    <select name="channel" required class="mt-1 w-full border rounded-lg p-2 text-sm">
                        @if($canUseWhatsappReengagement)
                            <option value="whatsapp">WhatsApp</option>
                        @endif
                        <option value="manual" selected>Manual (task)</option>
                    </select>
                    @unless($canUseWhatsappReengagement)
                        <p class="text-xs text-amber-700 mt-1">WhatsApp re-engagement is an AUTOLEAD PRO feature. Manual follow-up tasks are available on your current package.</p>
                    @endunless
                </div>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">WhatsApp approved template name (WhatsApp channel only)</label>
                <input name="template_name" placeholder="e.g. reengagement_day45_v1" class="mt-1 w-full border rounded-lg p-2 text-sm">
                <p class="text-xs text-slate-400 mt-1">For WhatsApp campaigns, use a template already approved in Meta WhatsApp Manager. Manual campaigns do not need a template.</p>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Campaign instructions / internal notes</label>
                <textarea name="message_text" rows="3" placeholder="For manual tasks: call the lead and discuss their requirements..." class="mt-1 w-full border rounded-lg p-2 text-sm"></textarea>
            </div>
            <button class="w-full bg-purple-700 text-white rounded-lg py-2 font-medium text-sm">Create Campaign</button>
        </form>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Active Campaigns</h2>
        @forelse($reengagementCampaigns as $c)
        <div class="border rounded-lg p-3 mb-3">
            <div class="flex justify-between items-start">
                <div>
                    <div class="font-medium text-sm">{{ $c->name }}</div>
                    <div class="text-xs text-slate-500 mt-0.5">Day {{ $c->trigger_days }} · {{ ucfirst($c->channel) }}
                        @if($c->template_name) · Template: <span class="font-mono">{{ $c->template_name }}</span>@endif
                    </div>
                </div>
                <span class="text-xs px-2 py-0.5 rounded-full {{ $c->is_active ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700' }}">
                    {{ $c->is_active ? 'Active' : 'Paused' }}
                </span>
            </div>
        </div>
        @empty
        <p class="text-sm text-slate-500">No re-engagement campaigns yet.</p>
        @endforelse

        <div class="mt-4 bg-blue-50 border border-blue-200 rounded-xl p-4 text-xs text-blue-900">
            <strong>How it works:</strong><br>
            The scheduled worker checks eligible leads at Day 21 or Day 45. WhatsApp campaigns send only an approved template to leads with valid, timestamped opt-in and an existing opted-in conversation. Manual campaigns create pending follow-up tasks on the dashboard for the assigned team member or the owner/admin. Completing a task records its completion and notes. No Gemini personalization is currently performed by this workflow.
        </div>
    </div>
</div>

{{-- ══ REFERRALS ══════════════════════════════════════════════════════ --}}
@elseif($center === 'referrals')
<div class="grid xl:grid-cols-2 gap-5 mb-5">
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Create Reward Program</h2>
        <form method="post" action="{{ route('centers.referral.program') }}" class="space-y-3">
            @csrf
            <div>
                <label class="text-xs font-medium text-slate-700">Program name *</label>
                <input name="name" required placeholder="e.g. ₹5,000 Referral Reward" class="mt-1 w-full border rounded-lg p-2 text-sm">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="text-xs font-medium text-slate-700">Reward type</label>
                    <select name="reward_type" class="mt-1 w-full border rounded-lg p-2 text-sm">
                        <option value="fixed">Fixed amount (₹)</option>
                        <option value="percentage">Percentage (%)</option>
                        <option value="points">Points</option>
                    </select>
                </div>
                <div>
                    <label class="text-xs font-medium text-slate-700">Reward value</label>
                    <input name="reward_value" type="number" min="0" required placeholder="5000" class="mt-1 w-full border rounded-lg p-2 text-sm">
                </div>
            </div>
            <div class="flex items-center gap-2">
                <input type="checkbox" name="requires_approval" value="1" id="req_appr" checked class="rounded">
                <label for="req_appr" class="text-sm text-slate-700">Require manual approval before paying reward</label>
            </div>
            <button class="w-full bg-pink-700 text-white rounded-lg py-2 font-medium text-sm">Create Program</button>
        </form>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Generate Referral Link</h2>
        @if($programs->isEmpty())
        <p class="text-sm text-slate-500">Create a reward program first.</p>
        @else
        <form method="post" action="{{ route('centers.referral.link') }}" class="space-y-3">
            @csrf
            <div>
                <label class="text-xs font-medium text-slate-700">Reward program</label>
                <select name="program_id" required class="mt-1 w-full border rounded-lg p-2 text-sm">
                    @foreach($programs as $p)
                    <option value="{{ $p->id }}">{{ $p->name }} ({{ $p->reward_type === 'fixed' ? '₹'.number_format($p->reward_value) : $p->reward_value.'%' }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Referrer (existing lead, optional)</label>
                <select name="referrer_lead_id" class="mt-1 w-full border rounded-lg p-2 text-sm">
                    <option value="">No specific referrer</option>
                    @foreach($leads as $l)
                    <option value="{{ $l->id }}">{{ $l->name }} {{ $l->phone ? '· '.$l->phone : '' }}</option>
                    @endforeach
                </select>
            </div>
            <button class="w-full bg-pink-700 text-white rounded-lg py-2 font-medium text-sm">Generate Link</button>
        </form>
        @endif
        <div class="mt-4 text-xs text-slate-500 bg-slate-50 rounded-lg p-3">
            Referral links use the format <code>/r/CODE</code> and create a new lead automatically when submitted.
        </div>
    </div>
</div>

<div class="bg-white border rounded-xl p-5">
    <h2 class="font-semibold mb-4">Recent Referrals</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-slate-500 border-b">
                <tr><th class="pb-2">Code</th><th>Referrer</th><th>Referred</th><th>Reward</th><th>Status</th><th>Link</th></tr>
            </thead>
            <tbody>
                @forelse($referrals as $ref)
                <tr class="border-t">
                    <td class="py-2.5 font-mono text-sm font-bold">{{ $ref->referral_code }}</td>
                    <td>{{ $ref->referrer_lead_id ? 'Lead #'.$ref->referrer_lead_id : '—' }}</td>
                    <td>{{ $ref->referred_name ?? ($ref->referred_lead_id ? 'Lead #'.$ref->referred_lead_id : '—') }}</td>
                    <td>₹{{ number_format($ref->reward_amount) }}</td>
                    <td><span class="text-xs px-2 py-0.5 rounded-full {{ match($ref->status){'converted'=>'bg-green-100 text-green-800','pending'=>'bg-yellow-100 text-yellow-800',default=>'bg-slate-100 text-slate-700'} }}">{{ ucfirst($ref->status) }}</span></td>
                    <td class="text-xs"><a href="{{ url('/r/'.$ref->referral_code) }}" target="_blank" class="text-blue-700 underline">{{ url('/r/'.$ref->referral_code) }}</a></td>
                </tr>
                @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">No referrals yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- ══ REPORTS ════════════════════════════════════════════════════════ --}}
@elseif($center === 'reports')
<div class="grid xl:grid-cols-3 gap-5">
    <div class="xl:col-span-2 bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Bi-Weekly Performance Reports</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-slate-500 border-b">
                    <tr><th class="pb-2">Period</th><th>Generated</th><th>Emailed</th><th>Status</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse($reports as $rep)
                    <tr class="border-t">
                        <td class="py-3 font-medium">{{ $rep->period_start }} → {{ $rep->period_end }}</td>
                        <td class="text-xs text-slate-500">{{ \Carbon\Carbon::parse($rep->created_at)->format('d M, H:i') }}</td>
                        <td class="text-xs text-slate-500">{{ $rep->emailed_at ? \Carbon\Carbon::parse($rep->emailed_at)->format('d M') : '—' }}</td>
                        <td><span class="text-xs px-2 py-0.5 rounded-full bg-green-100 text-green-800">{{ ucfirst($rep->status) }}</span></td>
                        <td class="py-2">
                            <details class="relative">
                                <summary class="text-xs text-blue-700 cursor-pointer select-none">View report</summary>
                                <div class="absolute right-0 mt-1 w-96 bg-white border rounded-xl shadow-xl p-4 z-10 max-h-80 overflow-y-auto text-xs">
                                    @php $m = json_decode($rep->metrics ?? '{}', true) ?? []; @endphp
                                    <div class="font-semibold mb-2">Metrics</div>
                                    @foreach($m as $k => $v)
                                    <div class="flex justify-between border-b py-1"><span class="text-slate-600">{{ ucwords(str_replace('_',' ',$k)) }}</span><span class="font-medium">{{ $v }}</span></div>
                                    @endforeach
                                    <div class="font-semibold mt-3 mb-1">AI Analysis</div>
                                    <p class="text-slate-700 whitespace-pre-wrap">{{ $rep->recommendations }}</p>
                                </div>
                            </details>
                        </td>
                    </tr>
                    <tr class="border-b">
                        <td colspan="5" class="pb-3 pl-2">
                            <form method="post" action="{{ route('centers.report.email', $rep->id) }}" class="flex gap-2">
                                @csrf
                                <input type="email" name="email" required placeholder="Email this report to..." class="text-xs border rounded-lg px-3 py-1.5 w-64">
                                <button class="text-xs bg-slate-800 text-white px-3 py-1.5 rounded-lg">Send PDF email</button>
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="5" class="py-6 text-center text-slate-500">No reports yet. Generate your first one →</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Generate New Report</h2>
        <div class="mb-3 text-xs text-slate-600 bg-blue-50 border border-blue-200 rounded-lg p-3">
            Covers the last 14 days. Gemini AI will analyze your metrics and provide recommendations if the API key is configured.
        </div>
        <form method="post" action="{{ route('centers.report.generate') }}">
            @csrf
            <button class="w-full bg-slate-900 text-white rounded-lg py-3 font-medium">Generate Bi-weekly Report</button>
        </form>
        <div class="mt-5 text-xs text-slate-500">
            <strong>Report includes:</strong><br>
            Leads created · Qualified · Site visits · Bookings · AI calls · WhatsApp messages · Conversion rates · AI recommendations
        </div>
    </div>
</div>

{{-- ══ AGENTS ══════════════════════════════════════════════════════════ --}}
@elseif($center === 'agents')
<div class="grid xl:grid-cols-2 gap-5">
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Configure Automation Agents</h2>
        <form method="post" action="{{ route('centers.agent') }}" class="space-y-3">
            @csrf
            <div>
                <label class="text-xs font-medium text-slate-700">Agent *</label>
                <select name="agent_key" required class="mt-1 w-full border rounded-lg p-2 text-sm">
                    <option value="ai_initial_call">AI Initial Call Agent</option>
                    <option value="whatsapp_nurture">WhatsApp Nurture Agent</option>
                    <option value="lead_scorer">Lead Scoring Agent</option>
                    <option value="capi_sender">Meta CAPI Sender</option>
                    <option value="reengagement">Re-engagement Agent</option>
                    <option value="appointment_reminder">Appointment Reminder Agent</option>
                </select>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Display name</label>
                <input name="name" required placeholder="e.g. AI Initial Call Agent" class="mt-1 w-full border rounded-lg p-2 text-sm">
            </div>
            <div class="flex items-center gap-2">
                <input type="checkbox" name="is_enabled" value="1" id="agent_enabled" checked class="rounded">
                <label for="agent_enabled" class="text-sm text-slate-700">Agent enabled</label>
            </div>
            <div>
                <label class="text-xs font-medium text-slate-700">Daily execution limit</label>
                <input name="daily_limit" type="number" min="1" placeholder="Leave blank for unlimited" class="mt-1 w-full border rounded-lg p-2 text-sm">
            </div>
            <button class="w-full bg-slate-900 text-white rounded-lg py-2 font-medium text-sm">Save Agent Configuration</button>
        </form>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Agent Status</h2>
        @forelse($agents as $a)
        <div class="border rounded-lg p-3 mb-2.5 flex justify-between items-start">
            <div>
                <div class="font-medium text-sm">{{ $a->name }}</div>
                <div class="text-xs text-slate-500 mt-0.5 font-mono">{{ $a->agent_key }}</div>
                @if($a->daily_limit)
                <div class="text-xs text-slate-400 mt-0.5">Daily limit: {{ number_format($a->daily_limit) }}</div>
                @endif
            </div>
            <span class="text-xs px-2 py-0.5 rounded-full {{ $a->is_enabled ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-700' }}">
                {{ $a->is_enabled ? 'Enabled' : 'Disabled' }}
            </span>
        </div>
        @empty
        <p class="text-sm text-slate-500">No agents configured yet.</p>
        @endforelse

        <div class="mt-5 bg-amber-50 border border-amber-200 rounded-xl p-4 text-xs text-amber-900">
            <strong>Emergency stop:</strong> To disable all automation immediately, set each agent to disabled above, or run <code class="font-mono bg-white px-1 rounded">php artisan down</code> from SSH.
        </div>
    </div>
</div>

@endif

@endsection
