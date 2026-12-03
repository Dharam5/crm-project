@extends('layouts.app')
@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('content')

<div class="flex flex-wrap justify-between items-center mb-6 gap-3">
    <div>
        <h1 class="text-2xl font-bold">Good day, {{ auth()->user()->name }}</h1>
        <p class="text-slate-500 text-sm">{{ now()->format('l, d M Y') }} · {{ auth()->user()->organization?->name ?? 'Workspace' }}</p>
    </div>
    <a href="{{ route('leads.create') }}" class="bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">+ Add lead</a>
</div>

{{-- Lead Funnel Stats --}}
<div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-3 mb-5">
    @foreach([
        ['New Leads',          $newLeads,    'bg-blue-50',   'text-blue-700',   route('leads.index',['lead_status'=>'new_lead'])],
        ['Qualified',          $qualified,   'bg-green-50',  'text-green-700',  route('leads.index',['lead_status'=>'qualified'])],
        ['Visit Scheduled',    $siteVisits,  'bg-yellow-50', 'text-yellow-700', route('leads.index',['lead_status'=>'site_visit_scheduled'])],
        ['Booked',             $booked,      'bg-emerald-50','text-emerald-700',route('leads.index',['lead_status'=>'booked'])],
        ['Total Leads',        $leadCount,   'bg-slate-50',  'text-slate-700',  route('leads.index')],
        ['Active Campaigns',   $activeCampaigns, 'bg-purple-50','text-purple-700', route('campaigns.index')],
    ] as [$label, $value, $bg, $color, $link])
    <a href="{{ $link }}" class="{{ $bg }} border rounded-xl p-4 hover:shadow-sm transition">
        <div class="text-xs text-slate-500 mb-1">{{ $label }}</div>
        <div class="text-2xl font-bold {{ $color }}">{{ number_format($value) }}</div>
    </a>
    @endforeach
</div>

<div class="grid xl:grid-cols-3 gap-5 mb-5">
    {{-- 7-Day Lead Trend Chart --}}
    <div class="xl:col-span-2 bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-4">Lead trend — last 7 days</h2>
        <canvas id="leadTrendChart" height="90"></canvas>
    </div>

    {{-- AI Call Status --}}
    <div class="bg-white border rounded-xl p-5">
        <h2 class="font-semibold mb-3">AI Initial Call Status</h2>
        <div class="space-y-2">
            @foreach([
                ['Pending call',   $aiPending,   'bg-blue-500'],
                ['Initiated',      $aiInitiated, 'bg-yellow-500'],
                ['Completed',      $aiCompleted, 'bg-green-500'],
            ] as [$label, $count, $color])
            <div>
                <div class="flex justify-between text-sm mb-1">
                    <span class="text-slate-600">{{ $label }}</span>
                    <span class="font-semibold">{{ number_format($count) }}</span>
                </div>
                @php $total = max(1, $aiPending + $aiInitiated + $aiCompleted); @endphp
                <div class="h-2 bg-slate-100 rounded-full">
                    <div class="h-2 {{ $color }} rounded-full" style="width: {{ min(100, round($count / $total * 100)) }}%"></div>
                </div>
            </div>
            @endforeach
        </div>
        <div class="mt-4 pt-3 border-t grid grid-cols-2 gap-2 text-sm">
            <div class="bg-slate-50 rounded p-2">
                <div class="text-xs text-slate-500">Calls today</div>
                <div class="font-bold text-lg">{{ $callsToday }}</div>
            </div>
            <div class="bg-slate-50 rounded p-2">
                <div class="text-xs text-slate-500">Connected today</div>
                <div class="font-bold text-lg">{{ $connectedToday }}</div>
            </div>
        </div>
        @if(isset($appointmentsToday))
        <div class="mt-2 bg-yellow-50 rounded p-2 text-sm">
            <div class="text-xs text-slate-500">Appointments today</div>
            <div class="font-bold text-lg text-yellow-700">{{ $appointmentsToday }}</div>
        </div>
        @endif
    </div>
</div>


<div class="mb-6">
    <div class="mb-3">
        <h2 class="text-lg font-semibold">Priority follow-ups: Site visits, bookings and WhatsApp</h2>
        <p class="text-xs text-slate-500">Operational reminders grouped by due date. WhatsApp actions are automatic and informational here.</p>
    </div>

    <div class="grid md:grid-cols-3 gap-4">
        @foreach([
            ['title' => 'Today & overdue', 'appointments' => $appointmentTasksToday, 'bookings' => $bookingTasksToday, 'whatsapp' => $whatsappTasksToday],
            ['title' => 'Tomorrow', 'appointments' => $appointmentTasksTomorrow, 'bookings' => $bookingTasksTomorrow, 'whatsapp' => $whatsappTasksTomorrow],
            ['title' => 'Upcoming', 'appointments' => $appointmentTasksUpcoming, 'bookings' => $bookingTasksUpcoming, 'whatsapp' => $whatsappTasksUpcoming],
        ] as $group)
        <div class="bg-white border rounded-xl p-4">
            <h3 class="font-semibold mb-4">{{ $group['title'] }}</h3>

            <div class="mb-4">
                <h4 class="text-sm font-semibold text-slate-700 mb-2">1. Site visits & missed-visit recovery</h4>
                @forelse($group['appointments'] as $task)
                    <div class="border rounded-lg p-3 mb-2">
                        <a href="{{ route('leads.show', $task->lead_id) }}" class="font-medium text-blue-700 hover:underline">
                            {{ $task->lead_name ?: 'Unnamed lead' }}
                        </a>
                        <div class="text-xs text-slate-500 mt-1">{{ $task->lead_phone }}</div>
                        <div class="text-xs mt-2">
                            @if($task->status === 'no_show')
                                <span class="font-semibold text-red-700">Missed visit — recovery needed</span>
                            @else
                                <span class="font-semibold text-blue-700">{{ ucfirst($task->status) }} site visit</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-600 mt-1">
                            {{ \Illuminate\Support\Carbon::parse($task->starts_at)->format('d M Y, h:i A') }}
                        </div>
                        @if($task->location)
                            <div class="text-xs text-slate-500 mt-1">Location: {{ $task->location }}</div>
                        @endif
                        <div class="text-xs text-slate-500 mt-1">Assigned: {{ $task->assignee_name ?: 'Unassigned' }}</div>
                    </div>
                @empty
                    @if(!($group['title'] === 'Today & overdue' && $siteVisitLeadsMissingAppointment->isNotEmpty()))
                        <p class="text-xs text-slate-500 mb-2">No site visits or recovery items.</p>
                    @endif
                @endforelse
                @if($loop->first)
                    @forelse($siteVisitLeadsMissingAppointment as $task)
                        <div class="border border-amber-300 bg-amber-50 rounded-lg p-3 mb-2">
                            <a href="{{ route('leads.show', $task->id) }}" class="font-medium text-blue-700 hover:underline">
                                {{ $task->name ?: 'Unnamed lead' }}
                            </a>
                            <div class="text-xs text-slate-500 mt-1">{{ $task->phone }}</div>
                            <div class="text-xs font-semibold text-amber-800 mt-2">
                                Visit scheduled — appointment details not recorded
                            </div>
                            <div class="text-xs text-slate-600 mt-1">
                                Record the actual visit date, time and location in the appointment workflow.
                            </div>
                            <div class="text-xs text-slate-500 mt-1">
                                Assigned: {{ $task->assignee_name ?: 'Unassigned' }}
                            </div>
                        </div>
                    @empty
                    @endforelse
                @endif
            </div>

            <div class="border-t pt-3 mb-4">
                <h4 class="text-sm font-semibold text-slate-700 mb-2">2. Booking follow-ups</h4>
                @forelse($group['bookings'] as $task)
                    <div class="border rounded-lg p-3 mb-2">
                        <a href="{{ route('leads.show', $task->id) }}" class="font-medium text-blue-700 hover:underline">
                            {{ $task->name ?: 'Unnamed lead' }}
                        </a>
                        <div class="text-xs text-slate-500 mt-1">{{ $task->phone }}</div>
                        <div class="text-xs text-slate-600 mt-2">
                            Due: {{ \Illuminate\Support\Carbon::parse($task->next_follow_up_at)->format('d M Y, h:i A') }}
                        </div>
                        <div class="text-xs text-slate-500 mt-1">Assigned: {{ $task->assignee_name ?: 'Unassigned' }}</div>
                    </div>
                @empty
                    <p class="text-xs text-slate-500 mb-2">No booking follow-ups scheduled.</p>
                @endforelse
            </div>

            <div class="border-t pt-3">
                <h4 class="text-sm font-semibold text-slate-700 mb-2">3. Scheduled WhatsApp actions</h4>
                @forelse($group['whatsapp'] as $task)
                    <div class="border rounded-lg p-3 mb-2">
                        <a href="{{ route('leads.show', $task->lead_id) }}" class="font-medium text-blue-700 hover:underline">
                            {{ $task->lead_name ?: 'Unnamed lead' }}
                        </a>
                        <div class="text-xs text-slate-500 mt-1">{{ $task->lead_phone }}</div>
                        <div class="text-xs text-slate-600 mt-2">{{ $task->journey_name }} · Step {{ $task->step_number }}</div>
                        @if($task->template_name)
                            <div class="text-xs text-slate-500 mt-1">Template: {{ $task->template_name }}</div>
                        @endif
                        <div class="text-xs text-slate-600 mt-1">
                            Scheduled: {{ \Illuminate\Support\Carbon::parse($task->scheduled_at)->format('d M Y, h:i A') }}
                        </div>
                        <div class="text-xs text-slate-500 mt-1">Assigned: {{ $task->assignee_name ?: 'Unassigned' }}</div>
                        <div class="text-xs text-blue-700 mt-2">Automatic action — no manual send needed.</div>
                    </div>
                @empty
                    <p class="text-xs text-slate-500 mb-2">No scheduled WhatsApp actions.</p>
                @endforelse
            </div>
        </div>
        @endforeach
    </div>
</div>

<div class="mb-5">
    <div class="flex flex-wrap justify-between items-center mb-3 gap-2">
        <h2 class="text-lg font-semibold">Re-engagement follow-up tasks</h2>
        <span class="text-xs text-slate-500">Pending manual follow-ups</span>
    </div>
    <div class="grid md:grid-cols-3 gap-4">
        @foreach([
            ['title' => 'Today & overdue', 'tasks' => $todayTasks, 'empty' => 'No tasks due today.'],
            ['title' => 'Tomorrow', 'tasks' => $tomorrowTasks, 'empty' => 'No tasks due tomorrow.'],
            ['title' => 'Upcoming', 'tasks' => $upcomingTasks, 'empty' => 'No upcoming tasks.'],
        ] as $group)
        <div class="bg-white border rounded-xl p-4">
            <h3 class="font-semibold mb-3">{{ $group['title'] }}</h3>
            @forelse($group['tasks'] as $task)
                <div class="border rounded-lg p-3 mb-3 last:mb-0">
                    <a href="{{ route('leads.show', $task->lead_id) }}" class="font-medium text-blue-700 hover:underline">
                        {{ $task->lead_name ?: 'Unnamed lead' }}
                    </a>
                    <div class="text-xs text-slate-500 mt-1">{{ $task->lead_phone }}</div>
                    <div class="text-xs text-slate-600 mt-2">{{ $task->campaign_name }} · Day {{ $task->trigger_day }}</div>
                    @if($task->campaign_instructions)
                        <p class="text-xs text-slate-600 mt-2">Instructions: {{ $task->campaign_instructions }}</p>
                    @endif
                    <div class="text-xs text-slate-600 mt-1">
                        Assigned: {{ $task->assignee_name ?: 'Unassigned' }}
                    </div>
                    <div class="text-xs text-slate-600 mt-1">
                        Due: {{ \Illuminate\Support\Carbon::parse($task->task_due_at)->format('d M Y, h:i A') }}
                    </div>
                    @if($task->task_notes)
                        <p class="text-xs text-slate-500 mt-2">{{ $task->task_notes }}</p>
                    @endif
                    <form method="POST" action="{{ route('reengagement-tasks.complete', $task->id) }}" class="mt-3">
                        @csrf
                        <input type="text" name="task_notes" maxlength="2000" placeholder="Completion notes (optional)" class="w-full border rounded px-2 py-2 text-xs mb-2">
                        <button type="submit" class="bg-green-600 hover:bg-green-700 text-white text-xs font-medium rounded px-3 py-2">
                            Mark completed
                        </button>
                    </form>
                </div>
            @empty
                <p class="text-sm text-slate-500">{{ $group['empty'] }}</p>
            @endforelse
        </div>
        @endforeach
    </div>
</div>

<div class="grid xl:grid-cols-3 gap-5">
    {{-- Recent Leads --}}
    <div class="xl:col-span-2 bg-white border rounded-xl p-5">
        <div class="flex justify-between items-center mb-4">
            <h2 class="font-semibold">Recent leads</h2>
            <a href="{{ route('leads.index') }}" class="text-blue-700 text-sm">View all →</a>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-left text-slate-500 border-b">
                    <tr>
                        <th class="pb-2">Name</th>
                        <th>Status</th>
                        <th>Score</th>
                        <th>Source</th>
                        <th>AI Call</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentLeads as $lead)
                    <tr class="border-b last:border-0">
                        <td class="py-3">
                            <a class="font-medium text-blue-700" href="{{ route('leads.show', $lead) }}">{{ $lead->name }}</a>
                            <div class="text-xs text-slate-400">{{ $lead->phone }}</div>
                        </td>
                        <td>
                            @php $statuses = ['new_lead'=>['New Lead','bg-blue-100 text-blue-800'],'qualified'=>['Qualified','bg-green-100 text-green-800'],'not_qualified'=>['Not Qualified','bg-red-100 text-red-800'],'site_visit_scheduled'=>['Visit Sched.','bg-yellow-100 text-yellow-800'],'site_visit_completed'=>['Visit Done','bg-purple-100 text-purple-800'],'booked'=>['Booked','bg-emerald-100 text-emerald-800']]; $s = $statuses[$lead->lead_status ?? 'new_lead'] ?? ['New Lead','bg-slate-100 text-slate-700']; @endphp
                            <span class="text-xs px-2 py-0.5 rounded-full {{ $s[1] }}">{{ $s[0] }}</span>
                        </td>
                        <td>
                            @php $score = $lead->score ?? 0; $scoreColor = $score >= 75 ? 'text-green-600' : ($score >= 50 ? 'text-yellow-600' : ($score >= 25 ? 'text-orange-500' : 'text-slate-400')); @endphp
                            <span class="font-semibold {{ $scoreColor }}">{{ $score }}</span>
                        </td>
                        <td class="text-slate-500 capitalize">{{ str_replace('_', ' ', $lead->source) }}</td>
                        <td>
                            @php $cs = $lead->ai_initial_call_status ?? 'pending'; $callColors = ['pending'=>'text-blue-500','initiated'=>'text-yellow-600','completed'=>'text-green-600','no-answer'=>'text-slate-500','failed'=>'text-red-500','ineligible'=>'text-slate-400','not_applicable'=>'text-slate-300']; @endphp
                            <span class="text-xs {{ $callColors[$cs] ?? 'text-slate-500' }}">{{ ucfirst(str_replace(['-','_'],' ',$cs)) }}</span>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="5" class="py-6 text-center text-slate-500">No leads yet. <a href="{{ route('leads.create') }}" class="text-blue-700">Add the first lead →</a></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Lead Sources + Quick links --}}
    <div class="space-y-5">
        <div class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">Lead sources</h2>
            @forelse($leadSources as $src)
            <div class="flex justify-between items-center py-1.5 border-b last:border-0 text-sm">
                <span class="capitalize text-slate-600">{{ str_replace('_', ' ', $src->source ?: 'Unknown') }}</span>
                <span class="font-semibold">{{ $src->total }}</span>
            </div>
            @empty
            <p class="text-sm text-slate-500">No data yet.</p>
            @endforelse
        </div>

        <div class="bg-white border rounded-xl p-5">
            <h2 class="font-semibold mb-3">Quick actions</h2>
            <div class="space-y-2 text-sm">
                <a href="{{ route('leads.create') }}" class="flex items-center gap-2 p-2 rounded hover:bg-slate-50">
                    <span class="text-blue-600 font-bold">+</span> Add new lead
                </a>
                <a href="{{ route('centers.index', ['center' => 'appointments']) }}" class="flex items-center gap-2 p-2 rounded hover:bg-slate-50">
                    <span class="text-yellow-600">📅</span> Schedule site visit
                </a>
                <a href="{{ route('analytics') }}" class="flex items-center gap-2 p-2 rounded hover:bg-slate-50">
                    <span class="text-purple-600">📊</span> View full analytics
                </a>
                <a href="{{ route('centers.index', ['center' => 'reports']) }}" class="flex items-center gap-2 p-2 rounded hover:bg-slate-50">
                    <span class="text-green-600">📋</span> Generate report
                </a>
                <a href="{{ route('settings') }}" class="flex items-center gap-2 p-2 rounded hover:bg-slate-50">
                    <span class="text-slate-500">⚙️</span> Configure integrations
                </a>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function() {
    const trend = @json($leadTrend);
    const labels = [], values = [];

    // Build last 7 days labels even if no data
    for (let i = 6; i >= 0; i--) {
        const d = new Date();
        d.setDate(d.getDate() - i);
        const key = d.toISOString().slice(0, 10);
        labels.push(d.toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric' }));
        values.push(trend[key] ?? 0);
    }

    new Chart(document.getElementById('leadTrendChart'), {
        type: 'bar',
        data: {
            labels,
            datasets: [{
                label: 'Leads',
                data: values,
                backgroundColor: 'rgba(59,130,246,0.7)',
                borderRadius: 4,
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } }
        }
    });
})();
</script>
@endpush

@endsection
