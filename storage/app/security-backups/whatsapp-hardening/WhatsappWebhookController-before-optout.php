<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\Lead;
use App\Services\WhatsappCloudService;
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

        if (
            !$wa->verifySignature(
                $raw,
                $r->header('X-Hub-Signature-256'),
                $config['app_secret'] ?? null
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

                    $waId = (string) ($message['from'] ?? '');
                    $wamid = (string) ($message['id'] ?? '');

                    if (
                        $waId === '' ||
                        !preg_match('/^\d{7,20}$/', $waId) ||
                        $wamid === ''
                    ) {
                        continue;
                    }

                    $contact = collect($value['contacts'] ?? [])
                        ->firstWhere('wa_id', $waId);

                    $name = $contact['profile']['name'] ?? null;

                    $digits = substr(
                        preg_replace('/\D/', '', $waId),
                        -10
                    );

                    $lead = null;

                    if ($digits !== '') {
                        $lead = Lead::query()
                            ->where('org_id', $org->id)
                            ->whereRaw(
                                "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-',''),'(',''),10) = ?",
                                [$digits]
                            )
                            ->latest()
                            ->first();
                    }

                    try {
                        $result = DB::transaction(function () use (
                            $org,
                            $waId,
                            $wamid,
                            $name,
                            $lead,
                            $message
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

                            WhatsappMessage::create([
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

                            $conversation->update([
                                'customer_name' => $name ?: $conversation->customer_name,
                                'last_message_at' => now(),
                                'last_customer_message_at' => now(),
                                'unread_count' => ($conversation->unread_count ?? 0) + 1,
                                'status' => $conversation->status === 'resolved'
                                    ? 'open'
                                    : $conversation->status,
                            ]);

                            return [
                                'created' => true,
                                'conversation_id' => $conversation->id,
                                'ai_enabled' => (bool) $conversation->ai_enabled,
                                'customer_opted_in' => (bool) $conversation->customer_opted_in,
                            ];
                        });

                        if (
                            $result['created'] &&
                            $result['ai_enabled'] &&
                            $result['customer_opted_in']
                        ) {
                            GenerateWhatsappAiReply::dispatch(
                                $org->id,
                                $result['conversation_id']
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

                    if ($statusWamid === '') {
                        continue;
                    }

                    $msg = WhatsappMessage::query()
                        ->where('wamid', $statusWamid)
                        ->where('org_id', $org->id)
                        ->first();

                    if (!$msg) {
                        continue;
                    }

                    $status = (string) ($statusUpdate['status'] ?? $msg->status);

                    $fields = ['status' => $status];

                    if ($status === 'delivered') {
                        $fields['delivered_at'] = now();
                    }

                    if ($status === 'read') {
                        $fields['read_at'] = now();
                    }

                    if ($status === 'failed') {
                        $fields['error_code'] =
                            $statusUpdate['errors'][0]['code'] ?? null;

                        $fields['error_message'] =
                            $statusUpdate['errors'][0]['title'] ?? null;
                    }

                    $msg->update($fields);
                }
            }
        }

        return response()->json(['received' => true]);
    }
}
