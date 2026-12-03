<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class WhatsappMessageStatusService
{
    private const RANK = [
        'sent' => 1,
        'delivered' => 2,
        'read' => 3,
    ];

    /**
     * Persist an outbound message and reconcile any early Meta status receipt.
     */
    public function createOutboundMessage(
        Organization $org,
        array $attributes
    ): WhatsappMessage {
        return DB::transaction(function () use ($org, $attributes) {
            $lockedOrg = Organization::query()
                ->whereKey($org->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrg) {
                throw new RuntimeException(
                    'Organization unavailable while saving WhatsApp message.'
                );
            }

            $message = WhatsappMessage::create($attributes);

            $pending = DB::table('whatsapp_pending_statuses')
                ->where('org_id', $lockedOrg->id)
                ->where('wamid', $message->wamid)
                ->lockForUpdate()
                ->first();

            if ($pending) {
                $this->applyStatus(
                    $message,
                    $pending->status,
                    [
                        'errors' => [
                            [
                                'code' => $pending->error_code,
                                'title' => $pending->error_message,
                            ],
                        ],
                    ],
                    $pending->delivered_at,
                    $pending->read_at
                );

                DB::table('whatsapp_pending_statuses')
                    ->where('org_id', $lockedOrg->id)
                    ->where('wamid', $message->wamid)
                    ->delete();

                $message->refresh();
            }

            $this->syncFestiveCampaignExecution(
                (int) $lockedOrg->id,
                (string) $message->wamid,
                $message
            );

            return $message;
        });
    }

    /**
     * Record a Meta status receipt, including receipts arriving before message save.
     */
    public function recordStatus(
        Organization $org,
        string $wamid,
        array $statusUpdate
    ): void {
        $status = (string) ($statusUpdate['status'] ?? '');

        if (
            $wamid === '' ||
            !in_array($status, ['sent', 'delivered', 'read', 'failed'], true)
        ) {
            return;
        }

        DB::transaction(function () use (
            $org,
            $wamid,
            $status,
            $statusUpdate
        ) {
            $lockedOrg = Organization::query()
                ->whereKey($org->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedOrg) {
                return;
            }

            $message = WhatsappMessage::query()
                ->where('org_id', $lockedOrg->id)
                ->where('wamid', $wamid)
                ->lockForUpdate()
                ->first();

            if ($message) {
                $providerTimestamp = $this->parseProviderTimestamp($statusUpdate);

                $this->applyStatus(
                    $message,
                    $status,
                    $statusUpdate,
                    in_array($status, ['delivered', 'read'], true) ? $providerTimestamp : null,
                    $status === 'read' ? $providerTimestamp : null
                );

                $this->syncFestiveCampaignExecution(
                    (int) $lockedOrg->id,
                    $wamid,
                    $message
                );

                return;
            }

            $pending = DB::table('whatsapp_pending_statuses')
                ->where('org_id', $lockedOrg->id)
                ->where('wamid', $wamid)
                ->lockForUpdate()
                ->first();

            $current = $pending ? (string) $pending->status : null;

            if (!$this->shouldApply($current, $status)) {
                return;
            }

            $now = now();
            $providerTimestamp = $this->parseProviderTimestamp($statusUpdate);

            $deliveredAt = $pending?->delivered_at;
            $readAt = $pending?->read_at;

            if ($status === 'delivered' && !$deliveredAt) {
                $deliveredAt = $providerTimestamp ?: $now;
            }

            if ($status === 'read') {
                if (!$deliveredAt) {
                    $deliveredAt = $providerTimestamp ?: $now;
                }

                if (!$readAt) {
                    $readAt = $providerTimestamp ?: $now;
                }
            }

            DB::table('whatsapp_pending_statuses')->updateOrInsert(
                [
                    'org_id' => $lockedOrg->id,
                    'wamid' => $wamid,
                ],
                [
                    'status' => $status,
                    'provider_timestamp' => $providerTimestamp
                        ?: ($pending->provider_timestamp ?? null),
                    'delivered_at' => $deliveredAt,
                    'read_at' => $readAt,
                    'error_code' => $status === 'failed'
                        ? ($statusUpdate['errors'][0]['code'] ?? null)
                        : ($pending->error_code ?? null),
                    'error_message' => $status === 'failed'
                        ? ($statusUpdate['errors'][0]['title'] ?? null)
                        : ($pending->error_message ?? null),
                    'raw_payload' => json_encode($statusUpdate),
                    'created_at' => $pending->created_at ?? $now,
                    'updated_at' => $now,
                ]
            );
        });
    }

    private function parseProviderTimestamp(array $statusUpdate): ?string
    {
        $rawTimestamp = $statusUpdate['timestamp'] ?? null;

        if (
            !is_int($rawTimestamp) &&
            !(is_string($rawTimestamp) && ctype_digit($rawTimestamp))
        ) {
            return null;
        }

        $timestamp = (int) $rawTimestamp;

        if ($timestamp < 946684800 || $timestamp > 4102444800) {
            return null;
        }

        return now()->setTimestamp($timestamp)->toDateTimeString();
    }

    private function applyStatus(
        WhatsappMessage $message,
        string $status,
        array $statusUpdate,
        $deliveredAt = null,
        $readAt = null
    ): void {
        if (!$this->shouldApply((string) $message->status, $status)) {
            return;
        }

        $fields = ['status' => $status];

        if (
            $status === 'delivered' &&
            !$message->delivered_at
        ) {
            $fields['delivered_at'] = $deliveredAt ?: now();
        }

        if ($status === 'read') {
            if (!$message->delivered_at) {
                $fields['delivered_at'] = $deliveredAt ?: $readAt ?: now();
            }

            if (!$message->read_at) {
                $fields['read_at'] = $readAt ?: now();
            }
        }

        if ($status === 'failed') {
            $fields['error_code'] =
                $statusUpdate['errors'][0]['code'] ?? null;
            $fields['error_message'] =
                $statusUpdate['errors'][0]['title'] ?? null;
        }

        $message->update($fields);
    }

    /**
     * Reconcile delivery receipts with a Festive & Offers execution.
     * This is deliberately guarded so existing WhatsApp webhooks continue
     * working before the campaign migration is deployed.
     */
    private function syncFestiveCampaignExecution(
        int $orgId,
        string $wamid,
        WhatsappMessage $message
    ): void {
        if (
            $wamid === '' ||
            !Schema::hasTable('festive_whatsapp_campaign_executions') ||
            !Schema::hasTable('festive_whatsapp_campaigns')
        ) {
            return;
        }

        $execution = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('wamid', $wamid)
            ->lockForUpdate()
            ->first();

        if (!$execution) {
            return;
        }

        $messageStatus = strtolower((string) $message->status);

        $nextStatus = match ($messageStatus) {
            'sent' => 'sent',
            'delivered', 'read' => 'delivered',
            'failed' => 'failed',
            default => null,
        };

        if ($nextStatus === null) {
            return;
        }

        $currentStatus = strtolower((string) $execution->delivery_status);

        // Preserve terminal failure and never downgrade a delivered execution.
        if (
            $currentStatus === 'failed' ||
            ($currentStatus === 'delivered' && $nextStatus !== 'delivered') ||
            ($currentStatus === 'failed' && $nextStatus !== 'failed')
        ) {
            return;
        }

        $fields = [
            'whatsapp_message_id' => $message->id,
            'updated_at' => now(),
        ];

        if ($currentStatus !== $nextStatus) {
            $fields['delivery_status'] = $nextStatus;
        }

        if ($nextStatus === 'delivered' && !$execution->delivered_at) {
            $fields['delivered_at'] = $message->delivered_at ?: now();
        }

        if ($nextStatus === 'failed' && !$execution->failed_at) {
            $fields['failed_at'] = now();
            $fields['error_code'] = $message->error_code;
            $fields['error_message'] = $message->error_message;
        }

        $changed = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('id', $execution->id)
            ->update($fields);

        if (!$changed) {
            return;
        }

        // Recalculate counters from execution rows; duplicate webhook receipts
        // therefore cannot inflate campaign totals.
        $campaignId = (int) $execution->campaign_id;

        $executions = DB::table('festive_whatsapp_campaign_executions')
            ->where('org_id', $orgId)
            ->where('campaign_id', $campaignId);

        $sentCount = (clone $executions)->whereNotNull('sent_at')->count();
        $deliveredCount = (clone $executions)->where('delivery_status', 'delivered')->count();
        $failedCount = (clone $executions)->where('delivery_status', 'failed')->count();
        $unknownCount = (clone $executions)->where('delivery_status', 'unknown')->count();

        DB::table('festive_whatsapp_campaigns')
            ->where('org_id', $orgId)
            ->where('id', $campaignId)
            ->update([
                'sent_count' => $sentCount,
                'delivered_count' => $deliveredCount,
                'failed_count' => $failedCount,
                'unknown_count' => $unknownCount,
                'updated_at' => now(),
            ]);
    }

    private function shouldApply(?string $current, string $incoming): bool
    {
        if ($current === null || $current === '') {
            return true;
        }

        // Preserve the existing terminal-failure and no-downgrade rules.
        if ($current === 'failed') {
            return false;
        }

        if (
            in_array($current, ['delivered', 'read'], true) &&
            in_array($incoming, ['sent', 'failed'], true)
        ) {
            return false;
        }

        if (
            isset(self::RANK[$current], self::RANK[$incoming]) &&
            self::RANK[$incoming] < self::RANK[$current]
        ) {
            return false;
        }

        return true;
    }
}
