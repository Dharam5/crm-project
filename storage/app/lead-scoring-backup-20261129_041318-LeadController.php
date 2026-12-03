<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\User;
use App\Models\LeadStatusHistory;
use App\Services\DograhService;
use App\Services\MetaCapiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    const STATUS_STAGE_MAP = [
        'new_lead'               => 'new',
        'qualified'              => 'qualified',
        'not_qualified'          => 'lost',
        'site_visit_scheduled'   => 'appointment',
        'site_visit_completed'   => 'proposal',
        'booked'                 => 'won',
    ];

    const STATUS_LABELS = [
        'new_lead'               => 'New Lead',
        'qualified'              => 'Qualified',
        'not_qualified'          => 'Not Qualified',
        'site_visit_scheduled'   => 'Site Visit Scheduled',
        'site_visit_completed'   => 'Site Visit Completed',
        'booked'                 => 'Booked',
    ];

    public function index(Request $request)
    {
        $org = $request->user()->org_id;
        $q   = Lead::where('org_id', $org)
            ->with('assignee')
            ->addSelect([
                'active_site_visit_at' => DB::table('appointments')
                    ->select('starts_at')
                    ->whereColumn('appointments.lead_id', 'leads.id')
                    ->whereColumn('appointments.org_id', 'leads.org_id')
                    ->whereIn('status', ['scheduled', 'confirmed', 'completed'])
                    ->orderByDesc('starts_at')
                    ->limit(1),
            ])
            ->latest();

        if ($request->filled('search')) {
            $s = $request->search;
            $q->where(fn ($x) => $x
                ->where('name',  'like', "%{$s}%")
                ->orWhere('phone', 'like', "%{$s}%")
                ->orWhere('email', 'like', "%{$s}%")
            );
        }
        if ($request->filled('lead_status')) $q->where('lead_status', $request->lead_status);
        if ($request->filled('source'))      $q->where('source', $request->source);
        if ($request->filled('assigned_to')) $q->where('assigned_to', $request->assigned_to);
        if ($request->filled('score_min'))   $q->where('score', '>=', (int) $request->score_min);

        $leads       = $q->paginate(50)->withQueryString();
        $teamMembers = User::where('org_id', $org)->orderBy('name')->get(['id', 'name']);

        return view('leads.index', compact('leads', 'teamMembers'));
    }

    public function create()
    {
        $teamMembers = User::where('org_id', auth()->user()->org_id)->orderBy('name')->get(['id', 'name']);
        return view('leads.create', compact('teamMembers'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name'           => 'required|string|max:160',
            'email'          => 'nullable|email|max:160',
            'phone'          => 'nullable|string|max:40',
            'location_city'  => 'nullable|string|max:100',
            'location_state' => 'nullable|string|max:100',
            'source'         => ['required', Rule::in(['manual', 'meta_lead', 'pixel', 'inbound', 'form', 'referral'])],
            'assigned_to'    => 'nullable|integer|exists:users,id',
            'next_follow_up_at' => 'nullable|date|after:now',
        ]);

        unset($data['score']);
        $data['score'] = 0;
        if (Schema::hasColumn('leads', 'score_source')) {
            $data['score_source'] = 'automatic';
        }
        $data['org_id'] = $request->user()->org_id;
        $data['lead_status'] = 'new_lead';
        $data['stage']       = 'new';
        $data['ai_initial_call_status'] = 'pending';
        $data['ai_initial_call_count']  = 0;

        if (!empty($data['assigned_to'])) {
            if (!User::where('id', $data['assigned_to'])->where('org_id', $data['org_id'])->exists()) {
                unset($data['assigned_to']);
            }
        }

        $lead = DB::transaction(function () use ($data, $request) {
            $lead = Lead::create($data);

            LeadStatusHistory::create([
                'lead_id'       => $lead->id,
                'org_id'        => $lead->org_id,
                'changed_by'    => $request->user()->id,
                'from_status'   => null,
                'to_status'     => 'new_lead',
                'changed_at'    => now(),
                'change_source' => 'manual',
                'change_reason' => 'Lead created manually.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForNewLead($lead);

            return $lead;
        });

        // Queue CAPI Lead event
        try {
            app(MetaCapiService::class)->queueStatusEvent($request->user()->organization, $lead, 'new_lead');
        } catch (\Throwable) {}

        return redirect()->route('leads.show', $lead)->with('success', 'Lead created.');
    }

    public function show(Request $request, Lead $lead)
    {
        $this->authorizeTenant($request, $lead);

        $lead->load(['calls' => fn ($q) => $q->latest(), 'assignee', 'statusHistory.user']);

        $phoneCallConsents = \App\Models\PhoneCallConsent::query()
            ->where('org_id', $lead->org_id)
            ->where('lead_id', $lead->id)
            ->latest()
            ->get();

        $normalizedLeadPhone = app(\App\Services\PhoneCallEligibilityService::class)
            ->normalizePhone($lead->phone);

        $phoneCallSuppression = $normalizedLeadPhone
            ? \App\Models\PhoneCallSuppression::query()
                ->where('org_id', $lead->org_id)
                ->where('phone', $normalizedLeadPhone)
                ->where('is_active', true)
                ->latest('suppressed_at')
                ->first()
            : null;

        $phoneCallSuppressed = (bool) $phoneCallSuppression;

        $phoneCallSuppressionHistory = $normalizedLeadPhone
            ? \App\Models\PhoneCallSuppression::query()
                ->where('org_id', $lead->org_id)
                ->where('phone', $normalizedLeadPhone)
                ->with(['recorder', 'releasedBy'])
                ->orderByDesc('suppressed_at')
                ->orderByDesc('id')
                ->get()
            : collect();

        $teamMembers = User::where('org_id', $request->user()->org_id)->orderBy('name')->get(['id', 'name']);

        // Score signals
        $scoreSignals = collect();
        if (Schema::hasTable('lead_score_signals')) {
            $scoreSignals = DB::table('lead_score_signals')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->orderByDesc('points')
                ->get();
        }

        $scoreSource = Schema::hasColumn('leads', 'score_source')
            ? ($lead->score_source ?? 'legacy') : 'legacy';

        // CAPI events for this lead
        $capiEvents = collect();
        if (Schema::hasTable('meta_capi_events')) {
            $capiEvents = DB::table('meta_capi_events')
                ->where('lead_id', $lead->id)
                ->latest()
                ->get();
        }

        // Tenant-scoped appointments and their audit history.
        $appointments = collect();
        $appointmentEvents = collect();

        if (Schema::hasTable('appointments')) {
            $appointments = DB::table('appointments')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->orderByDesc('starts_at')
                ->orderByDesc('id')
                ->get();
        }

        if (Schema::hasTable('appointment_events')) {
            $appointmentEvents = DB::table('appointment_events as ae')
                ->leftJoin('users as u', 'u.id', '=', 'ae.actor_user_id')
                ->where('ae.org_id', $lead->org_id)
                ->where('ae.lead_id', $lead->id)
                ->orderByDesc('ae.created_at')
                ->select('ae.*', 'u.name as actor_name')
                ->get();
        }

        $scoreEditingEnabled = Schema::hasColumn('leads', 'score_source')
            && Schema::hasColumn('leads', 'score_scored_at');

        return view('leads.show', compact(
            'lead', 'teamMembers', 'scoreSignals', 'scoreSource', 'scoreEditingEnabled',
            'capiEvents', 'appointments', 'appointmentEvents',
            'phoneCallConsents', 'phoneCallSuppressed', 'phoneCallSuppression', 'phoneCallSuppressionHistory'
        ));
    }

    public function update(Request $request, Lead $lead)
    {
        $this->authorizeTenant($request, $lead);

        $data = $request->validate([
            'name'              => 'required|string|max:160',
            'email'             => 'nullable|email|max:160',
            'phone'             => 'nullable|string|max:40',
            'score'             => 'nullable|integer|min:0|max:100',
            'next_follow_up_at' => 'nullable|date',
            'location_city'     => 'nullable|string|max:100',
            'location_state'    => 'nullable|string|max:100',
            'assigned_to'       => 'nullable|integer',
        ]);

        if (!empty($data['assigned_to'])) {
            if (!User::where('id', $data['assigned_to'])->where('org_id', $lead->org_id)->exists()) {
                unset($data['assigned_to']);
            }
        }

        if (array_key_exists('score', $data) && $data['score'] === null) {
            unset($data['score']);
        }

        if (
            array_key_exists('score', $data) &&
            (!Schema::hasColumn('leads', 'score_source') ||
             !Schema::hasColumn('leads', 'score_scored_at'))
        ) {
            return back()->withErrors([
                'score' => 'Manual score editing is temporarily unavailable until lead scoring is initialized.',
            ])->withInput();
        }

        DB::transaction(function () use ($lead, $data) {
            $lockedLead = Lead::where('org_id', $lead->org_id)
                ->lockForUpdate()
                ->findOrFail($lead->id);

            if (
                array_key_exists('score', $data) &&
                (int) $data['score'] !== (int) $lockedLead->score &&
                Schema::hasColumn('leads', 'score_source')
            ) {
                $data['score_source'] = 'manual';

                if (Schema::hasColumn('leads', 'score_scored_at')) {
                    $data['score_scored_at'] = null;
                }
            }

            $lockedLead->update($data);
        });

        return back()->with('success', 'Lead updated.');
    }

    public function destroy(Request $request, Lead $lead)
    {
        $this->authorizeTenant($request, $lead);
        $lead->delete();
        return redirect()->route('leads.index')->with('success', 'Lead deleted.');
    }

    public function call(Request $request, Lead $lead, DograhService $dograh)
    {
        $this->authorizeTenant($request, $lead);
        if (!$lead->phone) return back()->withErrors(['call' => 'No phone number on record.']);

        try {
            $call = $dograh->initiateCall($request->user()->organization, $lead, 'human');
            $lead->update(['last_contacted_at' => now()]);
            return back()->with('success', 'Manual call initiated. Ref: ' . $call->id);
        } catch (\App\Exceptions\CallPreflightRejectedException $e) {
            // Preflight rejection means no provider request was made.
            // DograhService releases any manual claim safely when necessary.
            return back()->withErrors(['call' => $e->getMessage()]);
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors([
                'call' => 'Call could not be confirmed. Check call status before attempting another call.',
            ]);
        }
    }

    public function updateStatus(Request $request, Lead $lead)
    {
        $this->authorizeTenant($request, $lead);

        $data = $request->validate([
            'lead_status'   => ['required', Rule::in(array_keys(self::STATUS_LABELS))],
            'change_reason' => 'nullable|string|max:500',
        ]);

        if ($data['lead_status'] === 'site_visit_scheduled' &&
            !\Illuminate\Support\Facades\DB::table('appointments')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->exists()) {
            return back()->withErrors(['lead_status' => 'Schedule an actual site visit with date and time before selecting this status.'])->withInput();
        }

        if ($data['lead_status'] === 'site_visit_completed' &&
            !\Illuminate\Support\Facades\DB::table('appointments')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->where('status', 'completed')
                ->exists()) {
            return back()->withErrors(['lead_status' => 'Complete the recorded site visit before selecting this status.'])->withInput();
        }

        $transition = DB::transaction(function () use ($lead, $data, $request) {
            $lockedLead = Lead::where('org_id', $lead->org_id)
                ->lockForUpdate()
                ->findOrFail($lead->id);

            $old = $lockedLead->lead_status ?: 'new_lead';

            if ($old === $data['lead_status']) {
                return ['lead' => $lockedLead, 'changed' => false];
            }

            $lockedLead->update([
                'lead_status' => $data['lead_status'],
                'stage'       => self::STATUS_STAGE_MAP[$data['lead_status']] ?? 'new',
            ]);

            LeadStatusHistory::create([
                'lead_id'       => $lockedLead->id,
                'org_id'        => $lockedLead->org_id,
                'changed_by'    => $request->user()->id,
                'from_status'   => $old,
                'to_status'     => $data['lead_status'],
                'changed_at'    => now(),
                'change_source' => 'manual',
                'change_reason' => $data['change_reason'] ?? 'Updated by team member.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForStatusChange($lockedLead, $data['lead_status']);

            return ['lead' => $lockedLead, 'changed' => true];
        });

        $lead = $transition['lead'];

        // Queue CAPI event only after the database transaction commits.
        if ($transition['changed']) {
            try {
                app(MetaCapiService::class)->queueStatusEvent($request->user()->organization, $lead, $data['lead_status']);
            } catch (\Throwable) {}
        }

        return back()->with('success', 'Lead status updated.');
    }

    private function authorizeTenant(Request $request, Lead $lead): void
    {
        abort_unless(
            $lead->org_id === $request->user()->org_id || $request->user()->is_super_admin,
            404
        );
    }
}
