<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\Lead;
use App\Services\WhatsappCloudService;
use App\Services\WhatsappPhoneNumberService;
use App\Jobs\GenerateWhatsappAiReply;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;

class WhatsappWebhookController extends Controller
{
    public function verify(Request $r, string $slug)
    {
        $org = Organization::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        $config = $org->whatsapp_config ?? [];

        $mode = $r->query('hub_mode', $r->query('hub.mode'));
        $token = $r->query('hub_verify_token', $r->query('hub.verify_token'));
        $challenge = $r->query('hub_challenge', $r->query('hub.challenge'));

        if (
            $mode === 'subscribe' &&
            !empty($config['verify_token']) &&
            is_string($token) &&
            hash_equals((string) $config['verify_token'], $token)
        ) {
            return response((string) $challenge, 200)
                ->header('Content-Type', 'text/plain');
        }

        return response('Verification failed', 403);
    }

    public function receive(
        Request $r,
        string $slug,
        WhatsappCloudService $wa
    ) {
        $org = Organization::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        $raw = $r->getContent();
        $config = $org->whatsapp_config ?? [];

        $appSecret = (string) config('services.meta.app_secret');

        if (
            $appSecret === '' ||
            !$wa->verifySignature(
                $raw,
                $r->header('X-Hub-Signature-256'),
                $appSecret
            )
        ) {
            return response('Invalid signature', 401);
        }

        $payload = json_decode($raw, true);

        if (
            !is_array($payload) ||
            ($payload['object'] ?? null) !== 'whatsapp_business_account' ||
            !isset($payload['entry']) ||
            !is_array($payload['entry'])
        ) {
            return response('Invalid webhook payload', 400);
        }

        $configuredPhoneId = (string) ($config['phone_number_id'] ?? '');
        $configuredWabaId = (string) ($config['waba_id'] ?? '');

        if ($configuredPhoneId === '') {
            return response('WhatsApp integration is not configured', 403);
        }

        foreach ($payload['entry'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            // If a WABA ID is configured, enforce it as an additional boundary.
            if (
                $configuredWabaId !== '' &&
                (string) ($entry['id'] ?? '') !== $configuredWabaId
            ) {
                Log::warning('WhatsApp webhook WABA ownership mismatch.');
                continue;
            }

            foreach ($entry['changes'] ?? [] as $change) {
                if (!is_array($change) || ($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? [];

                if (!is_array($value)) {
                    continue;
                }

                // Never accept events for another organization's WhatsApp number.
                $eventPhoneId = (string) (
                    $value['metadata']['phone_number_id'] ?? ''
                );

                if (
                    $eventPhoneId === '' ||
                    !hash_equals($configuredPhoneId, $eventPhoneId)
                ) {
                    Log::warning('WhatsApp webhook phone ownership mismatch.');
                    continue;
                }

                foreach ($value['messages'] ?? [] as $message) {
                    if (!is_array($message)) {
                        continue;
                    }

                    $waId = trim((string) ($message['from'] ?? ''));
                    $wamid = trim((string) ($message['id'] ?? ''));
                    $phoneService = app(WhatsappPhoneNumberService::class);
                    $canonicalWaPhone = $phoneService->normalizeWhatsAppId($waId);

                    if ($canonicalWaPhone === null || $wamid === '') {
                        continue;
                    }

                    $contact = collect($value['contacts'] ?? [])
                        ->firstWhere('wa_id', $waId);

                    $name = $contact['profile']['name'] ?? null;

                    $lead = null;
                    $waDigits = $waId;
                    $localDigits = strlen($waDigits) > 10
                        ? substr($waDigits, -10)
                        : $waDigits;

                    // Candidate retrieval may use the local number, but identity
                    // is accepted only after exact canonical E.164 comparison.
                    $candidates = Lead::query()
                        ->where('org_id', $org->id)
                        ->whereNotNull('phone')
                        ->whereRaw(
                            "REGEXP_REPLACE(phone, '[^0-9]', '') IN (?, ?)",
                            [$waDigits, $localDigits]
                        )
                        ->latest()
                        ->limit(50)
                        ->get();

                    $lead = $candidates->first(
                        fn ($candidate) =>
                            $phoneService->normalizeLeadPhone($candidate->phone)
                                === $canonicalWaPhone
                    );

                    try {
                        $result = DB::transaction(function () use (
                            $org,
                            $waId,
                            $wamid,
                            $name,
                            $lead,
                            $message,
                            $canonicalWaPhone
                        ) {
                            $conversation = WhatsappConversation::firstOrCreate(
                                [
                                    'org_id' => $org->id,
                                    'wa_id' => $waId,
                                ],
                                [
                                    'lead_id' => $lead?->id,
                                    'customer_name' => $name,
                                    'status' => 'open',
                                ]
                            );

                            // Serialize inbound STOP and consent updates with outbound sends.
                            $conversation = WhatsappConversation::query()
                                ->where('org_id', $org->id)
                                ->whereKey($conversation->id)
                                ->lockForUpdate()
                                ->firstOrFail();

                            // Global WAMID uniqueness is preserved. Never attach
                            // an existing message to a different tenant/conversation.
                            $existing = WhatsappMessage::query()
                                ->where('wamid', $wamid)
                                ->first();

                            if ($existing) {
                                if (
                                    (int) $existing->org_id !== (int) $org->id ||
                                    (int) $existing->conversation_id !== (int) $conversation->id
                                ) {
                                    Log::critical(
                                        'WhatsApp message ID collision across tenant boundaries.'
                                    );
                                }

                                return [
                                    'created' => false,
                                    'conversation_id' => $conversation->id,
                                    'ai_enabled' => false,
                                    'customer_opted_in' => false,
                                ];
                            }

                            if (!$conversation->lead_id && $lead) {
                                $conversation->update([
                                    'lead_id' => $lead->id,
                                ]);
                            }

                            $type = (string) ($message['type'] ?? 'unknown');

                            $body = $message[$type]['text']['body']
                                ?? $message['text']['body']
                                ?? $message[$type]['caption']
                                ?? null;

                            $media = $message[$type]['id'] ?? null;

                            $normalizedBody = strtoupper(trim((string) $body));
                            $normalizedBody = preg_replace('/\\s+/', ' ', $normalizedBody);
                            $isOptOut = in_array($normalizedBody, [
                                'STOP', 'STOP ALL', 'UNSUBSCRIBE', 'CANCEL',
                                'END', 'QUIT', 'REMOVE', 'OPT OUT', 'OPT-OUT',
                            ], true);

                            if ($isOptOut) {
                                $consentExists = DB::table('whatsapp_consents')
                                    ->where('org_id', $org->id)
                                    ->where('phone', $canonicalWaPhone)
                                    ->exists();

                                if ($consentExists) {
                                    DB::table('whatsapp_consents')
                                        ->where('org_id', $org->id)
                                        ->where('phone', $canonicalWaPhone)
                                        ->update([
                                            'status' => 'opted_out',
                                            'source' => 'whatsapp_keyword',
                                            'opted_out_at' => now(),
                                            'updated_at' => now(),
                                        ]);
                                } else {
                                    DB::table('whatsapp_consents')->insert([
                                        'org_id' => $org->id,
                                        'phone' => $canonicalWaPhone,
                                        'status' => 'opted_out',
                                        'source' => 'whatsapp_keyword',
                                        'consented_at' => null,
                                        'opted_out_at' => now(),
                                        'created_at' => now(),
                                        'updated_at' => now(),
                                    ]);
                                }
                            }

                            $inboundMessage = WhatsappMessage::create([
                                'org_id' => $org->id,
                                'conversation_id' => $conversation->id,
                                'wamid' => $wamid,
                                'direction' => 'inbound',
                                'type' => $type,
                                'body' => $body,
                                'media_id' => $media,
                                'mime_type' => $message[$type]['mime_type'] ?? null,
                                'file_name' => $message[$type]['filename'] ?? null,
                                'status' => 'received',
                                'raw_payload' => $message,
                                'sent_at' => now(),
                            ]);

                            // Track the first inbound reply to the latest sent
                            // Festive & Offers campaign execution in this tenant.
                            if (
                                \Illuminate\Support\Facades\Schema::hasTable('festive_whatsapp_campaign_executions') &&
                                \Illuminate\Support\Facades\Schema::hasTable('festive_whatsapp_campaigns')
                            ) {
                                $execution = DB::table('festive_whatsapp_campaign_executions')
                                    ->where('org_id', $org->id)
                                    ->where('conversation_id', $conversation->id)
                                    ->whereNotNull('sent_at')
                                    ->whereNull('replied_at')
                                    ->orderByDesc('sent_at')
                                    ->orderByDesc('id')
                                    ->lockForUpdate()
                                    ->first();

                                if ($execution) {
                                    $replyRecorded = DB::table('festive_whatsapp_campaign_executions')
                                        ->where('org_id', $org->id)
                                        ->where('id', $execution->id)
                                        ->whereNull('replied_at')
                                        ->update([
                                            'replied_at' => now(),
                                            'updated_at' => now(),
                                        ]);

                                    if ($replyRecorded) {
                                        DB::table('festive_whatsapp_campaigns')
                                            ->where('org_id', $org->id)
                                            ->where('id', $execution->campaign_id)
                                            ->increment('replied_count');
                                    }
                                }
                            }

                            $verifiedConsent = app(WhatsappPhoneNumberService::class)
                                ->hasVerifiedWhatsAppIdConsent((int) $org->id, $waId);

                            $conversation->update([
                                'customer_opted_in' => $verifiedConsent,
                                'opted_in_at' => $verifiedConsent ? $conversation->opted_in_at : null,
                                'ai_enabled' => $isOptOut ? false : $conversation->ai_enabled,
                                'customer_name' => $name ?: $conversation->customer_name,
                                'last_message_at' => now(),
                                'last_customer_message_at' => now(),
                                'unread_count' => ($conversation->unread_count ?? 0) + 1,
                                'status' => $conversation->status === 'resolved'
                                    ? 'open'
                                    : $conversation->status,
                            ]);

                            // Explicit STOP immediately terminates this lead's
                            // active WhatsApp journey enrollments in this tenant.
                            if ($isOptOut && $conversation->lead_id) {
                                $enrollmentIds = DB::table('automation_enrollments')
                                    ->where('org_id', $org->id)
                                    ->where('lead_id', $conversation->lead_id)
                                    ->where('status', 'active')
                                    ->lockForUpdate()
                                    ->pluck('id');

                                if ($enrollmentIds->isNotEmpty()) {
                                    DB::table('automation_step_executions')
                                        ->where('org_id', $org->id)
                                        ->whereIn('enrollment_id', $enrollmentIds)
                                        ->where('status', 'pending')
                                        ->update([
                                            'status' => 'skipped',
                                            'executed_at' => now(),
                                            'error_message' => 'Customer opted out of WhatsApp messages.',
                                            'updated_at' => now(),
                                        ]);

                                    DB::table('automation_enrollments')
                                        ->where('org_id', $org->id)
                                        ->whereIn('id', $enrollmentIds)
                                        ->where('status', 'active')
                                        ->update([
                                            'status' => 'stopped',
                                            'stopped_at' => now(),
                                            'stop_reason' => 'Customer opted out of WhatsApp messages.',
                                            'next_run_at' => null,
                                            'updated_at' => now(),
                                        ]);
                                }
                            }

                            return [
                                'created' => true,
                                'message_id' => $inboundMessage->id,
                                'conversation_id' => $conversation->id,
                                'ai_enabled' => (bool) $conversation->ai_enabled,
                                'customer_opted_in' => $verifiedConsent && !$isOptOut,
                            ];
                        });

                        if (
                            $result['created'] &&
                            $result['ai_enabled'] &&
                            $result['customer_opted_in']
                        ) {
                            GenerateWhatsappAiReply::dispatch(
                                $org->id,
                                $result['conversation_id'],
                                $result['message_id']
                            );
                        }
                    } catch (QueryException $e) {
                        // A concurrent webhook may have inserted the same WAMID.
                        $existing = WhatsappMessage::query()
                            ->where('wamid', $wamid)
                            ->first();

                        if (!$existing) {
                            throw $e;
                        }

                        if (
                            (int) $existing->org_id !== (int) $org->id
                        ) {
                            Log::critical(
                                'Concurrent WhatsApp message ID collision across tenants.'
                            );
                        }
                    }
                }

                foreach ($value['statuses'] ?? [] as $statusUpdate) {
                    if (!is_array($statusUpdate)) {
                        continue;
                    }

                    $statusWamid = (string) ($statusUpdate['id'] ?? '');

                    app(\App\Services\WhatsappMessageStatusService::class)
                        ->recordStatus($org, $statusWamid, $statusUpdate);
                }
            }
        }

        return response()->json(['received' => true]);
    }
}
