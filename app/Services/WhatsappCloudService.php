<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class WhatsappCloudService
{
    private function assertWhatsAppEntitlement(Organization $org): void
    {
        if (!app(OrganizationEntitlementService::class)->allowsWhatsApp($org)) {
            throw new RuntimeException(
                'WhatsApp automation is not enabled for this organization or subscription.'
            );
        }
    }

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
        Organization $org,
        WhatsappConversation $conversation
    ): void {
        if (!$conversation->customer_opted_in) {
            throw new RuntimeException(
                'Customer WhatsApp opt-in is not recorded.'
            );
        }

        $verifiedConsent = app(WhatsappPhoneNumberService::class)
            ->hasVerifiedWhatsAppIdConsent(
                (int) $org->id,
                (string) $conversation->wa_id
            );

        if (!$verifiedConsent) {
            throw new RuntimeException(
                'Verified customer WhatsApp consent is required before sending.'
            );
        }
    }

    private function sendToMeta(
        Organization $org,
        WhatsappConversation $conversation,
        array $config,
        array $payload,
        bool $requireAiEnabled = false,
        ?callable $beforeSend = null
    ): array {
        return DB::transaction(function () use (
            $org,
            $conversation,
            $config,
            $payload,
            $requireAiEnabled,
            $beforeSend
        ) {
            // Journey-specific final eligibility checks run here, after any
            // media upload and before acquiring the conversation lock.
            // Journey callbacks must follow the lock order:
            // lead -> appointment -> conversation.
            if ($beforeSend !== null) {
                $beforeSend();
            }

            $lockedConversation = WhatsappConversation::query()
                ->where('org_id', $org->id)
                ->whereKey($conversation->id)
                ->lockForUpdate()
                ->first();

            if (!$lockedConversation) {
                throw new RuntimeException(
                    'The WhatsApp conversation is no longer available.'
                );
            }

            $this->assertCustomerOptIn($org, $lockedConversation);

            if ($requireAiEnabled) {
                $entitlements = app(OrganizationEntitlementService::class);
                if (
                    !$lockedConversation->ai_enabled ||
                    !$entitlements->allows($org, 'whatsapp_ai_replies') ||
                    !$entitlements->allowsWhatsApp($org)
                ) {
                    throw new RuntimeException('WhatsApp AI replies are not enabled.');
                }
            }

            $response = Http::connectTimeout(10)
                ->timeout(30)
                ->withToken($config['access_token'])
                ->acceptJson()
                ->post($this->endpoint($org, $config), $payload);

            if (!$response->successful()) {
                throw new RuntimeException(
                    'WhatsApp could not accept the message. Check the integration status and provider logs.'
                );
            }

            $wamid = $response->json('messages.0.id');

            if (!is_string($wamid) || trim($wamid) === '') {
                throw new RuntimeException(
                    'WhatsApp did not return a valid message reference.'
                );
            }

            return [
                'wamid' => trim($wamid),
                'response' => $response->json(),
            ];
        });
    }

    /**
     * Persist a provider acceptance checkpoint before local message creation.
     *
     * This callback runs after sendToMeta() has returned successfully.
     * A checkpoint failure must never trigger another provider send.
     */
    private function notifyProviderAccepted(
        ?callable $afterAccepted,
        string $wamid
    ): void {
        if ($afterAccepted === null) {
            return;
        }

        try {
            $afterAccepted($wamid);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::critical(
                'WhatsApp provider accepted a message but its execution checkpoint failed.',
                [
                    'exception_class' => get_class($e),
                ]
            );
        }
    }

    public function sendText(
        Organization $org,
        WhatsappConversation $conversation,
        string $text,
        ?int $userId = null,
        bool $requireAiEnabled = false
    ): WhatsappMessage {
        $this->assertWhatsAppEntitlement($org);
        $this->assertTenantOwnership($org, $conversation, $userId);

        $config = $this->config($org);
        $this->assertConfigured($config);
        $this->assertCustomerOptIn($org, $conversation);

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

        $result = $this->sendToMeta($org, $conversation, $config, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $conversation->wa_id,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $text,
            ],
        ], $requireAiEnabled);

        return app(\App\Services\WhatsappMessageStatusService::class)->createOutboundMessage($org, [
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
        ?int $userId = null,
        ?callable $beforeSend = null,
        ?callable $afterAccepted = null
    ): WhatsappMessage {
        $this->assertWhatsAppEntitlement($org);
        $this->assertTenantOwnership($org, $conversation, $userId);

        $config = $this->config($org);
        $this->assertConfigured($config);
        $this->assertCustomerOptIn($org, $conversation);

        if (
            !preg_match('/^[a-zA-Z0-9_]+$/', $name) ||
            !preg_match('/^[a-zA-Z0-9_-]+$/', $language)
        ) {
            throw new RuntimeException(
                'The WhatsApp template name or language is invalid.'
            );
        }

        // A template must be registered and approved for this exact tenant.
        // Never allow an unregistered or another tenant's template to be sent.
        $registeredTemplate = \Illuminate\Support\Facades\DB::table('whatsapp_message_templates')
            ->where('org_id', $org->id)
            ->where('name', $name)
            ->where('language', $language)
            ->first(['name', 'language', 'status']);

        if (
            !$registeredTemplate ||
            !hash_equals((string) $registeredTemplate->name, $name) ||
            !hash_equals((string) $registeredTemplate->language, $language) ||
            strtolower((string) $registeredTemplate->status) !== 'approved'
        ) {
            throw new RuntimeException(
                'This WhatsApp template is not registered as approved for this organization and language. Sync approved templates before sending.'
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

        $result = $this->sendToMeta(
            $org,
            $conversation,
            $config,
            $payload,
            false,
            $beforeSend
        );

        $this->notifyProviderAccepted($afterAccepted, $result['wamid']);

        return app(\App\Services\WhatsappMessageStatusService::class)->createOutboundMessage($org, [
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

    /**
     * Send an approved media-header template using a private journey attachment.
     * The file and template are validated against the same organization.
     */
    public function sendTemplateWithJourneyMedia(
        Organization $org,
        WhatsappConversation $conversation,
        string $name,
        string $language,
        int $journeyId,
        int $stepNumber,
        string $mediaPath,
        string $mediaType,
        string $mimeType,
        string $fileName,
        int $expectedSize,
        ?int $userId = null,
        ?callable $beforeSend = null,
        ?callable $afterAccepted = null
    ): WhatsappMessage {
        $this->assertWhatsAppEntitlement($org);
        $this->assertTenantOwnership($org, $conversation, $userId);

        $config = $this->config($org);
        $this->assertConfigured($config);
        $this->assertCustomerOptIn($org, $conversation);

        if (
            !preg_match('/^[a-zA-Z0-9_]+$/', $name) ||
            !preg_match('/^[a-zA-Z0-9_-]+$/', $language) ||
            $language !== 'en'
        ) {
            throw new RuntimeException('The journey template name or language is invalid.');
        }

        if ($journeyId < 1 || $stepNumber < 0 || $stepNumber > 14) {
            throw new RuntimeException('The journey or step reference is invalid.');
        }

        $mediaRules = [
            'image' => [
                'formats' => ['jpg', 'jpeg', 'png'],
                'mimes' => ['image/jpeg', 'image/png'],
                'max' => 5 * 1024 * 1024,
                'header' => 'IMAGE',
            ],
            'video' => [
                'formats' => ['mp4'],
                'mimes' => ['video/mp4'],
                'max' => 25 * 1024 * 1024,
                'header' => 'VIDEO',
            ],
            'document' => [
                'formats' => ['pdf'],
                'mimes' => ['application/pdf'],
                'max' => 16 * 1024 * 1024,
                'header' => 'DOCUMENT',
            ],
        ];

        if (!isset($mediaRules[$mediaType])) {
            throw new RuntimeException('The journey attachment type is unsupported.');
        }

        $rule = $mediaRules[$mediaType];
        $expectedPrefix = 'whatsapp-journeys/org_' . $org->id
            . '/journey_' . $journeyId . '/day_' . $stepNumber . '/';

        if (
            !\Illuminate\Support\Str::startsWith($mediaPath, $expectedPrefix) ||
            str_contains($mediaPath, '..') ||
            str_contains($mediaPath, '\\') ||
            !preg_match('/^[a-f0-9-]{36}\.(jpg|jpeg|png|mp4|pdf)$/i', substr($mediaPath, strlen($expectedPrefix)))
        ) {
            throw new RuntimeException('The journey attachment path is invalid.');
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('local');

        if (!$disk->exists($mediaPath)) {
            throw new RuntimeException('The private journey attachment is missing.');
        }

        $actualSize = $disk->size($mediaPath);
        $actualMime = $disk->mimeType($mediaPath);
        $extension = strtolower(pathinfo($mediaPath, PATHINFO_EXTENSION));

        if (
            $expectedSize < 1 ||
            $actualSize !== $expectedSize ||
            $actualSize > $rule['max'] ||
            !in_array($extension, $rule['formats'], true) ||
            !in_array($actualMime, $rule['mimes'], true) ||
            $actualMime !== $mimeType
        ) {
            throw new RuntimeException('The journey attachment failed file integrity validation.');
        }

        $registeredTemplate = DB::table('whatsapp_message_templates')
            ->where('org_id', $org->id)
            ->where('name', $name)
            ->where('language', $language)
            ->where('status', 'approved')
            ->first(['name', 'language', 'status', 'components']);

        if (!$registeredTemplate) {
            throw new RuntimeException('The media template is not approved for this organization.');
        }

        $templateComponents = is_string($registeredTemplate->components)
            ? json_decode($registeredTemplate->components, true)
            : $registeredTemplate->components;

        if (!is_array($templateComponents)) {
            throw new RuntimeException('The approved template component data is invalid.');
        }

        $headerFormats = [];

        foreach ($templateComponents as $component) {
            if (!is_array($component)) {
                throw new RuntimeException('The approved template component data is invalid.');
            }

            if (strtoupper((string) ($component['type'] ?? '')) === 'HEADER') {
                $headerFormats[] = strtoupper((string) ($component['format'] ?? ''));
            }
        }

        if (
            count($headerFormats) !== 1 ||
            $headerFormats[0] !== $rule['header']
        ) {
            throw new RuntimeException('The attachment does not match the approved template header.');
        }

        $safeFileName = basename($fileName);
        $safeFileName = preg_replace('/[\x00-\x1F\x7F]/', '', $safeFileName);
        $safeFileName = \Illuminate\Support\Str::limit((string) $safeFileName, 240, '');

        if ($safeFileName === '') {
            throw new RuntimeException('The journey attachment filename is invalid.');
        }

        if (
            $mediaType === 'document' &&
            strtolower(pathinfo($safeFileName, PATHINFO_EXTENSION)) !== 'pdf'
        ) {
            throw new RuntimeException('A document template attachment must have a PDF filename.');
        }

        $stream = $disk->readStream($mediaPath);

        if (!is_resource($stream)) {
            throw new RuntimeException('The private journey attachment could not be opened.');
        }

        $version = $config['graph_api_version'] ?? 'v23.0';
        $uploadUrl = 'https://graph.facebook.com/' . $version
            . '/' . $config['phone_number_id'] . '/media';

        try {
            $uploadResponse = Http::connectTimeout(10)
                ->timeout(60)
                ->withToken($config['access_token'])
                ->acceptJson()
                ->attach('file', $stream, $safeFileName, [
                    'Content-Type' => $actualMime,
                ])
                ->post($uploadUrl, [
                    'messaging_product' => 'whatsapp',
                    'type' => $actualMime,
                ]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (!$uploadResponse->successful()) {
            throw new RuntimeException('WhatsApp could not accept the journey media upload.');
        }

        $mediaId = $uploadResponse->json('id');

        if (!is_string($mediaId) || trim($mediaId) === '') {
            throw new RuntimeException('WhatsApp did not return a valid media reference.');
        }

        $mediaId = trim($mediaId);
        $mediaParameter = ['id' => $mediaId];

        if ($mediaType === 'document') {
            $mediaParameter['filename'] = $safeFileName;
        }

        $result = $this->sendToMeta($org, $conversation, $config, [
            'messaging_product' => 'whatsapp',
            'to' => $conversation->wa_id,
            'type' => 'template',
            'template' => [
                'name' => $name,
                'language' => ['code' => $language],
                'components' => [[
                    'type' => 'header',
                    'parameters' => [[
                        'type' => $mediaType,
                        $mediaType => $mediaParameter,
                    ]],
                ]],
            ],
        ], false, $beforeSend);

        $this->notifyProviderAccepted($afterAccepted, $result['wamid']);

        return app(\App\Services\WhatsappMessageStatusService::class)->createOutboundMessage($org, [
            'org_id' => $org->id,
            'conversation_id' => $conversation->id,
            'wamid' => $result['wamid'],
            'direction' => 'outbound',
            'type' => 'template',
            'media_id' => $mediaId,
            'mime_type' => $actualMime,
            'file_name' => $safeFileName,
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
