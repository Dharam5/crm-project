<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class WhatsappCloudService
{
    private function config(Organization $org): array
    {
        $config = $org->whatsapp_config ?? [];

        return is_array($config) ? $config : [];
    }

    /**
     * Enforce tenant ownership before any external WhatsApp API request.
     */
    private function assertTenantOwnership(
        Organization $org,
        WhatsappConversation $conversation,
        ?int $userId = null
    ): void {
        if (!$org->exists || !$org->is_active) {
            throw new RuntimeException(
                'The organization is unavailable for WhatsApp messaging.'
            );
        }

        if (
            !$conversation->exists ||
            (int) $conversation->org_id !== (int) $org->id
        ) {
            throw new RuntimeException(
                'The WhatsApp conversation does not belong to this organization.'
            );
        }

        if (
            !is_string($conversation->wa_id) ||
            !preg_match('/^\d{7,20}$/', $conversation->wa_id)
        ) {
            throw new RuntimeException(
                'The WhatsApp recipient number is invalid.'
            );
        }

        if ($userId !== null) {
            $user = User::query()
                ->whereKey($userId)
                ->where('org_id', $org->id)
                ->where('is_super_admin', false)
                ->exists();

            if (!$user) {
                throw new RuntimeException(
                    'The sending user does not belong to this organization.'
                );
            }
        }
    }

    private function assertConfigured(array $config): void
    {
        if (
            empty($config['access_token']) ||
            empty($config['phone_number_id']) ||
            !preg_match('/^\d+$/', (string) $config['phone_number_id'])
        ) {
            throw new RuntimeException(
                'WhatsApp Cloud API credentials are not configured correctly.'
            );
        }

        $version = $config['graph_api_version'] ?? 'v23.0';

        if (!preg_match('/^v\d+\.\d+$/', (string) $version)) {
            throw new RuntimeException(
                'The WhatsApp Graph API version is invalid.'
            );
        }
    }

    private function endpoint(Organization $org, array $config): string
    {
        return 'https://graph.facebook.com/'
            . ($config['graph_api_version'] ?? 'v23.0')
            . '/'
            . $config['phone_number_id']
            . '/messages';
    }

    private function assertCustomerOptIn(
        WhatsappConversation $conversation
    ): void {
        if (!$conversation->customer_opted_in) {
            throw new RuntimeException(
                'Customer WhatsApp opt-in is not recorded.'
            );
        }
    }

    private function sendToMeta(
        Organization $org,
        array $config,
        array $payload
    ): array {
        $response = Http::connectTimeout(10)
            ->timeout(30)
            ->withToken($config['access_token'])
            ->acceptJson()
            ->post($this->endpoint($org, $config), $payload);

        if (!$response->successful()) {
            // Do not expose provider response bodies or credentials.
            throw new RuntimeException(
                'WhatsApp could not accept the message. Check the integration status and provider logs.'
            );
        }

        $wamid = $response->json('messages.0.id');

        if (!is_string($wamid) || $wamid === '') {
            throw new RuntimeException(
                'WhatsApp did not return a valid message reference.'
            );
        }

        return [
            'wamid' => $wamid,
            'response' => $response->json(),
        ];
    }

    public function sendText(
        Organization $org,
        WhatsappConversation $conversation,
        string $text,
        ?int $userId = null
    ): WhatsappMessage {
        $this->assertTenantOwnership($org, $conversation, $userId);

        $config = $this->config($org);
        $this->assertConfigured($config);
        $this->assertCustomerOptIn($conversation);

        if (trim($text) === '') {
            throw new RuntimeException('Message text cannot be empty.');
        }

        if (
            !$conversation->last_customer_message_at ||
            $conversation->last_customer_message_at->lt(
                now()->subHours(24)
            )
        ) {
            throw new RuntimeException(
                'The 24-hour customer service window is closed. Send an approved template instead.'
            );
        }

        $result = $this->sendToMeta($org, $config, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $conversation->wa_id,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $text,
            ],
        ]);

        return WhatsappMessage::create([
            'org_id' => $org->id,
            'conversation_id' => $conversation->id,
            'wamid' => $result['wamid'],
            'direction' => 'outbound',
            'type' => 'text',
            'body' => $text,
            'status' => 'sent',
            'sent_at' => now(),
            'sent_by' => $userId,
            'raw_payload' => $result['response'],
        ]);
    }

    public function sendTemplate(
        Organization $org,
        WhatsappConversation $conversation,
        string $name,
        string $language = 'en',
        array $components = [],
        ?int $userId = null
    ): WhatsappMessage {
        $this->assertTenantOwnership($org, $conversation, $userId);

        $config = $this->config($org);
        $this->assertConfigured($config);
        $this->assertCustomerOptIn($conversation);

        if (
            !preg_match('/^[a-zA-Z0-9_]+$/', $name) ||
            !preg_match('/^[a-zA-Z0-9_-]+$/', $language)
        ) {
            throw new RuntimeException(
                'The WhatsApp template name or language is invalid.'
            );
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $conversation->wa_id,
            'type' => 'template',
            'template' => [
                'name' => $name,
                'language' => [
                    'code' => $language,
                ],
            ],
        ];

        if (!empty($components)) {
            $payload['template']['components'] = $components;
        }

        $result = $this->sendToMeta($org, $config, $payload);

        return WhatsappMessage::create([
            'org_id' => $org->id,
            'conversation_id' => $conversation->id,
            'wamid' => $result['wamid'],
            'direction' => 'outbound',
            'type' => 'template',
            'template_name' => $name,
            'status' => 'sent',
            'sent_at' => now(),
            'sent_by' => $userId,
            'raw_payload' => $result['response'],
        ]);
    }

    public function verifySignature(
        string $raw,
        ?string $signature,
        ?string $secret
    ): bool {
        if (
            !$secret ||
            !$signature ||
            !Str::startsWith($signature, 'sha256=')
        ) {
            return false;
        }

        return hash_equals(
            'sha256=' . hash_hmac('sha256', $raw, $secret),
            $signature
        );
    }
}
