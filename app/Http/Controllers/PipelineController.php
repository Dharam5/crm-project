<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Services\MetaCapiService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PipelineController extends Controller
{
    private const STATUS_STAGE_MAP = [
        'new_lead'               => 'new',
        'qualified'              => 'qualified',
        'not_qualified'          => 'lost',
        'site_visit_scheduled'   => 'appointment',
        'site_visit_completed'   => 'proposal',
        'booked'                 => 'won',
    ];

    public function index(Request $request)
    {
        $org    = $request->user()->org_id;
        $leads  = Lead::where('org_id', $org)
            ->with('assignee')
            ->orderByDesc('score')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('lead_status');

        return view('pipeline.index', compact('leads'));
    }

    public function move(Request $request, Lead $lead)
    {
        abort_unless(
            $lead->org_id === $request->user()->org_id || $request->user()->is_super_admin,
            404
        );

        $data = $request->validate([
            'lead_status' => ['required', Rule::in(array_keys(self::STATUS_STAGE_MAP))],
        ]);

        if ($data['lead_status'] === 'site_visit_scheduled' &&
            !\Illuminate\Support\Facades\DB::table('appointments')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->exists()) {
            $message = 'Schedule an actual site visit with date and time before moving this lead to Visit Scheduled.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }
            return back()->withErrors(['lead_status' => $message]);
        }

        if ($data['lead_status'] === 'site_visit_completed' &&
            !\Illuminate\Support\Facades\DB::table('appointments')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->where('status', 'completed')
                ->exists()) {
            $message = 'Complete the recorded site visit before moving this lead to Visit Completed.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }
            return back()->withErrors(['lead_status' => $message]);
        }

        $transition = \Illuminate\Support\Facades\DB::transaction(function () use ($lead, $data, $request) {
            $lockedLead = Lead::where('org_id', $lead->org_id)
                ->lockForUpdate()
                ->findOrFail($lead->id);

            $old = $lockedLead->lead_status ?: 'new_lead';

            if ($old === $data['lead_status']) {
                return ['lead' => $lockedLead, 'changed' => false];
            }

            $lockedLead->update([
                'lead_status' => $data['lead_status'],
                'stage'       => self::STATUS_STAGE_MAP[$data['lead_status']],
            ]);

            LeadStatusHistory::create([
                'lead_id'       => $lockedLead->id,
                'org_id'        => $lockedLead->org_id,
                'changed_by'    => $request->user()->id,
                'from_status'   => $old,
                'to_status'     => $data['lead_status'],
                'changed_at'    => now(),
                'change_source' => 'pipeline_drag',
                'change_reason' => 'Moved via pipeline.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForStatusChange($lockedLead, $data['lead_status']);

            return ['lead' => $lockedLead, 'changed' => true];
        });

        $lead = $transition['lead'];

        // Queue CAPI only after commit and only for a real status change.
        if ($transition['changed']) {
            try {
                app(MetaCapiService::class)->queueStatusEvent(
                    $request->user()->organization,
                    $lead,
                    $data['lead_status']
                );
            } catch (\Throwable) {}
        }

        // Return JSON for AJAX drag-and-drop, redirect for form submit
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'lead_status' => $lead->lead_status]);
        }

        return back()->with('success', 'Lead moved to ' . $data['lead_status']);
    }
}
