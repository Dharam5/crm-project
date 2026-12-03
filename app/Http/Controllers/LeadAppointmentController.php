<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Models\User;
use App\Services\MetaCapiService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadAppointmentController extends Controller
{
    private function authorizeLead(Request $request, Lead $lead): int
    {
        $orgId = (int) ($request->user()->org_id ?? session('active_org_id'));

        abort_unless($orgId > 0 && (int) $lead->org_id === $orgId, 404);
        abort_unless(Schema::hasTable('appointments'), 503, 'Appointment storage is unavailable.');
        abort_unless(Schema::hasTable('appointment_events'), 503,
            'Appointment history is not installed yet. Booking is temporarily disabled.');

        return $orgId;
    }

    private function localDateTime(string $value): CarbonImmutable
    {
        // Browser datetime-local values are interpreted in the CRM timezone.
        return CarbonImmutable::createFromFormat(
            '!Y-m-d\TH:i',
            $value,
            config('app.timezone', 'Asia/Kolkata')
        );
    }

    private function recordEvent(
        int $orgId,
        int $appointmentId,
        int $leadId,
        int $userId,
        string $action,
        string $source,
        ?string $oldStart,
        ?string $newStart,
        ?string $oldStatus,
        ?string $newStatus,
        array $details = []
    ): void {
        DB::table('appointment_events')->insert([
            'org_id' => $orgId,
            'appointment_id' => $appointmentId,
            'lead_id' => $leadId,
            'actor_user_id' => $userId,
            'actor_type' => 'user',
            'action' => $action,
            'source' => $source,
            'source_call_id' => null,
            'old_starts_at' => $oldStart,
            'new_starts_at' => $newStart,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'details' => $details ? json_encode($details) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function validateBooking(Request $request, int $orgId): array
    {
        $data = $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'ends_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'assigned_user_id' => ['nullable', 'integer'],
            'location' => ['nullable', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $start = $this->localDateTime($data['starts_at']);

        if ($start->lessThanOrEqualTo(now())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'starts_at' => 'Choose a future date and time.',
            ]);
        }

        $end = null;
        if (!empty($data['ends_at'])) {
            $end = $this->localDateTime($data['ends_at']);

            if ($end->lessThanOrEqualTo($start)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'ends_at' => 'The end time must be later than the start time.',
                ]);
            }
        }

        if (!empty($data['assigned_user_id']) &&
            !User::where('org_id', $orgId)->where('id', $data['assigned_user_id'])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assigned_user_id' => 'The selected team member does not belong to this organization.',
            ]);
        }

        $data['_start'] = $start;
        $data['_end'] = $end;

        return $data;
    }

    private function createAppointment(int $orgId, Lead $lead, array $data): int
    {
        return DB::table('appointments')->insertGetId([
            'org_id' => $orgId,
            'lead_id' => $lead->id,
            'assigned_user_id' => $data['assigned_user_id'] ?? null,
            'type' => 'site_visit',
            'status' => 'scheduled',
            'starts_at' => $data['_start']->format('Y-m-d H:i:s'),
            'ends_at' => $data['_end']?->format('Y-m-d H:i:s'),
            'location' => $data['location'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function scheduleLeadStatus(Lead $lead, int $orgId, int $userId, int $appointmentId): bool
    {
        if (!in_array($lead->lead_status, ['new_lead', 'qualified'], true)) {
            return false;
        }

        $old = $lead->lead_status;

        $lead->update([
            'lead_status' => 'site_visit_scheduled',
            'stage' => 'appointment',
        ]);

        LeadStatusHistory::create([
            'lead_id' => $lead->id,
            'org_id' => $orgId,
            'changed_by' => $userId,
            'from_status' => $old,
            'to_status' => 'site_visit_scheduled',
            'changed_at' => now(),
            'change_source' => 'appointment',
            'change_reason' => 'Appointment #'.$appointmentId.' scheduled from lead profile.',
        ]);

        app(\App\Services\WhatsappJourneyTriggerService::class)
            ->enrollForStatusChange($lead, 'site_visit_scheduled');

        return true;
    }

    private function queueCapi(Lead $lead, string $status): void
    {
        try {
            app(MetaCapiService::class)->queueStatusEvent(
                $lead->organization,
                $lead,
                $status
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function store(Request $request, Lead $lead)
    {
        $orgId = $this->authorizeLead($request, $lead);
        $data = $this->validateBooking($request, $orgId);
        $userId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($orgId, $lead, $data, $userId) {
            $lockedLead = Lead::where('org_id', $orgId)
                ->lockForUpdate()
                ->findOrFail($lead->id);

            abort_if(
                in_array($lockedLead->lead_status, ['booked', 'site_visit_completed'], true),
                422,
                'A completed site visit or booked lead cannot be changed through the Site Visit Calendar.'
            );

            abort_unless(
                in_array($lockedLead->lead_status, [
                    'new_lead', 'qualified', 'site_visit_scheduled',
                ], true),
                422,
                'This lead is not eligible for a site visit.'
            );

            $active = DB::table('appointments')
                ->where('org_id', $orgId)
                ->where('lead_id', $lockedLead->id)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            abort_if(
                $active->count() > 1,
                409,
                'Multiple active appointments exist. Resolve the appointment history before changing this visit.'
            );

            $old = $active->first();

            // A date-only reschedule must preserve existing optional visit details.
            if ($old) {
                $data['assigned_user_id'] = $data['assigned_user_id'] ?? $old->assigned_user_id;
                $data['location'] = $data['location'] ?? $old->location;
                $data['notes'] = $data['notes'] ?? $old->notes;

                if (empty($data['_end']) && !empty($old->ends_at)) {
                    $data['_end'] = CarbonImmutable::parse(
                        $old->ends_at,
                        config('app.timezone', 'Asia/Kolkata')
                    );
                }
            }

            $newId = $this->createAppointment($orgId, $lockedLead, $data);
            $newStart = $data['_start']->format('Y-m-d H:i:s');

            if ($old) {
                DB::table('appointments')
                    ->where('org_id', $orgId)
                    ->where('id', $old->id)
                    ->update(['status' => 'cancelled', 'updated_at' => now()]);

                $this->recordEvent(
                    $orgId, (int) $old->id, $lockedLead->id, $userId,
                    'cancelled', 'manual', $old->starts_at, $old->starts_at,
                    $old->status, 'cancelled',
                    ['reason' => 'Replaced through Site Visit Calendar by appointment #'.$newId]
                );

                $this->recordEvent(
                    $orgId, $newId, $lockedLead->id, $userId,
                    'rescheduled', 'manual', $old->starts_at, $newStart,
                    $old->status, 'scheduled',
                    ['replaces_appointment_id' => (int) $old->id, 'created_from' => 'lead_profile_calendar']
                );
            } else {
                $this->recordEvent(
                    $orgId, $newId, $lockedLead->id, $userId,
                    'created', 'manual', null, $newStart, null, 'scheduled',
                    ['created_from' => 'lead_profile_calendar']
                );
            }

            if ($old) {
                // Rebase only pending appointment-relative executions.
                // Sent and processing executions are deliberately immutable.
                $pendingAppointmentExecutions = DB::table('automation_step_executions as e')
                    ->join('automation_journey_steps as s', 's.id', '=', 'e.step_id')
                    ->where('e.org_id', $orgId)
                    ->where('e.appointment_id', $old->id)
                    ->where('e.status', 'pending')
                    ->whereNull('e.wa_message_id')
                    ->where('s.schedule_anchor', 'appointment')
                    ->select([
                        'e.id',
                        'e.enrollment_id',
                        's.appointment_offset_minutes',
                    ])
                    ->lockForUpdate()
                    ->get();

                foreach ($pendingAppointmentExecutions as $execution) {
                    if ($execution->appointment_offset_minutes === null) {
                        continue;
                    }

                    $rebasedAt = CarbonImmutable::parse(
                        $newStart,
                        config('app.timezone', 'Asia/Kolkata')
                    )->addMinutes((int) $execution->appointment_offset_minutes);

                    DB::table('automation_step_executions')
                        ->where('id', $execution->id)
                        ->where('org_id', $orgId)
                        ->where('appointment_id', $old->id)
                        ->where('status', 'pending')
                        ->whereNull('wa_message_id')
                        ->update([
                            'appointment_id' => $newId,
                            'scheduled_at' => $rebasedAt,
                            'updated_at' => now(),
                        ]);
                }

                $enrollmentIds = $pendingAppointmentExecutions
                    ->pluck('enrollment_id')
                    ->unique();

                foreach ($enrollmentIds as $enrollmentId) {
                    $nextRunAt = DB::table('automation_step_executions')
                        ->where('org_id', $orgId)
                        ->where('enrollment_id', $enrollmentId)
                        ->where('status', 'pending')
                        ->min('scheduled_at');

                    DB::table('automation_enrollments')
                        ->where('org_id', $orgId)
                        ->where('id', $enrollmentId)
                        ->where('status', 'active')
                        ->update([
                            'next_run_at' => $nextRunAt,
                            'updated_at' => now(),
                        ]);
                }
            }

            $changed = $this->scheduleLeadStatus(
                $lockedLead, $orgId, $userId, $newId
            );

            return [
                'lead' => $lockedLead,
                'status_changed' => $changed,
                'was_rescheduled' => (bool) $old,
            ];
        });

        if ($result['status_changed']) {
            $this->queueCapi($result['lead'], 'site_visit_scheduled');
        }

        $message = $result['was_rescheduled']
            ? 'Site visit date updated. Previous appointment history was preserved.'
            : 'Site visit scheduled successfully.';

        return redirect()->route('leads.show', $lead)->with('success', $message);
    }

    public function updateStatus(Request $request, Lead $lead, int $appointmentId)
    {
        $orgId = $this->authorizeLead($request, $lead);
        $data = $request->validate([
            'status' => ['required', 'in:confirmed,completed,cancelled,no_show'],
        ]);

        $userId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($orgId, $lead, $appointmentId, $data, $userId) {
            // Keep lock order consistent with booking and rescheduling: lead first.
            $lockedLead = Lead::where('org_id', $orgId)
                ->lockForUpdate()
                ->findOrFail($lead->id);

            $row = DB::table('appointments')
                ->where('org_id', $orgId)
                ->where('lead_id', $lockedLead->id)
                ->where('id', $appointmentId)
                ->lockForUpdate()
                ->first();

            abort_unless($row, 404);

            // Repeated submissions must not create duplicate audit events.
            if ($row->status === $data['status']) {
                return null;
            }

            abort_if(in_array($row->status, ['completed', 'cancelled', 'no_show'], true), 422,
                'This appointment is already in a final state.');

            $updates = [
                'status' => $data['status'],
                'updated_at' => now(),
            ];

            if ($data['status'] === 'confirmed') {
                $updates['confirmed_at'] = now();
            } elseif ($data['status'] === 'completed') {
                $updates['completed_at'] = now();
            } elseif ($data['status'] === 'no_show') {
                $updates['no_show_at'] = now();
            }

            DB::table('appointments')
                ->where('org_id', $orgId)
                ->where('id', $appointmentId)
                ->update($updates);

            $this->recordEvent(
                $orgId,
                $appointmentId,
                $lead->id,
                $userId,
                $data['status'],
                'manual',
                $row->starts_at,
                $row->starts_at,
                $row->status,
                $data['status']
            );

            if ($data['status'] === 'no_show') {
                app(\App\Services\ManualNoShowRecoveryClaimService::class)
                    ->record($orgId, $lockedLead, $appointmentId);
                return null;
            }

            if ($data['status'] !== 'completed') {
                return null;
            }

            if ($lockedLead->lead_status !== 'site_visit_scheduled') {
                return null;
            }

            $lockedLead->update([
                'lead_status' => 'site_visit_completed',
                'stage' => 'proposal',
            ]);

            LeadStatusHistory::create([
                'lead_id' => $lockedLead->id,
                'org_id' => $orgId,
                'changed_by' => $userId,
                'from_status' => 'site_visit_scheduled',
                'to_status' => 'site_visit_completed',
                'changed_at' => now(),
                'change_source' => 'appointment',
                'change_reason' => 'Appointment #'.$appointmentId.' marked completed.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForStatusChange($lockedLead, 'site_visit_completed');

            return $lockedLead;
        });

        if ($result) {
            $this->queueCapi($result, 'site_visit_completed');
        }

        return redirect()->route('leads.show', $lead)
            ->with('success', 'Appointment status updated.');
    }
}
