<?php

namespace App\Console\Commands;

use App\Exceptions\JourneyPreflightRejectedException;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\WhatsappCloudService;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappPhoneNumberService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProcessWhatsappJourneys extends Command
{
    protected $signature = 'crm:whatsapp-journeys {--limit=50}';
    protected $description = 'Process due WhatsApp journey step executions safely per organization';

    public function handle(WhatsappCloudService $wa): int
    {
        if (!Schema::hasTable('automation_step_executions')) {
            $this->warn('WhatsApp journey tables are not available.');
            return self::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        $processed = 0;

        foreach (Organization::where('is_active', true)->get() as $org) {
            $lock = Cache::lock('crm:wa-journey-org-' . $org->id, 110);

            if (!$lock->get()) {
                continue;
            }

            try {
                $entitlements = app(OrganizationEntitlementService::class);

                if (
                    !$entitlements->allows($org, 'whatsapp_journeys') ||
                    !$entitlements->allowsWhatsApp($org)
                ) {
                    $this->suspendOrganizationJourneys(
                        (int) $org->id,
                        'WhatsApp journey entitlement or automation switch is disabled.'
                    );
                    continue;
                }

                $cfg = $org->whatsapp_config ?? [];

                if (
                    !is_array($cfg) ||
                    empty($cfg['access_token']) ||
                    empty($cfg['phone_number_id'])
                ) {
                    $this->requireOrganizationManualReview(
                        (int) $org->id,
                        'WhatsApp access token or phone number ID is not configured. Manual review required.'
                    );
                    continue;
                }

                $due = DB::table('automation_step_executions as e')
                    ->join('automation_enrollments as en', 'en.id', '=', 'e.enrollment_id')
                    ->join('automation_journeys as j', 'j.id', '=', 'en.journey_id')
                    ->join('automation_journey_steps as s', 's.id', '=', 'e.step_id')
                    ->join('leads as l', 'l.id', '=', 'en.lead_id')
                    ->where('e.org_id', $org->id)
                    ->where('en.org_id', $org->id)
                    ->where('j.org_id', $org->id)
                    ->where('l.org_id', $org->id)
                    ->whereColumn('en.journey_id', 'j.id')
                    ->whereColumn('s.journey_id', 'j.id')
                    ->where('j.is_active', true)
                    ->where('en.status', 'active')
                    ->where('e.status', 'pending')
                    ->where('e.scheduled_at', '<=', now())
                    ->where('s.channel', 'whatsapp')
                    // Never select a later step while an earlier step
                    // in this enrollment is still pending or processing.
                    ->whereNotExists(function ($prior) {
                        $prior->selectRaw('1')
                            ->from('automation_step_executions as prior_e')
                            ->join('automation_journey_steps as prior_s', 'prior_s.id', '=', 'prior_e.step_id')
                            ->whereColumn('prior_e.enrollment_id', 'e.enrollment_id')
                            ->whereColumn('prior_s.journey_id', 's.journey_id')
                            ->whereColumn('prior_s.step_number', '<', 's.step_number')
                            ->whereIn('prior_e.status', ['pending', 'processing']);
                    })
                    ->select([
                        'e.id as exec_id',
                        'e.org_id as execution_org_id',
                        'e.enrollment_id',
                        'e.step_id',
                        'e.scheduled_at',
                        'e.appointment_id',
                        's.schedule_anchor',
                        's.appointment_offset_minutes',
                        'en.journey_id',
                        'en.lead_id',
                        'en.created_at as enrollment_created_at',
                        's.template_name',
                        's.template_params',
                        's.fallback_text',
                        's.step_number',
                        's.media_path',
                        's.media_type',
                        's.media_original_name',
                        's.media_mime_type',
                        's.media_size',
                        's.stop_on_reply',
                        's.requires_opt_in',
                        'l.phone',
                        'l.lead_status',
                        'j.rules as journey_rules',
                    ])
                    ->orderBy('s.step_number')
                    ->orderBy('e.scheduled_at')
                    ->limit($limit)
                    ->get();

                foreach ($due as $exec) {
                    if ($processed >= $limit) {
                        break 2;
                    }

                    // All updates below are scoped to this organization.
                    $claimQuery = DB::table('automation_step_executions')
                        ->where('id', $exec->exec_id)
                        ->where('org_id', $org->id)
                        ->where('status', 'pending')
                        ->whereNull('wa_message_id')
                        // Revalidate the selected schedule snapshot. A calendar
                        // reschedule may have changed it after the due-row query.
                        ->where('scheduled_at', $exec->scheduled_at)
                        ->where('scheduled_at', '<=', now());

                    if ($exec->appointment_id === null) {
                        $claimQuery->whereNull('appointment_id');
                    } else {
                        $claimQuery->where('appointment_id', $exec->appointment_id);
                    }

                    $claimed = $claimQuery->update([
                            'status' => 'processing',
                            'updated_at' => now(),
                        ]);

                    if ($claimed !== 1) {
                        continue;
                    }

                    // Stop converted or disqualified leads.
                    if (in_array($exec->lead_status, ['booked', 'not_qualified'], true)) {
                        $this->skipExecution(
                            $org->id,
                            $exec->exec_id,
                            'Lead is booked or disqualified.'
                        );

                        $this->stopEnrollment(
                            $org->id,
                            $exec->enrollment_id,
                            $exec->journey_id,
                            'Lead converted or disqualified.'
                        );

                        continue;
                    }

                    // A completed visit ends pre-visit journeys only.
                    // A separate post-visit journey triggered only by site_visit_completed remains eligible.
                    $journeyRules = json_decode((string) ($exec->journey_rules ?? ''), true);
                    $triggerStatuses = is_array($journeyRules)
                        ? ($journeyRules['trigger_statuses'] ?? [])
                        : [];

                    $isPreVisitJourney = is_array($triggerStatuses) && (
                        in_array('qualified', $triggerStatuses, true) ||
                        in_array('site_visit_scheduled', $triggerStatuses, true)
                    );

                    if ($exec->lead_status === 'site_visit_completed' && $isPreVisitJourney) {
                        $reason = 'Site visit completed; pre-visit promotional journey stopped.';
                        $this->skipExecution($org->id, $exec->exec_id, $reason);
                        $this->stopEnrollment(
                            $org->id,
                            $exec->enrollment_id,
                            $exec->journey_id,
                            $reason
                        );
                        continue;
                    }

                    // Resolve a conversation through this tenant's own lead.
                    $phoneService = app(WhatsappPhoneNumberService::class);
                    $canonicalLeadPhone = $phoneService->normalizeLeadPhone((string) $exec->phone);

                    if ($canonicalLeadPhone === null) {
                        $reason = 'Lead phone number is invalid.';
                        $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                        $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                        continue;
                    }

                    $conversation = WhatsappConversation::query()
                        ->where('org_id', $org->id)
                        ->where('lead_id', $exec->lead_id)
                        ->get()
                        ->first(fn ($candidate) =>
                            $phoneService->normalizeWhatsAppId((string) $candidate->wa_id) === $canonicalLeadPhone
                        );

                    if (!$conversation) {
                        $reason = 'No matching WhatsApp conversation exists for this organization and lead.';
                        $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                        $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                        continue;
                    }

                    // Verified consent is mandatory for every journey message.
                    $consent = $phoneService->hasVerifiedWhatsAppIdConsent(
                        (int) $org->id,
                        (string) $conversation->wa_id
                    );

                    if (!$conversation->customer_opted_in || !$consent) {
                        $canonicalWaId = $phoneService->normalizeWhatsAppId(
                            (string) $conversation->wa_id
                        );

                        $explicitOptOut = $canonicalWaId !== null
                            && DB::table('whatsapp_consents')
                                ->where('org_id', $org->id)
                                ->where('phone', $canonicalWaId)
                                ->where(function ($query) {
                                    $query->where('status', 'opted_out')
                                        ->orWhereNotNull('opted_out_at');
                                })
                                ->exists();

                        $consentStatus = $explicitOptOut ? 'stopped' : 'manual_required';
                        $consentReason = $explicitOptOut
                            ? 'Customer opted out of WhatsApp messages.'
                            : 'Verified WhatsApp consent is unavailable.';

                        $this->skipExecution(
                            $org->id,
                            $exec->exec_id,
                            $consentReason,
                            $explicitOptOut ? 'skipped' : 'manual_required'
                        );

                        $this->stopEnrollment(
                            $org->id,
                            $exec->enrollment_id,
                            $exec->journey_id,
                            $consentReason,
                            $consentStatus
                        );

                        continue;
                    }

                    // Stop after any inbound customer reply received after enrollment.
                    // This also catches a reply received before the first journey message.
                    if ($exec->stop_on_reply) {
                        $customerReplied = DB::table('whatsapp_messages')
                            ->where('org_id', $org->id)
                            ->where('conversation_id', $conversation->id)
                            ->where('direction', 'inbound')
                            ->where('created_at', '>=', $exec->enrollment_created_at)
                            ->exists();

                        if ($customerReplied) {
                            $reason = 'Customer replied after journey enrollment.';
                            $this->skipExecution(
                                $org->id,
                                $exec->exec_id,
                                $reason
                            );

                            $this->stopEnrollment(
                                $org->id,
                                $exec->enrollment_id,
                                $exec->journey_id,
                                $reason
                            );

                            continue;
                        }
                    }

                    try {
                        $message = null;

                        if (!empty($exec->template_name)) {
                            // Only an empty component list is supported until
                            // a documented template parameter format is defined.
                            $params = $exec->template_params;

                            if (is_string($params)) {
                                $params = json_decode($params, true);

                                if (json_last_error() !== JSON_ERROR_NONE) {
                                    $reason = 'Template parameters contain invalid JSON.';
                                    $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                                    $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                                    continue;
                                }
                            }

                            if ($params === null) {
                                $params = [];
                            }

                            if (!is_array($params) || !empty($params)) {
                                $reason = 'Dynamic template parameters are not configured in a supported format.';
                                $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                                $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                                continue;
                            }

                            $hasMediaPath = is_string($exec->media_path)
                                && trim($exec->media_path) !== '';

                            $hasAnyMediaData = $hasMediaPath
                                || $exec->media_path !== null
                                || $exec->media_type !== null
                                || $exec->media_original_name !== null
                                || $exec->media_mime_type !== null
                                || $exec->media_size !== null;

                            if ($hasMediaPath) {
                                if (
                                    !is_string($exec->media_type) ||
                                    !in_array($exec->media_type, ['image', 'video', 'document'], true) ||
                                    !is_string($exec->media_original_name) ||
                                    trim($exec->media_original_name) === '' ||
                                    !is_string($exec->media_mime_type) ||
                                    !is_numeric($exec->media_size) ||
                                    (int) $exec->media_size < 1 ||
                                    !is_numeric($exec->step_number)
                                ) {
                                    $reason = 'Journey attachment metadata is incomplete or invalid.';
                                    $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                                    $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                                    continue;
                                }

                                $message = $wa->sendTemplateWithJourneyMedia(
                                    $org,
                                    $conversation,
                                    $exec->template_name,
                                    'en',
                                    (int) $exec->journey_id,
                                    (int) $exec->step_number,
                                    $exec->media_path,
                                    $exec->media_type,
                                    $exec->media_mime_type,
                                    $exec->media_original_name,
                                    (int) $exec->media_size,
                                    null,
                                    fn () => $this->assertJourneySendEligible(
                                        (int) $org->id,
                                        (int) $exec->lead_id,
                                        $exec,
                                        $isPreVisitJourney
                                    ),
                                    function (string $wamid) use ($org, $exec): void {
                                        $checkpointed = DB::table('automation_step_executions')
                                            ->where('id', $exec->exec_id)
                                            ->where('org_id', $org->id)
                                            ->where('status', 'processing')
                                            ->whereNull('wa_message_id')
                                            ->update([
                                                'wa_message_id' => $wamid,
                                                'updated_at' => now(),
                                            ]);

                                        if ($checkpointed !== 1) {
                                            throw new \RuntimeException(
                                                'Provider message ID could not be checkpointed on the journey execution.'
                                            );
                                        }
                                    }
                                );
                            } elseif ($hasAnyMediaData) {
                                $reason = 'Journey attachment metadata exists without a valid private file path.';
                                $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                                $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                                continue;
                            } else {
                                $message = $wa->sendTemplate(
                                    $org,
                                    $conversation,
                                    $exec->template_name,
                                    'en',
                                    [],
                                    null,
                                    fn () => $this->assertJourneySendEligible(
                                        (int) $org->id,
                                        (int) $exec->lead_id,
                                        $exec,
                                        $isPreVisitJourney
                                    ),
                                    function (string $wamid) use ($org, $exec): void {
                                        $checkpointed = DB::table('automation_step_executions')
                                            ->where('id', $exec->exec_id)
                                            ->where('org_id', $org->id)
                                            ->where('status', 'processing')
                                            ->whereNull('wa_message_id')
                                            ->update([
                                                'wa_message_id' => $wamid,
                                                'updated_at' => now(),
                                            ]);

                                        if ($checkpointed !== 1) {
                                            throw new \RuntimeException(
                                                'Provider message ID could not be checkpointed on the journey execution.'
                                            );
                                        }
                                    }
                                );
                            }
                        } elseif (
                            $exec->media_path !== null ||
                            $exec->media_type !== null ||
                            $exec->media_original_name !== null ||
                            $exec->media_mime_type !== null ||
                            $exec->media_size !== null
                        ) {
                            $reason = 'Journey attachment is configured without an approved template.';
                            $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                            $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                            continue;
                        } else {
                            $reason = 'No approved WhatsApp template is configured; fallback text is internal draft only.';
                            $this->skipExecution($org->id, $exec->exec_id, $reason, 'manual_required');
                            $this->stopEnrollment($org->id, $exec->enrollment_id, $exec->journey_id, $reason, 'manual_required');
                            continue;
                        }

                        // Never record success without a confirmed message
                        // model belonging to this tenant and conversation.
                        if (
                            !$message instanceof WhatsappMessage ||
                            (int) $message->org_id !== (int) $org->id ||
                            (int) $message->conversation_id !== (int) $conversation->id ||
                            $message->direction !== 'outbound' ||
                            !is_string($message->wamid) ||
                            trim($message->wamid) === ''
                        ) {
                            throw new \RuntimeException('WhatsApp message confirmation failed.');
                        }

                        $updated = DB::table('automation_step_executions')
                            ->where('id', $exec->exec_id)
                            ->where('org_id', $org->id)
                            ->where('status', 'processing')
                            ->update([
                                'status' => 'sent',
                                'executed_at' => now(),
                                'wa_message_id' => trim($message->wamid),
                                'error_message' => null,
                                'updated_at' => now(),
                            ]);

                        if ($updated !== 1) {
                            Log::critical('WhatsApp journey execution could not be finalized after sending.', [
                                'org_id' => $org->id,
                                'execution_id' => $exec->exec_id,
                            ]);
                            continue;
                        }

                        $this->syncEnrollmentProgress(
                            $org->id,
                            $exec->enrollment_id,
                            $exec->journey_id
                        );

                        $processed++;
                    } catch (JourneyPreflightRejectedException $e) {
                        // This exception is raised before the Meta message
                        // request. It is safe to pause or stop without marking
                        // the provider outcome as unknown.
                        $reason = $e->getMessage();

                        Log::info('WhatsApp journey send was rejected by its final eligibility check.', [
                            'org_id' => $org->id,
                            'execution_id' => $exec->exec_id,
                            'disposition' => $e->disposition,
                        ]);

                        if ($e->disposition === 'rebase') {
                            $rebased = $this->rebaseAppointmentExecution(
                                (int) $org->id,
                                (int) $exec->lead_id,
                                (int) $exec->exec_id,
                                (int) $exec->enrollment_id
                            );

                            if ($rebased) {
                                Log::info('WhatsApp journey execution was safely rebased to the replacement appointment.', [
                                    'org_id' => $org->id,
                                    'execution_id' => $exec->exec_id,
                                    'enrollment_id' => $exec->enrollment_id,
                                ]);

                                continue;
                            }

                            // If the replacement cannot be established safely,
                            // require manual review instead of guessing.
                            $reason = 'Appointment execution could not be safely rebased. Manual review required.';

                            $markedForReview = $this->skipExecution(
                                (int) $org->id,
                                (int) $exec->exec_id,
                                $reason,
                                'manual_required'
                            );

                            if ($markedForReview) {
                                $this->stopEnrollment(
                                    (int) $org->id,
                                    (int) $exec->enrollment_id,
                                    (int) $exec->journey_id,
                                    $reason,
                                    'manual_required'
                                );
                            } else {
                                // Another process already changed this
                                // execution. Do not stop its enrollment
                                // based on this stale worker's result.
                                Log::info('WhatsApp journey rebase fallback was not applied because the execution was no longer processing.', [
                                    'org_id' => $org->id,
                                    'execution_id' => $exec->exec_id,
                                    'enrollment_id' => $exec->enrollment_id,
                                ]);
                            }

                            continue;
                        }

                        if ($e->disposition === 'pause') {
                            DB::table('automation_step_executions')
                                ->where('id', $exec->exec_id)
                                ->where('org_id', $org->id)
                                ->where('status', 'processing')
                                ->whereNull('wa_message_id')
                                ->update([
                                    'status' => 'pending',
                                    'scheduled_at' => now()->addMinutes(5),
                                    'error_message' => $reason,
                                    'updated_at' => now(),
                                ]);

                            continue;
                        }

                        $executionStatus = $e->disposition === 'manual_required'
                            ? 'manual_required'
                            : 'skipped';

                        $enrollmentStatus = $e->disposition === 'manual_required'
                            ? 'manual_required'
                            : 'stopped';

                        $this->skipExecution(
                            (int) $org->id,
                            (int) $exec->exec_id,
                            $reason,
                            $executionStatus
                        );

                        $this->stopEnrollment(
                            (int) $org->id,
                            (int) $exec->enrollment_id,
                            (int) $exec->journey_id,
                            $reason,
                            $enrollmentStatus
                        );

                        continue;
                    } catch (\Throwable $e) {
                        // Do not store provider response bodies or secrets.
                        // Only unexpected failures reaching this branch retain
                        // the conservative unknown/no-automatic-retry outcome.
                        Log::warning('WhatsApp journey step failed.', [
                            'org_id' => $org->id,
                            'execution_id' => $exec->exec_id,
                            'exception_class' => get_class($e),
                        ]);

                        DB::table('automation_step_executions')
                            ->where('id', $exec->exec_id)
                            ->where('org_id', $org->id)
                            ->where('status', 'processing')
                            ->update([
                                'status' => 'unknown',
                                'executed_at' => now(),
                                'error_message' => 'WhatsApp provider outcome is unknown. Do not retry automatically; reconcile manually.',
                                'updated_at' => now(),
                            ]);

                        $this->stopEnrollment(
                            $org->id,
                            $exec->enrollment_id,
                            $exec->journey_id,
                            'A WhatsApp journey send has an unknown outcome. Remaining messages were stopped for manual review.',
                            'unknown'
                        );
                    }
                }
            } finally {
                $lock->release();
            }
        }

        $this->info("WhatsApp journey messages successfully processed: {$processed}");

        return self::SUCCESS;
    }

    /**
     * Rebase a claimed appointment-relative execution after a reschedule.
     *
     * This method runs only after the original send transaction has rolled
     * back. It never sends a message. The next worker pass must perform the
     * final eligibility check again before any provider request.
     *
     * Lock order matches the Site Visit Calendar:
     * lead -> active appointment(s) -> execution.
     */
    private function rebaseAppointmentExecution(
        int $orgId,
        int $leadId,
        int $executionId,
        int $enrollmentId
    ): bool {
        return DB::transaction(function () use (
            $orgId,
            $leadId,
            $executionId,
            $enrollmentId
        ) {
            $lead = Lead::query()
                ->where('org_id', $orgId)
                ->whereKey($leadId)
                ->lockForUpdate()
                ->first();

            if (!$lead || in_array(
                (string) $lead->lead_status,
                ['booked', 'not_qualified', 'site_visit_completed'],
                true
            )) {
                return false;
            }

            $activeAppointments = DB::table('appointments')
                ->where('org_id', $orgId)
                ->where('lead_id', $leadId)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->orderBy('starts_at')
                ->orderBy('id')
                ->limit(2)
                ->lockForUpdate()
                ->get(['id', 'starts_at', 'status']);

            // Never guess which appointment should control the schedule.
            if ($activeAppointments->count() !== 1) {
                return false;
            }

            $execution = DB::table('automation_step_executions')
                ->where('id', $executionId)
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'processing')
                ->whereNull('wa_message_id')
                ->lockForUpdate()
                ->first([
                    'id',
                    'step_id',
                    'appointment_id',
                    'status',
                    'wa_message_id',
                ]);

            if (!$execution) {
                return false;
            }

            $enrollmentIsActive = DB::table('automation_enrollments')
                ->where('id', $enrollmentId)
                ->where('org_id', $orgId)
                ->where('lead_id', $leadId)
                ->where('status', 'active')
                ->exists();

            if (!$enrollmentIsActive) {
                return false;
            }

            $step = DB::table('automation_journey_steps')
                ->where('id', $execution->step_id)
                ->where('schedule_anchor', 'appointment')
                ->first(['appointment_offset_minutes']);

            if (!$step || $step->appointment_offset_minutes === null) {
                return false;
            }

            $replacement = $activeAppointments->first();

            if ((int) $replacement->id === (int) $execution->appointment_id) {
                return false;
            }

            $rebasedAt = Carbon::parse(
                $replacement->starts_at,
                config('app.timezone', 'Asia/Kolkata')
            )->addMinutes((int) $step->appointment_offset_minutes);

            // A past or immediately due offset becomes eligible now.
            // It is not sent in this recovery transaction.
            if ($rebasedAt->lte(now())) {
                $rebasedAt = now();
            }

            $updated = DB::table('automation_step_executions')
                ->where('id', $executionId)
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'processing')
                ->whereNull('wa_message_id')
                ->update([
                    'appointment_id' => $replacement->id,
                    'scheduled_at' => $rebasedAt,
                    'status' => 'pending',
                    'error_message' => null,
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                return false;
            }

            $nextRunAt = DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'pending')
                ->min('scheduled_at');

            DB::table('automation_enrollments')
                ->where('id', $enrollmentId)
                ->where('org_id', $orgId)
                ->where('status', 'active')
                ->update([
                    'next_run_at' => $nextRunAt,
                    'updated_at' => now(),
                ]);

            return true;
        });
    }

    /**
     * Final journey eligibility check, executed inside the same database
     * transaction that holds the conversation lock and sends the Meta request.
     *
     * Lock order is deliberately:
     * lead -> appointment(s) -> conversation.
     *
     * Media uploads happen before this callback, so no lead or appointment
     * lock is held during the potentially long media upload.
     */
    private function assertJourneySendEligible(
        int $orgId,
        int $leadId,
        object $execution,
        bool $isPreVisitJourney
    ): void {
        $lead = Lead::query()
            ->where('org_id', $orgId)
            ->whereKey($leadId)
            ->lockForUpdate()
            ->first();

        if (!$lead) {
            throw new JourneyPreflightRejectedException(
                'The lead no longer exists in this organization. Manual review required.',
                'manual_required'
            );
        }

        $currentStatus = (string) $lead->lead_status;

        if (in_array($currentStatus, ['booked', 'not_qualified'], true)) {
            throw new JourneyPreflightRejectedException(
                'Lead is now booked or disqualified. The journey has been stopped.',
                'stop'
            );
        }

        if (
            $currentStatus === 'site_visit_completed' &&
            $isPreVisitJourney
        ) {
            throw new JourneyPreflightRejectedException(
                'Site visit has been completed. The pre-visit promotional journey has been stopped.',
                'stop'
            );
        }

        $scheduleAnchor = (string) ($execution->schedule_anchor ?? 'enrollment');

        // Appointment-relative steps must reference the exact active
        // appointment that currently governs their schedule.
        if ($scheduleAnchor === 'appointment') {
            // Exactly one active appointment must govern an
            // appointment-relative execution. Never send while duplicate
            // active appointments make the correct schedule ambiguous.
            $activeAppointments = DB::table('appointments')
                ->where('org_id', $orgId)
                ->where('lead_id', $leadId)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->orderBy('starts_at')
                ->orderBy('id')
                ->limit(2)
                ->lockForUpdate()
                ->get(['id', 'starts_at', 'status']);

            if ($activeAppointments->count() !== 1) {
                throw new JourneyPreflightRejectedException(
                    $activeAppointments->isEmpty()
                        ? 'The linked appointment is inactive and no replacement appointment exists. Manual review required.'
                        : 'Multiple active appointments exist. Manual review required.',
                    'manual_required'
                );
            }

            $currentAppointment = $activeAppointments->first();
            $linkedAppointmentId = $execution->appointment_id ?? null;

            if (
                $linkedAppointmentId === null ||
                (int) $currentAppointment->id !== (int) $linkedAppointmentId
            ) {
                // Roll back the send transaction. Recovery will rebase the
                // processing execution in a fresh transaction.
                throw new JourneyPreflightRejectedException(
                    'The linked appointment was replaced. Rebase this execution to the current active appointment.',
                    'rebase'
                );
            }

            return;
        }

        // Enrollment-anchored promotional steps continue for Qualified and
        // Site Visit Scheduled leads, but pause during the 24 hours before
        // the currently registered active appointment.
        if (!$isPreVisitJourney) {
            return;
        }

        $activeAppointments = DB::table('appointments')
            ->where('org_id', $orgId)
            ->where('lead_id', $leadId)
            ->whereIn('status', ['scheduled', 'confirmed'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(2)
            ->lockForUpdate()
            ->get(['id', 'starts_at', 'status']);

        if ($activeAppointments->count() > 1) {
            throw new JourneyPreflightRejectedException(
                'Multiple active site visit appointments were found. Manual review is required.',
                'manual_required'
            );
        }

        if (
            $activeAppointments->isEmpty() &&
            $currentStatus === 'site_visit_scheduled'
        ) {
            throw new JourneyPreflightRejectedException(
                'The lead is marked Site Visit Scheduled but has no active appointment. Manual review is required.',
                'manual_required'
            );
        }

        if ($activeAppointments->isNotEmpty()) {
            $appointmentStart = Carbon::parse(
                $activeAppointments->first()->starts_at,
                config('app.timezone', 'Asia/Kolkata')
            );

            if ($appointmentStart->lte(now()->copy()->addHours(24))) {
                throw new JourneyPreflightRejectedException(
                    'Promotional pre-visit messages are paused within 24 hours of the current site visit.',
                    'pause'
                );
            }
        }
    }

    private function requireOrganizationManualReview(int $orgId, string $reason): void
    {
        DB::transaction(function () use ($orgId, $reason) {
            DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('status', 'pending')
                ->whereIn('enrollment_id', function ($query) use ($orgId) {
                    $query->select('e.id')
                        ->from('automation_enrollments as e')
                        ->join('automation_journeys as j', 'j.id', '=', 'e.journey_id')
                        ->where('e.org_id', $orgId)
                        ->where('j.org_id', $orgId)
                        ->where('j.journey_type', 'whatsapp_nurture')
                        ->where('e.status', 'active');
                })
                ->whereIn('step_id', function ($query) use ($orgId) {
                    $query->select('s.id')
                        ->from('automation_journey_steps as s')
                        ->join('automation_journeys as j', 'j.id', '=', 's.journey_id')
                        ->where('j.org_id', $orgId)
                        ->where('j.journey_type', 'whatsapp_nurture')
                        ->where('s.channel', 'whatsapp');
                })
                ->update([
                    'status' => 'manual_required',
                    'executed_at' => now(),
                    'error_message' => $reason,
                    'updated_at' => now(),
                ]);

            DB::table('automation_enrollments')
                ->where('org_id', $orgId)
                ->where('status', 'active')
                ->whereIn('journey_id', function ($query) use ($orgId) {
                    $query->select('id')
                        ->from('automation_journeys')
                        ->where('org_id', $orgId)
                        ->where('journey_type', 'whatsapp_nurture');
                })
                ->update([
                    'status' => 'manual_required',
                    'stopped_at' => now(),
                    'stop_reason' => $reason,
                    'next_run_at' => null,
                    'updated_at' => now(),
                ]);
        });
    }

    private function suspendOrganizationJourneys(int $orgId, string $reason): void
    {
        DB::transaction(function () use ($orgId, $reason) {
            DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('status', 'pending')
                ->whereIn('enrollment_id', function ($query) use ($orgId) {
                    $query->select('e.id')
                        ->from('automation_enrollments as e')
                        ->join('automation_journeys as j', 'j.id', '=', 'e.journey_id')
                        ->where('e.org_id', $orgId)
                        ->where('j.org_id', $orgId)
                        ->where('j.journey_type', 'whatsapp_nurture')
                        ->where('e.status', 'active');
                })
                ->whereIn('step_id', function ($query) use ($orgId) {
                    $query->select('s.id')
                        ->from('automation_journey_steps as s')
                        ->join('automation_journeys as j', 'j.id', '=', 's.journey_id')
                        ->where('j.org_id', $orgId)
                        ->where('j.journey_type', 'whatsapp_nurture')
                        ->where('s.channel', 'whatsapp');
                })
                ->update([
                    'status' => 'suspended',
                    'error_message' => $reason,
                    'updated_at' => now(),
                ]);

            DB::table('automation_enrollments')
                ->where('org_id', $orgId)
                ->where('status', 'active')
                ->whereIn('journey_id', function ($query) use ($orgId) {
                    $query->select('id')
                        ->from('automation_journeys')
                        ->where('org_id', $orgId)
                        ->where('journey_type', 'whatsapp_nurture');
                })
                ->update([
                    'status' => 'suspended',
                    'stopped_at' => now(),
                    'stop_reason' => $reason,
                    'next_run_at' => null,
                    'updated_at' => now(),
                ]);
        });
    }

    private function skipExecution(
        int $orgId,
        int $executionId,
        string $reason,
        string $status = 'skipped'
    ): bool {
        if (!in_array($status, ['skipped', 'manual_required'], true)) {
            $status = 'skipped';
        }

        $updated = DB::table('automation_step_executions')
            ->where('id', $executionId)
            ->where('org_id', $orgId)
            ->where('status', 'processing')
            ->update([
                'status' => $status,
                'executed_at' => now(),
                'error_message' => $reason,
                'updated_at' => now(),
            ]);

        return $updated === 1;
    }

    private function syncEnrollmentProgress(
        int $orgId,
        int $enrollmentId,
        int $journeyId
    ): void {
        try {
            $successful = DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->whereIn('status', ['sent', 'delivered'])
                ->count();

            $nextScheduled = DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'pending')
                ->min('scheduled_at');

            $processingCount = DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'processing')
                ->count();

            $fields = [
                'current_step' => $successful,
                'next_run_at' => $nextScheduled,
                'updated_at' => now(),
            ];

            if ($nextScheduled === null && $processingCount === 0) {
                $fields['status'] = 'completed';
                $fields['stop_reason'] = null;
            }

            DB::table('automation_enrollments')
                ->where('id', $enrollmentId)
                ->where('org_id', $orgId)
                ->where('journey_id', $journeyId)
                ->where('status', 'active')
                ->update($fields);
        } catch (\Throwable $e) {
            // The execution is already marked sent. Never undo it or retry it.
            Log::warning('WhatsApp journey progress synchronization failed.', [
                'org_id' => $orgId,
                'enrollment_id' => $enrollmentId,
                'exception_class' => get_class($e),
            ]);
        }
    }

    private function stopEnrollment(
        int $orgId,
        int $enrollmentId,
        int $journeyId,
        string $reason,
        string $status = 'stopped'
    ): void {
        if (!in_array($status, ['stopped', 'failed', 'unknown', 'manual_required'], true)) {
            $status = 'stopped';
        }

        DB::transaction(function () use ($orgId, $enrollmentId, $journeyId, $reason, $status) {
            DB::table('automation_enrollments')
                ->where('id', $enrollmentId)
                ->where('org_id', $orgId)
                ->where('journey_id', $journeyId)
                ->where('status', 'active')
                ->update([
                    'status' => $status,
                    'stopped_at' => now(),
                    'stop_reason' => $reason,
                    'next_run_at' => null,
                    'updated_at' => now(),
                ]);

            DB::table('automation_step_executions')
                ->where('org_id', $orgId)
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'pending')
                ->update([
                    'status' => 'skipped',
                    'executed_at' => now(),
                    'error_message' => $reason,
                    'updated_at' => now(),
                ]);
        });
    }
}
