<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class WhatsappJourneyTriggerService
{
    public function enrollForNewLead(Lead $lead): int
    {
        return 0;
    }

    public function enrollForStatusChange(Lead $lead, string $toStatus): int
    {
        if (!in_array($toStatus, ['qualified', 'site_visit_scheduled', 'site_visit_completed'], true)) {
            return 0;
        }

        return $this->enrollMatchingJourneys($lead, 'status', $toStatus);
    }

    public function enrollForAiCallOutcome(Lead $lead, string $outcome): int
    {
        return 0;
    }

    private function enrollMatchingJourneys(Lead $lead, string $event, ?string $value): int
    {
        if (!$lead->exists || (int) $lead->org_id < 1) {
            return 0;
        }

        $org = Organization::query()
            ->whereKey($lead->org_id)
            ->where('is_active', true)
            ->first();

        $entitlements = app(OrganizationEntitlementService::class);

        if (
            !$org ||
            !$entitlements->allows($org, 'whatsapp_journeys') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            return 0;
        }

        return DB::transaction(function () use ($lead, $event, $value) {
            $leadExists = DB::table('leads')
                ->where('id', $lead->id)
                ->where('org_id', $lead->org_id)
                ->exists();

            if (!$leadExists) {
                return 0;
            }

            $journeys = DB::table('automation_journeys')
                ->where('org_id', $lead->org_id)
                ->where('journey_type', 'whatsapp_nurture')
                ->where('is_active', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $created = 0;

            foreach ($journeys as $journey) {
                $rules = json_decode((string) ($journey->rules ?? ''), true);

                if (!is_array($rules)) {
                    continue;
                }

                $selected = $rules['trigger_statuses'] ?? [];
                if (
                    $event !== 'status' ||
                    !is_array($selected) ||
                    !in_array($value, $selected, true)
                ) {
                    continue;
                }

                if (DB::table('automation_enrollments')
                    ->where('org_id', $lead->org_id)
                    ->where('journey_id', $journey->id)
                    ->where('lead_id', $lead->id)
                    ->exists()) {
                    continue;
                }

                $steps = DB::table('automation_journey_steps')
                    ->where('journey_id', $journey->id)
                    ->where('channel', 'whatsapp')
                    ->orderBy('step_number')
                    ->get();

                if ($steps->isEmpty()) {
                    continue;
                }

                $hasAppointmentSteps = $steps->contains(
                    fn ($step) => ($step->schedule_anchor ?? 'enrollment') === 'appointment'
                );

                // Appointment-relative steps may only enter on the actual visit-scheduled event.
                if ($hasAppointmentSteps && $value !== 'site_visit_scheduled') {
                    continue;
                }

                $appointment = null;

                if ($hasAppointmentSteps) {
                    $activeAppointments = DB::table('appointments')
                        ->where('org_id', $lead->org_id)
                        ->where('lead_id', $lead->id)
                        ->whereIn('status', ['scheduled', 'confirmed'])
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    if ($activeAppointments->count() !== 1) {
                        continue;
                    }

                    $appointment = $activeAppointments->first();
                }

                $baseTime = now();
                $scheduled = [];

                foreach ($steps as $step) {
                    if (($step->schedule_anchor ?? 'enrollment') === 'appointment') {
                        if ($appointment === null || $step->appointment_offset_minutes === null) {
                            $scheduled = [];
                            break;
                        }

                        $when = Carbon::parse(
                            $appointment->starts_at,
                            config('app.timezone', 'Asia/Kolkata')
                        )->addMinutes((int) $step->appointment_offset_minutes);
                    } else {
                        $when = $baseTime->copy()->addHours(
                            max(0, (int) $step->delay_hours)
                        );
                    }

                    $scheduled[] = [
                        'step' => $step,
                        'when' => $when,
                    ];
                }

                if (count($scheduled) !== $steps->count()) {
                    continue;
                }

                $nextRunAt = collect($scheduled)
                    ->pluck('when')
                    ->sort()
                    ->first();

                $enrollmentId = DB::table('automation_enrollments')->insertGetId([
                    'org_id' => $lead->org_id,
                    'journey_id' => $journey->id,
                    'lead_id' => $lead->id,
                    'status' => 'active',
                    'current_step' => 0,
                    'next_run_at' => $nextRunAt,
                    'stopped_at' => null,
                    'stop_reason' => null,
                    'created_at' => $baseTime,
                    'updated_at' => $baseTime,
                ]);

                foreach ($scheduled as $item) {
                    DB::table('automation_step_executions')->insert([
                        'org_id' => $lead->org_id,
                        'enrollment_id' => $enrollmentId,
                        'step_id' => $item['step']->id,
                        'appointment_id' => (
                            ($item['step']->schedule_anchor ?? 'enrollment') === 'appointment'
                                ? $appointment->id
                                : null
                        ),
                        'status' => 'pending',
                        'scheduled_at' => $item['when'],
                        'executed_at' => null,
                        'wa_message_id' => null,
                        'error_message' => null,
                        'created_at' => $baseTime,
                        'updated_at' => $baseTime,
                    ]);
                }

                $created++;
            }

            return $created;
        });
    }
}
