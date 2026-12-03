@extends('layouts.app')
@section('title', 'Analytics')
@section('heading', 'Analytics & Conversion Reports')
@section('content')

{{-- Date filter --}}
<div class="flex flex-wrap justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold">Analytics & Conversion Reports</h1>
        <p class="text-sm text-slate-500">{{ $from->format('d M Y') }} — {{ $to->format('d M Y') }}</p>
    </div>
    <form class="flex gap-2 items-center flex-wrap">
        <input type="date" name="from" value="{{ $from->toDateString() }}" class="border rounded-lg p-2 text-sm">
        <input type="date" name="to"   value="{{ $to->toDateString() }}"   class="border rounded-lg p-2 text-sm">
        <button class="bg-slate-900 text-white rounded-lg px-4 py-2 text-sm">Apply</button>
        <a href="{{ route('analytics') }}" class="text-sm text-slate-500 underline">Reset</a>
    </form>
</div>

{{-- ── TOP KPI ROW ─────────────────────────────────────── --}}
<div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-3 mb-6">
    @foreach([
        ['Total Leads',         $leadCount,          'text-blue-700',   null],
        ['Qualified',           $qualified,          'text-green-700',  $qualRate.'%'],
        ['Site Visits',         $visitScheduled,     'text-yellow-700', null],
        ['Booked',              $booked,             'text-emerald-700','₹'.number_format($bookedValue,0)],
        ['Calls Placed',        $callCount,          'text-slate-700',  $connRate.'% connected'],
        ['Overall Conversion',  $overallConversion.'%','text-purple-700',null],
    ] as [$label, $value, $color, $sub])
    <div class="bg-white border rounded-xl p-4">
        <div class="text-xs text-slate-500 mb-1">{{ $label }}</div>
        <div class="text-2xl font-bold {{ $color }}">{{ is_numeric($value) ? number_format((float)$value,0,'.','') : $value }}</div>
        @if($sub)<div class="text-xs text-slate-400 mt-0.5">{{ $sub }}</div>@endif
    </div>
    @endforeach
</div>

<div class="grid xl:grid-cols-2 gap-5 mb-5">
    {{-- Lead Funnel Chart --}}
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Lead Status Funnel</h2>
        <canvas id="funnelChart" height="180"></canvas>
        <div class="mt-4 space-y-2">
            @foreach($statusFunnel as $item)
            @php $pct = $leadCount ? min(100, round($item['value'] / $leadCount * 100)) : 0; @endphp
            <div>
                <div class="flex justify-between text-xs mb-0.5">
                    <span class="text-slate-600">{{ $item['label'] }}</span>
                    <span class="font-medium">{{ number_format($item['value']) }} <span class="text-slate-400">({{ $pct }}%)</span></span>
                </div>
                <div class="h-2 bg-slate-100 rounded-full">
                    <div class="h-2 rounded-full" style="width:{{ $pct }}%;background:{{ $item['color'] }}"></div>
                </div>
            </div>
            @endforeach
        </div>
    </div>

    {{-- Daily Lead Trend --}}
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Daily Lead Volume</h2>
        <canvas id="leadTrendChart" height="200"></canvas>
    </div>
</div>

{{-- ── AI CALL SECTION ─────────────────────────────────── --}}
<div class="bg-white border rounded-xl p-5 mb-5">
    <h2 class="font-semibold mb-4">AI Initial Call Performance</h2>
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-5">
        @foreach([
            ['Initiated',    $aiInitiated, 'bg-blue-50 text-blue-800'],
            ['Completed',    $aiCompleted, 'bg-green-50 text-green-800'],
            ['No Answer',    $aiNoAnswer,  'bg-slate-50 text-slate-700'],
            ['Failed/Unknown', $aiFailed, 'bg-red-50 text-red-700'],
            ['Ineligible',   $aiIneligible,'bg-orange-50 text-orange-700'],
            ['Pending',      $aiPending,   'bg-yellow-50 text-yellow-800'],
        ] as [$label, $count, $style])
        <div class="rounded-lg {{ $style }} p-3">
            <div class="text-xs opacity-70 mb-1">{{ $label }}</div>
            <div class="text-xl font-bold">{{ number_format($count) }}</div>
        </div>
        @endforeach
    </div>
    <div class="grid xl:grid-cols-2 gap-5">
        <canvas id="aiCallChart" height="140"></canvas>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-slate-500 border-b">
                    <tr><th class="pb-2">Date</th><th>Total Calls</th><th>AI Calls</th><th>Completed</th><th>Rate</th></tr>
                </thead>
                <tbody>
                    @forelse($daily as $day)
                    <tr class="border-t">
                        <td class="py-2">{{ $day->day }}</td>
                        <td>{{ $day->total }}</td>
                        <td>{{ $day->ai_calls }}</td>
                        <td>{{ $day->completed }}</td>
                        <td>{{ $day->total ? number_format($day->completed / $day->total * 100, 1) : 0 }}%</td>
                    </tr>
                    @empty
                    <tr><td colspan="5" class="py-4 text-center text-slate-500">No calls in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- ── CONVERSION RATES ────────────────────────────────── --}}
<div class="grid sm:grid-cols-2 xl:grid-cols-4 gap-3 mb-5">
    @foreach([
        ['Lead → Qualified',      $qualRate,    'Qualification rate'],
        ['Qualified → Site Visit',$visitRate,   'Visit scheduling rate'],
        ['Scheduled → Completed', $showRate,    'Site visit show-up rate'],
        ['Visit → Booked',        $bookingRate, 'Booking conversion rate'],
    ] as [$label, $rate, $sub])
    <div class="bg-white border rounded-xl p-4">
        <div class="text-xs text-slate-500">{{ $sub }}</div>
        <div class="text-3xl font-bold text-blue-700 my-1">{{ $rate }}%</div>
        <div class="text-xs text-slate-500">{{ $label }}</div>
        <div class="mt-2 h-1.5 bg-slate-100 rounded-full">
            <div class="h-1.5 bg-blue-600 rounded-full" style="width:{{ min(100,$rate) }}%"></div>
        </div>
    </div>
    @endforeach
</div>

{{-- ── WHATSAPP + APPOINTMENTS ─────────────────────────── --}}
<div class="grid xl:grid-cols-2 gap-5 mb-5">
    {{-- WhatsApp --}}
    <div class="bg-white border rounded-xl p-5">
        <div class="flex justify-between items-center mb-4">
            <h2 class="font-semibold">WhatsApp Performance</h2>
            <a href="{{ route('whatsapp.index') }}" class="text-sm text-blue-700">Open inbox →</a>
        </div>
        <div class="grid grid-cols-3 gap-3">
            @foreach([
                ['Conversations',  $waConversations],
                ['Inbound',        $waInbound],
                ['Outbound',       $waOutbound],
                ['Delivered',      $waDelivered],
                ['Read',           $waRead],
                ['AI-enabled',     $waAiConversations],
            ] as [$label, $value])
            <div class="bg-slate-50 rounded-lg p-3">
                <div class="text-xs text-slate-500">{{ $label }}</div>
                <div class="text-xl font-bold mt-0.5">{{ number_format($value) }}</div>
            </div>
            @endforeach
        </div>
    </div>

    {{-- Appointments --}}
    <div class="bg-white border rounded-xl p-5">
        <div class="flex justify-between items-center mb-4">
            <h2 class="font-semibold">Appointment Center</h2>
            <a href="{{ route('centers.index', ['center' => 'appointments']) }}" class="text-sm text-blue-700">Manage →</a>
        </div>
        <div class="grid grid-cols-2 gap-3 mb-4">
            @foreach([
                ['Scheduled',   $apptScheduled, 'text-blue-700'],
                ['Completed',   $apptCompleted, 'text-green-700'],
                ['No-Shows',    $apptNoShow,    'text-red-600'],
                ['Cancelled',   $apptCancelled, 'text-slate-500'],
            ] as [$label, $count, $color])
            <div class="bg-slate-50 rounded-lg p-3">
                <div class="text-xs text-slate-500">{{ $label }}</div>
                <div class="text-xl font-bold {{ $color }} mt-0.5">{{ number_format($count) }}</div>
            </div>
            @endforeach
        </div>
        @if($apptScheduled > 0)
        <div class="text-sm text-slate-600">
            Show-up rate: <strong>{{ $apptScheduled ? round(($apptCompleted / $apptScheduled) * 100, 1) : 0 }}%</strong>
            &nbsp;·&nbsp; No-show rate: <strong>{{ $apptScheduled ? round(($apptNoShow / $apptScheduled) * 100, 1) : 0 }}%</strong>
        </div>
        @endif
    </div>
</div>

{{-- ── LEAD SOURCES + SCORE DISTRIBUTION ──────────────── --}}
<div class="grid xl:grid-cols-2 gap-5 mb-5">
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Lead Sources</h2>
        <canvas id="sourceChart" height="180"></canvas>
    </div>

    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Lead Score Distribution</h2>
        @if($scoreDistribution)
        @php
            $hot  = $scoreDistribution->hot  ?? 0;
            $warm = $scoreDistribution->warm ?? 0;
            $cold = $scoreDistribution->cold ?? 0;
            $junk = $scoreDistribution->junk ?? 0;
            $total = max(1, $hot + $warm + $cold + $junk);
        @endphp
        <canvas id="scoreChart" height="180"></canvas>
        <div class="mt-4 grid grid-cols-4 gap-2 text-center text-xs">
            @foreach([['HOT 75+', $hot, 'text-green-700'],['WARM 50–74', $warm, 'text-yellow-700'],['COLD 25–49', $cold, 'text-orange-600'],['JUNK <25', $junk, 'text-slate-500']] as [$label, $count, $color])
            <div>
                <div class="font-bold {{ $color }}">{{ $count }}</div>
                <div class="text-slate-400">{{ $label }}</div>
            </div>
            @endforeach
        </div>
        @endif
    </div>
</div>

{{-- ── TEAM PERFORMANCE ────────────────────────────────── --}}
@if($teamPerformance->count())
<div class="bg-white border rounded-xl p-5 mb-5">
    <h2 class="font-semibold mb-4">Team Performance</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-slate-500 border-b">
                <tr>
                    <th class="pb-2">Agent</th>
                    <th>Leads Assigned</th>
                    <th>Qualified</th>
                    <th>Booked</th>
                    <th>Conv. Rate</th>
                </tr>
            </thead>
            <tbody>
                @foreach($teamPerformance as $member)
                <tr class="border-t">
                    <td class="py-2 font-medium">{{ $member->assignee?->name ?? 'Unknown' }}</td>
                    <td>{{ $member->total_leads }}</td>
                    <td>{{ $member->qualified }}</td>
                    <td>{{ $member->booked }}</td>
                    <td>{{ $member->total_leads ? round($member->booked / $member->total_leads * 100, 1) : 0 }}%</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

{{-- ── CAMPAIGNS ────────────────────────────────────────── --}}
<div class="bg-white border rounded-xl p-5">
    <h2 class="font-semibold mb-4">Campaign Performance</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-left text-slate-500 border-b">
                <tr>
                    <th class="pb-2">Campaign</th>
                    <th>Status</th>
                    <th>Leads</th>
                    <th>Calls</th>
                    <th>Completed</th>
                    <th>Appointments</th>
                    <th>Rate</th>
                </tr>
            </thead>
            <tbody>
                @forelse($campaigns as $c)
                <tr class="border-t">
                    <td class="py-2 font-medium">
                        <a href="{{ route('campaigns.show', $c) }}" class="text-blue-700">{{ $c->name }}</a>
                    </td>
                    <td><span class="text-xs px-2 py-0.5 rounded-full {{ $c->status === 'active' ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-700' }}">{{ ucfirst($c->status) }}</span></td>
                    <td>{{ $c->campaign_leads_count }}</td>
                    <td>{{ $c->calls_started_count }}</td>
                    <td>{{ $c->completed_calls_count }}</td>
                    <td>{{ $c->appointment_count }}</td>
                    <td>{{ $c->campaign_leads_count ? round($c->appointment_count / $c->campaign_leads_count * 100, 1) : 0 }}%</td>
                </tr>
                @empty
                <tr><td colspan="7" class="py-4 text-center text-slate-500">No campaigns yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function () {
    // ── Lead Funnel ─────────────────────────────────────────────
    const funnelData = @json($statusFunnel);
    new Chart(document.getElementById('funnelChart'), {
        type: 'bar',
        data: {
            labels: funnelData.map(d => d.label),
            datasets: [{ data: funnelData.map(d => d.value), backgroundColor: funnelData.map(d => d.color), borderRadius: 4 }]
        },
        options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });

    // ── Daily Lead Trend ─────────────────────────────────────────
    const dailyLeads = @json($dailyLeads->pluck('total', 'day'));
    const ldLabels = [], ldValues = [];
    const days = {{ $from->diffInDays($to) + 1 }};
    for (let i = 0; i < Math.min(days, 60); i++) {
        const d = new Date('{{ $from->toDateString() }}');
        d.setDate(d.getDate() + i);
        const k = d.toISOString().slice(0, 10);
        ldLabels.push(d.toLocaleDateString('en-IN', { month: 'short', day: 'numeric' }));
        ldValues.push(dailyLeads[k] ?? 0);
    }
    new Chart(document.getElementById('leadTrendChart'), {
        type: 'line',
        data: {
            labels: ldLabels,
            datasets: [{ label: 'Leads', data: ldValues, borderColor: '#3b82f6', backgroundColor: 'rgba(59,130,246,0.1)', fill: true, tension: 0.3 }]
        },
        options: { responsive: true, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
    });

    // ── AI Call Doughnut ─────────────────────────────────────────
    new Chart(document.getElementById('aiCallChart'), {
        type: 'doughnut',
        data: {
            labels: ['Completed', 'No Answer', 'Failed', 'Pending', 'Initiated'],
            datasets: [{ data: [{{ $aiCompleted }}, {{ $aiNoAnswer }}, {{ $aiFailed }}, {{ $aiPending }}, {{ $aiInitiated }}], backgroundColor: ['#10b981','#94a3b8','#ef4444','#3b82f6','#f59e0b'] }]
        },
        options: { responsive: true, plugins: { legend: { position: 'right' } } }
    });

    // ── Lead Sources ─────────────────────────────────────────────
    const srcData = @json($sources);
    new Chart(document.getElementById('sourceChart'), {
        type: 'pie',
        data: {
            labels: srcData.map(d => d.source?.replace(/_/g,' ') ?? 'Unknown'),
            datasets: [{ data: srcData.map(d => d.total), backgroundColor: ['#3b82f6','#10b981','#f59e0b','#8b5cf6','#ef4444','#06b6d4'] }]
        },
        options: { responsive: true, plugins: { legend: { position: 'right' } } }
    });

    @if($scoreDistribution)
    // ── Score Distribution ───────────────────────────────────────
    new Chart(document.getElementById('scoreChart'), {
        type: 'doughnut',
        data: {
            labels: ['HOT (75+)', 'WARM (50–74)', 'COLD (25–49)', 'JUNK (<25)'],
            datasets: [{ data: [{{ $scoreDistribution->hot ?? 0 }}, {{ $scoreDistribution->warm ?? 0 }}, {{ $scoreDistribution->cold ?? 0 }}, {{ $scoreDistribution->junk ?? 0 }}], backgroundColor: ['#10b981','#f59e0b','#f97316','#94a3b8'] }]
        },
        options: { responsive: true, plugins: { legend: { position: 'right' } } }
    });
    @endif
})();
</script>
@endpush

@endsection
