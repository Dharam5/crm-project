<?php

namespace App\Http\Controllers;

use App\Models\CrmCall;
use App\Models\LeadStatusHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DograhWebhookController extends Controller
{
    public function receive(Request $request)
    {
        // Verify the centrally managed signature before processing any webhook data.
        $secret = config('services.dograh.webhook_secret');

        if (!$secret) {
            return response()->json(['error' => 'Webhook signing secret is not configured'], 503);
        }

        $signature = $request->header('X-Dograh-Signature')
            ?? $request->header('X-Webhook-Signature');

        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        $provided = preg_replace('/^sha256=/', '', (string) $signature);

        if (!$signature || !hash_equals($expected, $provided)) {
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $callId = $request->input('call_id')
            ?? $request->input('id')
            ?? data_get($request->all(), 'data.call_id');

        $event = $request->input('event') ?? $request->input('type');

        if (!$callId) {
            return response()->json(['ok' => true, 'ignored' => 'missing_call_id']);
        }

        $callExists = CrmCall::where('dograh_call_id', (string) $callId)->exists();

        if (!$callExists) {
            return response()->json(['ok' => true, 'ignored' => 'unknown_call']);
        }

        $map = [
            'call.created' => 'dialing',
            'call.ringing' => 'ringing',
            'call.answered' => 'in_progress',
            'call.completed' => 'completed',
            'call.failed' => 'failed',
            'call.no_answer' => 'no-answer',
            'call.busy' => 'busy',
            'call.voicemail' => 'voicemail',
        ];

        $status = $map[$event] ?? $request->input('status');
        $allowed = ['dialing', 'ringing', 'in_progress', 'completed', 'failed', 'no-answer', 'busy', 'voicemail'];
        $data = [];

        if (in_array($status, $allowed, true)) {
            $data['status'] = $status;
        }

        $transcript = $request->input('transcript', data_get($request->all(), 'data.transcript'));
        $summary = $request->input('ai_summary', $request->input('summary', data_get($request->all(), 'data.summary')));
        $outcome = $request->input('outcome', data_get($request->all(), 'data.outcome'));

        $recordingUrl = $request->input('recording_url', data_get($request->all(), 'data.recording_url'));
        $context = $request->input('context', data_get($request->all(), 'data.context'));

        foreach (['transcript' => $transcript, 'context' => $context] as $field => $value) {
            if ($value === null) {
                continue;
            }

            if (is_string($value)) {
                if (strlen($value) > 2000000) {
                    return response()->json(['error' => "Oversized {$field} payload"], 422);
                }

                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $normalized = $decoded;
                } elseif ($field === 'transcript') {
                    $normalized = [['speaker' => 'Speaker', 'text' => $value]];
                } else {
                    return response()->json(['error' => "Invalid {$field} payload"], 422);
                }

                if ($field === 'transcript') {
                    $transcript = $normalized;
                } else {
                    $context = $normalized;
                }
            } elseif (!is_array($value)) {
                return response()->json(['error' => "Invalid {$field} payload"], 422);
            }
        }

        if (is_array($transcript)) {
            $normalizedTranscript = [];

            foreach ($transcript as $line) {
                if (is_string($line)) {
                    $normalizedTranscript[] = ['speaker' => 'Speaker', 'text' => $line];
                } elseif (is_array($line)) {
                    $speaker = $line['speaker'] ?? 'Speaker';
                    $text = $line['text'] ?? json_encode($line);

                    if (!is_scalar($speaker) || !is_string($text) || strlen($text) > 2000000) {
                        return response()->json(['error' => 'Invalid transcript entry'], 422);
                    }

                    $normalizedTranscript[] = [
                        'speaker' => substr((string) $speaker, 0, 100),
                        'text' => $text,
                    ];
                } else {
                    return response()->json(['error' => 'Invalid transcript entry'], 422);
                }
            }

            $transcript = $normalizedTranscript;
        }

        if ($summary !== null && (!is_string($summary) || strlen($summary) > 1000000)) {
            return response()->json(['error' => 'Invalid summary payload'], 422);
        }

        if ($recordingUrl !== null && (!is_string($recordingUrl) || strlen($recordingUrl) > 60000)) {
            return response()->json(['error' => 'Invalid recording URL payload'], 422);
        }

        if ($outcome !== null && (!is_scalar($outcome) || strlen((string) $outcome) > 5000)) {
            return response()->json(['error' => 'Invalid outcome payload'], 422);
        }

        $duration = $request->input('duration_sec', data_get($request->all(), 'data.duration_sec'));
        if ($duration === null) {
            $duration = $request->input('duration', data_get($request->all(), 'data.duration'));
        }

        if ($duration !== null && (!is_numeric($duration) || (float) $duration < 0 || (float) $duration > 4294967295)) {
            return response()->json(['error' => 'Invalid duration payload'], 422);
        }

        $data = [];
        if (in_array($status, $allowed, true)) {
            $data['status'] = $status;
        }
        if ($duration !== null) {
            $data['duration_sec'] = (int) $duration;
        }
        if ($recordingUrl !== null) {
            $data['recording_url'] = $recordingUrl;
        }
        if ($context !== null) {
            $data['gathered_context'] = $context;
        }
        if ($transcript !== null) {
            $data['transcript'] = $transcript;
        }
        if ($summary !== null) {
            $data['ai_summary'] = $summary;
        }
        if ($outcome !== null) {
            $data['outcome'] = (string) $outcome;
        }

        DB::transaction(function () use ($callId, $data, $status, $transcript, $summary, $outcome, $request) {
            $call = CrmCall::where('dograh_call_id', (string) $callId)
                ->lockForUpdate()
                ->first();

            if (!$call) {
                return;
            }

            $finalStatuses = ['completed', 'failed', 'no-answer', 'busy', 'voicemail'];
            $alreadyFinal = in_array($call->status, $finalStatuses, true);
            $safeData = $data;

            // Prevent delayed callbacks from moving a call backwards.
            $statusRank = [
                'dialing' => 1,
                'ringing' => 2,
                'in_progress' => 3,
            ];
            $currentRank = $statusRank[$call->status] ?? 0;
            $incomingRank = $statusRank[$status] ?? 0;

            if ($alreadyFinal || ($incomingRank > 0 && $currentRank > $incomingRank)) {
                unset($safeData['status']);
            }

            if ($alreadyFinal) {
                foreach (['duration_sec', 'recording_url', 'transcript', 'ai_summary', 'gathered_context', 'outcome'] as $field) {
                    if (array_key_exists($field, $safeData) && $call->{$field} !== null && $call->{$field} !== '') {
                        unset($safeData[$field]);
                    }
                }
            }

            if ($safeData) {
                $call->update($safeData);
                $call->refresh();
            }

            $lead = \App\Models\Lead::where('org_id', $call->org_id)
                ->lockForUpdate()
                ->find($call->lead_id);

            if (!$lead) {
                return;
            }

            if ($call->initiated_by === 'ai_initial') {
                $final = in_array($call->status, $finalStatuses, true);
                $wasAlreadyFinal = in_array((string) $lead->ai_initial_call_status, $finalStatuses, true);

                $leadUpdate = [];
                if ($final && !$wasAlreadyFinal) {
                    $leadUpdate['ai_initial_call_status'] = $call->status;
                    $leadUpdate['ai_initial_call_completed_at'] = now();
                }

                if ($outcome !== null && !$wasAlreadyFinal) {
                    $leadUpdate['ai_initial_call_outcome'] = is_scalar($outcome) ? (string) $outcome : json_encode($outcome);
                }

                if ($leadUpdate) {
                    $lead->forceFill($leadUpdate)->save();
                }

                if ($final && !$wasAlreadyFinal) {
                    app(\App\Services\WhatsappJourneyTriggerService::class)
                        ->enrollForAiCallOutcome($lead, $call->status);
                }
            }

            // AI appointment booking accepts only an explicit structured confirmation.
            // Never infer a date or agreement from transcript or summary text.
            $appointmentCreated = false;
            $hasConversationEvidence = !empty($transcript) || !empty($summary);
            $booking = data_get($call->gathered_context, 'site_visit_booking');

            if (
                $call->initiated_by === 'ai_initial' &&
                !$alreadyFinal &&
                $call->status === 'completed' &&
                $hasConversationEvidence &&
                is_array($booking) &&
                ($booking['customer_agreed'] ?? null) === true &&
                is_string($booking['starts_at'] ?? null) &&
                preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $booking['starts_at']) === 1 &&
                Schema::hasTable('appointments') &&
                Schema::hasTable('appointment_events') &&
                in_array($lead->lead_status, ['new_lead', 'qualified', 'site_visit_scheduled'], true)
            ) {
                $visitStart = null;

                try {
                    $visitStart = CarbonImmutable::createFromFormat(
                        '!Y-m-d\TH:i:sP',
                        $booking['starts_at']
                    );
                } catch (\Throwable $e) {
                    $visitStart = null;
                }

                $validStart = $visitStart
                    && $visitStart->format('Y-m-d\TH:i:sP') === $booking['starts_at']
                    && $visitStart->isFuture();

                $location = $booking['location'] ?? null;
                $notes = $booking['notes'] ?? null;

                $validOptionalFields =
                    ($location === null || (is_string($location) && mb_strlen($location) <= 191)) &&
                    ($notes === null || (is_string($notes) && mb_strlen($notes) <= 2000));

                if ($validStart && $validOptionalFields) {
                    $hasActiveAppointment = DB::table('appointments')
                        ->where('org_id', $lead->org_id)
                        ->where('lead_id', $lead->id)
                        ->whereIn('status', ['scheduled', 'confirmed'])
                        ->exists();

                    $alreadyRecordedForCall = DB::table('appointment_events')
                        ->where('org_id', $lead->org_id)
                        ->where('source_call_id', (string) $call->dograh_call_id)
                        ->exists();

                    if (!$hasActiveAppointment && !$alreadyRecordedForCall) {
                        $startsAt = $visitStart
                            ->setTimezone(config('app.timezone', 'Asia/Kolkata'))
                            ->format('Y-m-d H:i:s');

                        $appointmentId = DB::table('appointments')->insertGetId([
                            'org_id' => $lead->org_id,
                            'lead_id' => $lead->id,
                            'assigned_user_id' => null,
                            'type' => 'site_visit',
                            'status' => 'scheduled',
                            'starts_at' => $startsAt,
                            'ends_at' => null,
                            'location' => $location,
                            'notes' => $notes,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('appointment_events')->insert([
                            'org_id' => $lead->org_id,
                            'appointment_id' => $appointmentId,
                            'lead_id' => $lead->id,
                            'actor_user_id' => null,
                            'actor_type' => 'ai',
                            'action' => 'created',
                            'source' => 'dograh_ai_call',
                            'source_call_id' => (string) $call->dograh_call_id,
                            'old_starts_at' => null,
                            'new_starts_at' => $startsAt,
                            'old_status' => null,
                            'new_status' => 'scheduled',
                            'details' => json_encode([
                                'customer_agreed' => true,
                                'call_id' => (string) $call->dograh_call_id,
                            ]),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        if (in_array($lead->lead_status, ['new_lead', 'qualified'], true)) {
                            $oldStatus = $lead->lead_status;

                            $lead->update([
                                'lead_status' => 'site_visit_scheduled',
                                'stage' => 'appointment',
                            ]);

                            LeadStatusHistory::create([
                                'lead_id' => $lead->id,
                                'org_id' => $lead->org_id,
                                'changed_by' => null,
                                'from_status' => $oldStatus,
                                'to_status' => 'site_visit_scheduled',
                                'changed_at' => now(),
                                'change_source' => 'ai_conversation',
                                'change_reason' => 'Customer explicitly agreed to site visit appointment #'.$appointmentId.'.',
                                'conversation_reference' => (string) $call->dograh_call_id,
                            ]);

                            app(\App\Services\WhatsappJourneyTriggerService::class)
                                ->enrollForStatusChange($lead, 'site_visit_scheduled');
                        }

                        $appointmentCreated = true;
                    }
                }
            }

            $proposedStatus = $request->input('lead_status', data_get($request->all(), 'data.lead_status'));
            $validStatuses = ['new_lead', 'qualified', 'not_qualified', 'booked'];

            if (
                !$appointmentCreated &&
                $call->initiated_by === 'ai_initial' &&
                !$alreadyFinal &&
                $call->status === 'completed' &&
                $hasConversationEvidence &&
                // Do not let a later AI status suggestion downgrade a lead
                // that has already progressed beyond initial qualification.
                in_array($lead->lead_status, ['new_lead', 'qualified'], true) &&
                in_array($proposedStatus, $validStatuses, true) &&
                $lead->lead_status !== $proposedStatus
            ) {
                $old = $lead->lead_status ?: 'new_lead';
                $legacyStage = [
                    'new_lead' => 'new',
                    'qualified' => 'qualified',
                    'not_qualified' => 'lost',
                    'booked' => 'won',
                ][$proposedStatus];

                $lead->update([
                    'lead_status' => $proposedStatus,
                    'stage' => $legacyStage,
                ]);

                LeadStatusHistory::create([
                    'lead_id' => $lead->id,
                    'org_id' => $lead->org_id,
                    'changed_by' => null,
                    'from_status' => $old,
                    'to_status' => $proposedStatus,
                    'changed_at' => now(),
                    'change_source' => 'ai_conversation',
                    'change_reason' => is_string($summary) ? $summary : 'Status inferred from completed AI customer conversation.',
                    'conversation_reference' => (string) $call->dograh_call_id,
                ]);

                app(\App\Services\WhatsappJourneyTriggerService::class)
                    ->enrollForStatusChange($lead, $proposedStatus);
            }
        });

        app(\App\Services\PostCallWhatsappService::class)
            ->handleByDograhCallId((string) $callId);

        return response()->json(['ok' => true]);
    }
}
