<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\WhatsappConversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class FestiveWhatsappCampaignService
{
    private const BATCH_SIZE = 10;
    private const STALE_CLAIM_MINUTES = 30;

    private ?string $activeBatchLockName = null;

    private ?int $activeBatchConnectionId = null;

    private const LEAD_STATUSES = [
        'new_lead',
        'qualified',
        'site_visit_scheduled',
        'site_visit_completed',
        'booked',
    ];

    public function launch(Organization $org, int $campaignId): array
    {
        $campaign = $this->campaign($org, $campaignId);

        if ($campaign->status !== 'draft') {
            throw new RuntimeException('Only a draft campaign can be launched.');
        }

        $this->assertReady($org, $campaign);

        return $this->withBatchLock($org, $campaignId, function () use ($org, $campaignId) {
            $campaign = $this->campaign($org, $campaignId);

            if ($campaign->status !== 'draft') {
                throw new RuntimeException('The campaign is no longer a draft.');
            }

            $this->assertReady($org, $campaign);
            $recipients = $this->eligibleRecipients($org, $campaign);

            DB::transaction(function () use ($org, $campaign, $recipients) {
                $locked = DB::table('festive_whatsapp_campaigns')
                    ->where('org_id', $org->id)
                    ->where('id', $campaign->id)
                    ->lockForUpdate()
                    ->first();
    
                if (!$locked || $locked->status !== 'draft') {
                    throw new RuntimeException('The campaign is no longer a draft.');
                }
    
                foreach ($recipients as $recipient) {
                    DB::table('festive_whatsapp_campaign_executions')
                        ->insertOrIgnore([
                            'org_id' => $org->id,
                            'campaign_id' => $campaign->id,
                            'lead_id' => $recipient['lead']->id,
                            'lead_name_snapshot' => $recipient['lead']->name,
                            'lead_phone_snapshot' => $recipient['phone'],
                            'lead_status_snapshot' => $recipient['lead']->lead_status,
                            'conversation_id' => $recipient['conversation']->id,
                            'delivery_status' => 'pending',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
    
                $audienceCount = DB::table('leads')
                    ->where('org_id', $org->id)
                    ->whereIn('lead_status', $this->statuses($campaign))
                    ->count();
    
                $eligibleCount = DB::table('festive_whatsapp_campaign_executions')
                    ->where('org_id', $org->id)
                    ->where('campaign_id', $campaign->id)
                    ->count();
    
                DB::table('festive_whatsapp_campaigns')
                    ->where('org_id', $org->id)
                    ->where('id', $campaign->id)
                    ->update([
                        'status' => 'launching',
                        'audience_count' => $audienceCount,
                        'eligible_count' => $eligibleCount,
                        'launched_at' => now(),
                        'paused_at' => null,
                        'updated_at' => now(),
                    ]);
            });

            return $this->processBatchWithLock($org, $campaignId);
        });
    }

    public function continueBatch(Organization $org, int $campaignId): array
    {
        $campaign = $this->campaign($org, $campaignId);

        if (!in_array($campaign->status, ['launching', 'paused'], true)) {
            throw new RuntimeException('Only a launching or paused campaign can continue.');
        }

        $this->assertReady($org, $campaign);

        return $this->withBatchLock($org, $campaignId, function () use ($org, $campaignId) {
            DB::transaction(function () use ($org, $campaignId) {
                    $locked = DB::table('festive_whatsapp_campaigns')
                    ->where('org_id', $org->id)
                    ->where('id', $campaignId)
                    ->lockForUpdate()
                    ->first();
    
                if (!$locked || !in_array($locked->status, ['launching', 'paused'], true)) {
                    throw new RuntimeException('The campaign can no longer be continued.');
                }
    
                if ($locked->status === 'paused') {
                    DB::table('festive_whatsapp_campaigns')
                        ->where('org_id', $org->id)
                        ->where('id', $campaignId)
                        ->where('status', 'paused')
                        ->update([
                            'status' => 'launching',
                            'paused_at' => null,
                            'completed_at' => null,
                            'updated_at' => now(),
                        ]);
                }
            });

            return $this->processBatchWithLock($org, $campaignId);
        });
    }

    /**
     * Manually reconcile claims that have remained pending beyond the
     * recovery threshold. This never resets a claim or retries a send.
     *
     * Existing wamid, sent_at, claimed_at and inbox identifiers are retained.
     */
    public function reconcileStaleClaims(Organization $org, int $campaignId): array
    {
        return $this->withBatchLock($org, $campaignId, function () use ($org, $campaignId) {
            $cutoff = now()->subMinutes(self::STALE_CLAIM_MINUTES);

            $reconciled = DB::transaction(function () use ($org, $campaignId, $cutoff) {
                $campaign = DB::table('festive_whatsapp_campaigns')
                    ->where('org_id', $org->id)
                    ->where('id', $campaignId)
                    ->lockForUpdate()
                    ->first();

                if (!$campaign) {
                    throw new RuntimeException('Campaign not found.');
                }

                if (!in_array($campaign->status, ['launching', 'paused'], true)) {
                    throw new RuntimeException(
                        'Only a launching or paused campaign can reconcile stale claims.'
                    );
                }

                return DB::table('festive_whatsapp_campaign_executions')
                    ->where('org_id', $org->id)
                    ->where('campaign_id', $campaignId)
                    ->where('delivery_status', 'pending')
                    ->whereNotNull('claimed_at')
                    ->where('claimed_at', '<=', $cutoff)
                    ->update([
                        'delivery_status' => 'unknown',
                        'error_message' =>
                            'The execution claim exceeded the 30-minute recovery threshold. ' .
                            'Provider outcome must be checked manually; automatic retry is disabled.',
                        'updated_at' => now(),
                    ]);
            });

            $this->recalculate($org->id, $campaignId);
            $this->completeIfFinished($org->id, $campaignId);

            return [
                'reconciled' => (int) $reconciled,
                'threshold_minutes' => self::STALE_CLAIM_MINUTES,
            ];
        });
    }

    public function pause(Organization $org, int $campaignId): void
    {
        DB::transaction(function () use ($org, $campaignId) {
            $campaign = DB::table('festive_whatsapp_campaigns')
                ->where('org_id', $org->id)
                ->where('id', $campaignId)
                ->lockForUpdate()
                ->first();

            if (!$campaign) {
                throw new RuntimeException('Campaign not found.');
            }

            if ($campaign->status !== 'launching') {
                throw new RuntimeException('Only a launching campaign can be paused.');
            }

            DB::table('festive_whatsapp_campaigns')
                ->where('org_id', $org->id)
                ->where('id', $campaignId)
                ->update([
                    'status' => 'paused',
                    'paused_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }

    private function withBatchLock(Organization $org, int $campaignId, callable $callback): array
    {
        $connection = DB::connection();
        $lockName = 'festive_batch_' . substr(
            hash('sha256', $org->id . ':' . $campaignId),
            0,
            48
        );

        $lock = $connection->selectOne(
            'SELECT GET_LOCK(?, 0) AS acquired, CONNECTION_ID() AS connection_id',
            [$lockName],
            false
        );

        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException(
                'Another batch is already running for this campaign. Please wait before continuing.'
            );
        }

        $originalConnectionId = (int) ($lock->connection_id ?? 0);

        $this->activeBatchLockName = $lockName;
        $this->activeBatchConnectionId = $originalConnectionId;

        try {
            $this->assertBatchLockHeld();

            return $callback();
        } finally {
            try {
                $state = $connection->selectOne(
                    'SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(?) AS lock_owner',
                    [$lockName],
                    false
                );

                $currentConnectionId = (int) ($state->connection_id ?? 0);
                $lockOwner = (int) ($state->lock_owner ?? 0);

                if (
                    !$originalConnectionId ||
                    $currentConnectionId !== $originalConnectionId ||
                    $lockOwner !== $originalConnectionId
                ) {
                    Log::critical('Festive campaign lock was lost or the database session changed; release was not attempted.', [
                        'org_id' => $org->id,
                        'campaign_id' => $campaignId,
                        'original_connection_id' => $originalConnectionId,
                        'current_connection_id' => $currentConnectionId,
                        'lock_owner' => $lockOwner,
                    ]);
                } else {
                    $released = $connection->selectOne(
                        'SELECT RELEASE_LOCK(?) AS released',
                        [$lockName],
                        false
                    );

                    if ((int) ($released->released ?? 0) !== 1) {
                        Log::critical('Festive campaign batch lock was not confirmed released.', [
                            'org_id' => $org->id,
                            'campaign_id' => $campaignId,
                        ]);
                    }
                }
            } catch (Throwable $e) {
                Log::critical('Unable to release festive campaign batch lock.', [
                    'org_id' => $org->id,
                    'campaign_id' => $campaignId,
                    'exception_class' => get_class($e),
                ]);
            } finally {
                $this->activeBatchLockName = null;
                $this->activeBatchConnectionId = null;
            }
        }
    }

    private function assertBatchLockHeld(): void
    {
        if (!$this->activeBatchLockName || !$this->activeBatchConnectionId) {
            throw new FestiveBatchLockLostException(
                'Campaign batch lock context is missing. Stop and reconcile before continuing.'
            );
        }

        $state = DB::connection()->selectOne(
            'SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(?) AS lock_owner',
            [$this->activeBatchLockName],
            false
        );

        $currentConnectionId = (int) ($state->connection_id ?? 0);
        $lockOwner = (int) ($state->lock_owner ?? 0);

        if (
            $currentConnectionId !== $this->activeBatchConnectionId ||
            $lockOwner !== $this->activeBatchConnectionId
        ) {
            throw new FestiveBatchLockLostException(
                'Database session changed or campaign lock ownership was lost. Stop and reconcile before continuing.'
            );
        }
    }

    private function processBatchWithLock(Organization $org, int $campaignId): array
    {
        $processed = 0;
        $sent = 0;
        $unknown = 0;
        $skipped = 0;
        $failed = 0;

        for ($i = 0; $i < self::BATCH_SIZE; $i++) {
            $this->assertBatchLockHeld();

            $claim = $this->claimNext($org, $campaignId);

            if (!$claim) {
                break;
            }

            $this->assertBatchLockHeld();
            $processed++;

            try {
                $this->sendClaimed($org, $campaignId, $claim);
                $sent++;
            } catch (FestiveBatchLockLostException $e) {
                // Keep any claimed execution untouched. It must not be retried.
                throw $e;
            } catch (FestiveSkippedException $e) {
                $this->finishExecution(
                    $org->id,
                    $claim->id,
                    'skipped',
                    $e->getMessage()
                );
                $skipped++;
            } catch (FestiveDefiniteFailureException $e) {
                $this->finishExecution(
                    $org->id,
                    $claim->id,
                    'failed',
                    $e->getMessage()
                );
                $failed++;
            } catch (Throwable $e) {
                // Provider timeouts and unexpected exceptions are ambiguous.
                // Never release the claim or automatically retry it.
                $this->finishExecution(
                    $org->id,
                    $claim->id,
                    'unknown',
                    'The send result is uncertain. Automatic retry is disabled.'
                );

                Log::critical('Festive campaign send outcome is unknown.', [
                    'org_id' => $org->id,
                    'campaign_id' => $campaignId,
                    'execution_id' => $claim->id,
                    'exception_class' => get_class($e),
                ]);

                $unknown++;
            }
        }

        $this->recalculate($org->id, $campaignId);
        $this->completeIfFinished($org->id, $campaignId);

        return [
            'processed' => $processed,
            'sent' => $sent,
            'failed' => $failed,
            'unknown' => $unknown,
            'skipped' => $skipped,
            'batch_size' => self::BATCH_SIZE,
        ];
    }

    private function claimNext(Organization $org, int $campaignId): ?object
    {
        return DB::transaction(function () use ($org, $campaignId) {
            $campaign = DB::table('festive_whatsapp_campaigns')
                ->where('org_id', $org->id)
                ->where('id', $campaignId)
                ->lockForUpdate()
                ->first();

            if (!$campaign || $campaign->status !== 'launching') {
                return null;
            }

            $execution = DB::table('festive_whatsapp_campaign_executions')
                ->where('org_id', $org->id)
                ->where('campaign_id', $campaignId)
                ->where('delivery_status', 'pending')
                ->whereNull('claimed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (!$execution) {
                return null;
            }

            $updated = DB::table('festive_whatsapp_campaign_executions')
                ->where('org_id', $org->id)
                ->where('id', $execution->id)
                ->where('delivery_status', 'pending')
                ->whereNull('claimed_at')
                ->update([
                    'claimed_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($updated !== 1) {
                return null;
            }

            return DB::table('festive_whatsapp_campaign_executions')
                ->where('org_id', $org->id)
                ->where('id', $execution->id)
                ->first();
        });
    }

    private function sendClaimed(
        Organization $org,
        int $campaignId,
        object $execution
    ): void {
        $campaign = $this->campaign($org, $campaignId);

        if ($campaign->status !== 'launching') {
            throw new FestiveSkippedException('Campaign was paused before this recipient was sent.');
        }

        $this->assertReady($org, $campaign);

        $lead = DB::table('leads')
            ->where('org_id', $org->id)
            ->where('id', $execution->lead_id)
            ->first(['id', 'name', 'phone', 'lead_status']);

        if (
            !$lead ||
            !in_array($lead->lead_status, self::LEAD_STATUSES, true) ||
            !in_array($lead->lead_status, $this->statuses($campaign), true)
        ) {
            throw new FestiveSkippedException('Lead is no longer in a selected campaign status.');
        }

        $phone = app(WhatsappPhoneNumberService::class)
            ->normalizeLeadPhone($lead->phone);

        if (!$phone || !hash_equals((string) $execution->lead_phone_snapshot, $phone)) {
            throw new FestiveSkippedException('Lead phone is invalid or has changed since launch.');
        }

        $conversation = WhatsappConversation::query()
            ->where('org_id', $org->id)
            ->whereKey($execution->conversation_id)
            ->where('wa_id', substr($phone, 1))
            ->where('customer_opted_in', true)
            ->first();

        if (!$conversation) {
            throw new FestiveSkippedException('An opted-in WhatsApp conversation is no longer available.');
        }

        if (!app(WhatsappPhoneNumberService::class)
            ->hasVerifiedWhatsAppIdConsent((int) $org->id, (string) $conversation->wa_id)) {
            throw new FestiveSkippedException('Verified WhatsApp consent is no longer valid.');
        }

        $template = $this->approvedTemplate($org, $campaign);
        $components = $this->templatePayloadComponents($campaign, $template);

        $config = $org->whatsapp_config ?? [];
        if (
            !is_array($config) ||
            empty($config['access_token']) ||
            empty($config['phone_number_id']) ||
            !preg_match('/^\d+$/', (string) ($config['phone_number_id'] ?? ''))
        ) {
            throw new FestiveDefiniteFailureException('WhatsApp Cloud API credentials are not configured.');
        }

        $version = $config['graph_api_version'] ?? 'v23.0';
        if (!preg_match('/^v\d+\.\d+$/', (string) $version)) {
            throw new FestiveDefiniteFailureException('WhatsApp Graph API version is invalid.');
        }

        $headerMediaId = null;
        $media = null;

        if (in_array($campaign->campaign_type, ['image', 'video'], true)) {
            $media = $this->uploadCampaignMedia($org, $campaign, $config, $version);
            $headerMediaId = $media;
            $components[] = [
                'type' => 'header',
                'parameters' => [[
                    'type' => $campaign->campaign_type,
                    $campaign->campaign_type => ['id' => $headerMediaId],
                ]],
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $conversation->wa_id,
            'type' => 'template',
            'template' => [
                'name' => $campaign->template_name,
                'language' => ['code' => $campaign->template_language],
            ],
        ];

        if ($components) {
            $payload['template']['components'] = $components;
        }

        // Confirm the original MySQL session still owns the campaign lock
        // immediately before making the provider request.
        $this->assertBatchLockHeld();

        // Last local eligibility check before making the provider request.
        $this->assertStillSendable($org, $campaignId, $execution->id, $conversation->id, $phone);

        $this->assertBatchLockHeld();

        try {
            $response = Http::connectTimeout(10)
                ->timeout(30)
                ->withToken($config['access_token'])
                ->acceptJson()
                ->post(
                    'https://graph.facebook.com/' . $version . '/'
                        . $config['phone_number_id'] . '/messages',
                    $payload
                );
        } catch (Throwable $e) {
            throw $e;
        }

        if (!$response->successful()) {
            $httpStatus = $response->status();

            // Only explicit 4xx rejections (except timeout/rate-limit) are
            // treated as definite failures. Server errors and ambiguous
            // responses must never cause an automatic resend.
            if (
                $httpStatus >= 400 &&
                $httpStatus < 500 &&
                !in_array($httpStatus, [408, 429], true)
            ) {
                throw new FestiveDefiniteFailureException(
                    'Meta explicitly rejected the message request (HTTP ' . $httpStatus . ').'
                );
            }

            throw new RuntimeException(
                'Meta returned an ambiguous response (HTTP ' . $httpStatus . '). Automatic retry is disabled.'
            );
        }

        $wamid = $response->json('messages.0.id');

        if (!is_string($wamid) || trim($wamid) === '') {
            throw new RuntimeException('Meta response did not contain a message reference.');
        }

        $wamid = trim($wamid);

        // Persist provider acceptance before creating the local inbox message.
        // If this checkpoint fails, retain the provider wamid in critical logs.
        try {
            DB::transaction(function () use ($org, $campaignId, $execution, $wamid) {
                $updated = DB::table('festive_whatsapp_campaign_executions')
                    ->where('org_id', $org->id)
                    ->where('campaign_id', $campaignId)
                    ->where('id', $execution->id)
                    ->where('delivery_status', 'pending')
                    ->whereNotNull('claimed_at')
                    ->whereNull('wamid')
                    ->update([
                        'wamid' => $wamid,
                        'sent_at' => now(),
                        'delivery_status' => 'sent',
                        'updated_at' => now(),
                    ]);

                if ($updated !== 1) {
                    throw new RuntimeException(
                        'Provider accepted the message but the execution checkpoint failed.'
                    );
                }
            });
        } catch (Throwable $e) {
            Log::critical('Meta accepted festive campaign message but execution checkpoint failed. No resend permitted.', [
                'org_id' => $org->id,
                'campaign_id' => $campaignId,
                'execution_id' => $execution->id,
                'wamid' => $wamid,
                'exception_class' => get_class($e),
            ]);

            throw $e;
        }

        try {
            $message = app(WhatsappMessageStatusService::class)->createOutboundMessage($org, [
                'org_id' => $org->id,
                'conversation_id' => $conversation->id,
                'wamid' => $wamid,
                'direction' => 'outbound',
                'type' => 'template',
                'media_id' => $headerMediaId,
                'mime_type' => $campaign->media_mime_type,
                'file_name' => $campaign->media_original_name,
                'template_name' => $campaign->template_name,
                'status' => 'sent',
                'sent_at' => now(),
                'sent_by' => null,
                'raw_payload' => $response->json(),
            ]);

            $conversation->update([
                'last_message_at' => now(),
                'status' => 'open',
            ]);

            DB::table('festive_whatsapp_campaign_executions')
                ->where('org_id', $org->id)
                ->where('id', $execution->id)
                ->update([
                    'whatsapp_message_id' => $message->id,
                    'updated_at' => now(),
                ]);
        } catch (Throwable $e) {
            Log::critical('Festive message accepted but inbox persistence failed. No resend permitted.', [
                'org_id' => $org->id,
                'campaign_id' => $campaignId,
                'execution_id' => $execution->id,
                'wamid' => $wamid,
                'exception_class' => get_class($e),
            ]);
        }
    }

    private function assertStillSendable(
        Organization $org,
        int $campaignId,
        int $executionId,
        int $conversationId,
        string $expectedPhone
    ): void {
        $campaign = DB::table('festive_whatsapp_campaigns')
            ->where('org_id', $org->id)
            ->where('id', $campaignId)
            ->first();

        if (!$campaign || $campaign->status !== 'launching') {
            throw new FestiveSkippedException('Campaign is no longer launching.');
        }

        $execution = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $org->id)
            ->where('campaign_id', $campaignId)
            ->where('id', $executionId)
            ->where('delivery_status', 'pending')
            ->whereNotNull('claimed_at')
            ->first();

        if (!$execution) {
            throw new FestiveSkippedException('Execution is no longer eligible for sending.');
        }

        $conversation = WhatsappConversation::query()
            ->where('org_id', $org->id)
            ->whereKey($conversationId)
            ->where('customer_opted_in', true)
            ->first();

        if (
            !$conversation ||
            !hash_equals($expectedPhone, '+' . (string) $conversation->wa_id) ||
            !app(WhatsappPhoneNumberService::class)
                ->hasVerifiedWhatsAppIdConsent((int) $org->id, (string) $conversation->wa_id)
        ) {
            throw new FestiveSkippedException('WhatsApp opt-in or verified consent is no longer valid.');
        }

        $this->assertReady($org, $campaign);
    }

    private function assertReady(Organization $org, object $campaign): void
    {
        $entitlements = app(OrganizationEntitlementService::class);

        if (
            !$entitlements->allows($org, 'festive_whatsapp_campaigns') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            throw new RuntimeException('AUTOLEAD PRO and the WhatsApp service switch are required.');
        }

        $this->approvedTemplate($org, $campaign);
    }

    private function approvedTemplate(Organization $org, object $campaign): object
    {
        if (
            !is_string($campaign->template_name) ||
            !preg_match('/^[a-zA-Z0-9_]+$/', $campaign->template_name) ||
            !preg_match('/^[a-zA-Z0-9_-]+$/', (string) $campaign->template_language)
        ) {
            throw new RuntimeException('Set an exact approved marketing template name and language first.');
        }

        $template = DB::table('whatsapp_message_templates')
            ->where('org_id', $org->id)
            ->where('name', $campaign->template_name)
            ->where('language', $campaign->template_language)
            ->where('status', 'approved')
            ->where('category', 'marketing')
            ->first(['name', 'language', 'status', 'category', 'components']);

        if (!$template) {
            throw new RuntimeException('The exact tenant marketing template is not synced and approved.');
        }

        $decoded = is_string($template->components)
            ? json_decode($template->components, true)
            : $template->components;

        if (!is_array($decoded)) {
            throw new RuntimeException('Approved template component data is invalid.');
        }

        return (object) [
            'name' => $template->name,
            'language' => $template->language,
            'components' => $decoded,
        ];
    }

    private function templatePayloadComponents(object $campaign, object $template): array
    {
        if (!array_is_list($template->components)) {
            throw new RuntimeException('Approved template components must be a valid list.');
        }

        $headers = [];
        $bodyCount = 0;
        $bodyText = null;

        $rawVariables = $campaign->template_variables;
        $variables = json_decode((string) $rawVariables, true);

        if ($rawVariables !== null && $rawVariables !== '' && !is_array($variables)) {
            throw new RuntimeException('Campaign template variables are invalid.');
        }

        $variables = is_array($variables) ? array_values($variables) : [];

        foreach ($template->components as $component) {
            if (!is_array($component)) {
                throw new RuntimeException('Template component data is invalid.');
            }

            $type = strtoupper((string) ($component['type'] ?? ''));

            if ($type === 'HEADER') {
                $headers[] = strtoupper((string) ($component['format'] ?? ''));
            } elseif ($type === 'BODY') {
                $bodyCount++;

                if (!isset($component['text']) || !is_string($component['text'])) {
                    throw new RuntimeException('Approved template body text is missing or invalid.');
                }

                $bodyText = $component['text'];
            } else {
                throw new RuntimeException(
                    'This campaign sender supports only approved header and body template components.'
                );
            }
        }

        if ($bodyCount !== 1) {
            throw new RuntimeException('The approved template must contain exactly one body component.');
        }

        $expectedHeader = match ($campaign->campaign_type) {
            'text' => [],
            'image' => ['IMAGE'],
            'video' => ['VIDEO'],
            default => throw new RuntimeException('Unsupported campaign message type.'),
        };

        if ($headers !== $expectedHeader) {
            throw new RuntimeException('Campaign format does not match the approved template header.');
        }

        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $bodyText, $matches);

        $withoutValidPlaceholders = preg_replace('/\{\{\s*\d+\s*\}\}/', '', $bodyText);

        if (
            !is_string($withoutValidPlaceholders) ||
            str_contains($withoutValidPlaceholders, '{{') ||
            str_contains($withoutValidPlaceholders, '}}')
        ) {
            throw new RuntimeException('Template body contains an unsupported placeholder format.');
        }

        $indexes = array_map('intval', $matches[1] ?? []);
        $uniqueIndexes = array_values(array_unique($indexes));
        sort($uniqueIndexes);

        $expectedIndexes = $uniqueIndexes
            ? range(1, count($uniqueIndexes))
            : [];

        if ($uniqueIndexes !== $expectedIndexes || count($variables) !== count($uniqueIndexes)) {
            throw new RuntimeException('Template body placeholders and supplied variables do not match.');
        }

        $components = [];

        if ($variables) {
            $parameters = [];

            foreach ($variables as $value) {
                if (!is_string($value) || trim($value) === '') {
                    throw new RuntimeException('Template variable values must be non-empty text.');
                }

                $parameters[] = [
                    'type' => 'text',
                    'text' => trim($value),
                ];
            }

            $components[] = [
                'type' => 'body',
                'parameters' => $parameters,
            ];
        }

        return $components;
    }

    private function uploadCampaignMedia(
        Organization $org,
        object $campaign,
        array $config,
        string $version
    ): string {
        $type = (string) $campaign->campaign_type;

        $rules = [
            'image' => [
                'extensions' => ['jpg', 'jpeg', 'png'],
                'mimes' => ['image/jpeg', 'image/png'],
                'max' => 5 * 1024 * 1024,
            ],
            'video' => [
                'extensions' => ['mp4'],
                'mimes' => ['video/mp4'],
                'max' => 25 * 1024 * 1024,
            ],
        ];

        if (!isset($rules[$type])) {
            throw new FestiveDefiniteFailureException('Unsupported campaign media type.');
        }

        $prefix = 'whatsapp-festive-campaigns/org_' . $org->id
            . '/campaign_' . $campaign->id . '/';

        $path = (string) $campaign->media_path;
        $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';

        if (
            $relative === '' ||
            str_contains($relative, '..') ||
            str_contains($relative, '\\') ||
            !preg_match('/^[a-f0-9-]{36}\.(jpg|jpeg|png|mp4)$/i', $relative)
        ) {
            throw new FestiveDefiniteFailureException('Campaign media path is invalid.');
        }

        $disk = Storage::disk('local');

        if (!$disk->exists($path)) {
            throw new FestiveDefiniteFailureException('Private campaign media is missing.');
        }

        $size = $disk->size($path);
        $mime = $disk->mimeType($path);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (
            $size < 1 ||
            $size !== (int) $campaign->media_size ||
            $size > $rules[$type]['max'] ||
            !in_array($extension, $rules[$type]['extensions'], true) ||
            !in_array($mime, $rules[$type]['mimes'], true) ||
            $mime !== $campaign->media_mime_type
        ) {
            throw new FestiveDefiniteFailureException('Campaign media failed integrity validation.');
        }

        $stream = $disk->readStream($path);

        if (!is_resource($stream)) {
            throw new FestiveDefiniteFailureException('Campaign media could not be opened.');
        }

        $fileName = basename((string) $campaign->media_original_name);
        $fileName = preg_replace('/[\x00-\x1F\x7F]/', '', $fileName);
        $fileName = substr((string) $fileName, 0, 240);

        if ($fileName === '') {
            fclose($stream);
            throw new FestiveDefiniteFailureException('Campaign media filename is invalid.');
        }

        try {
            $response = Http::connectTimeout(10)
                ->timeout(60)
                ->withToken($config['access_token'])
                ->acceptJson()
                ->attach('file', $stream, $fileName, ['Content-Type' => $mime])
                ->post(
                    'https://graph.facebook.com/' . $version . '/'
                        . $config['phone_number_id'] . '/media',
                    [
                        'messaging_product' => 'whatsapp',
                        'type' => $mime,
                    ]
                );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (!$response->successful()) {
            $httpStatus = $response->status();

            if (
                $httpStatus >= 400 &&
                $httpStatus < 500 &&
                !in_array($httpStatus, [408, 429], true)
            ) {
                throw new FestiveDefiniteFailureException(
                    'Meta explicitly rejected the campaign media upload (HTTP ' . $httpStatus . ').'
                );
            }

            throw new RuntimeException(
                'Campaign media upload returned an ambiguous response (HTTP ' . $httpStatus . '). Automatic retry is disabled.'
            );
        }

        $mediaId = $response->json('id');

        if (!is_string($mediaId) || trim($mediaId) === '') {
            throw new RuntimeException('Meta media upload response was uncertain.');
        }

        return trim($mediaId);
    }

    private function eligibleRecipients(Organization $org, object $campaign): array
    {
        $statuses = $this->statuses($campaign);

        if (!$statuses) {
            throw new RuntimeException('Campaign has no valid selected lead statuses.');
        }

        $leads = DB::table('leads')
            ->where('org_id', $org->id)
            ->whereIn('lead_status', $statuses)
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'lead_status']);

        $phones = app(WhatsappPhoneNumberService::class);
        $seen = [];
        $recipients = [];

        foreach ($leads as $lead) {
            $phone = $phones->normalizeLeadPhone($lead->phone);

            if (!$phone || isset($seen[$phone])) {
                continue;
            }

            $seen[$phone] = true;
            $waId = substr($phone, 1);

            $conversation = WhatsappConversation::query()
                ->where('org_id', $org->id)
                ->where('wa_id', $waId)
                ->where('customer_opted_in', true)
                ->first();

            if (!$conversation) {
                continue;
            }

            if (!$phones->hasVerifiedWhatsAppIdConsent((int) $org->id, $waId)) {
                continue;
            }

            $recipients[] = [
                'lead' => $lead,
                'phone' => $phone,
                'conversation' => $conversation,
            ];
        }

        return $recipients;
    }

    private function statuses(object $campaign): array
    {
        $raw = json_decode((string) $campaign->lead_statuses, true);

        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_intersect($raw, self::LEAD_STATUSES)));
    }

    private function campaign(Organization $org, int $campaignId): object
    {
        $campaign = DB::table('festive_whatsapp_campaigns')
            ->where('org_id', $org->id)
            ->where('id', $campaignId)
            ->first();

        if (!$campaign) {
            throw new RuntimeException('Campaign not found.');
        }

        return $campaign;
    }

    private function finishExecution(
        int $orgId,
        int $executionId,
        string $status,
        string $reason
    ): void {
        DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('id', $executionId)
            ->where('delivery_status', 'pending')
            ->whereNotNull('claimed_at')
            ->update([
                'delivery_status' => $status,
                'error_message' => $reason,
                'updated_at' => now(),
            ]);
    }

    private function recalculate(int $orgId, int $campaignId): void
    {
        $rows = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('campaign_id', $campaignId);

        $counts = [
            'sent_count' => (clone $rows)->whereNotNull('sent_at')->count(),
            'delivered_count' => (clone $rows)->where('delivery_status', 'delivered')->count(),
            'failed_count' => (clone $rows)->where('delivery_status', 'failed')->count(),
            'unknown_count' => (clone $rows)->where('delivery_status', 'unknown')->count(),
            'replied_count' => (clone $rows)->whereNotNull('replied_at')->count(),
        ];

        DB::table('festive_whatsapp_campaigns')
            ->where('org_id', $orgId)
            ->where('id', $campaignId)
            ->update($counts + ['updated_at' => now()]);
    }

    private function completeIfFinished(int $orgId, int $campaignId): void
    {
        $pending = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('campaign_id', $campaignId)
            ->where('delivery_status', 'pending')
            ->whereNull('claimed_at')
            ->exists();

        $claimed = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('campaign_id', $campaignId)
            ->where('delivery_status', 'pending')
            ->whereNotNull('claimed_at')
            ->exists();

        if (!$pending && !$claimed) {
            DB::table('festive_whatsapp_campaigns')
                ->where('org_id', $orgId)
                ->where('id', $campaignId)
                ->where('status', 'launching')
                ->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'updated_at' => now(),
                ]);
        }
    }
}

class FestiveSkippedException extends RuntimeException {}
class FestiveDefiniteFailureException extends RuntimeException {}
class FestiveBatchLockLostException extends RuntimeException {}
