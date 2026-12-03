<?php

namespace App\Services;

use App\Models\CrmCall;
use App\Models\Lead;
use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappPhoneNumberService;
use App\Services\WhatsappCloudService;
use Illuminate\Support\Facades\DB;
use Throwable;

class PostCallWhatsappService
{
    private const FINAL_STATUSES = [
        'completed', 'no-answer', 'busy', 'voicemail', 'failed',
    ];

    public function handleByDograhCallId(string $dograhCallId): void
    {
        $call = CrmCall::query()
            ->where('dograh_call_id', $dograhCallId)
            ->first();

        if (
            !$call ||
            $call->initiated_by !== 'ai_initial' ||
            !in_array($call->status, self::FINAL_STATUSES, true) ||
            $call->post_call_whatsapp_status !== 'pending'
        ) {
            return;
        }

        $org = Organization::query()
            ->whereKey($call->org_id)
            ->where('is_active', true)
            ->first();

        $lead = Lead::query()
            ->where('org_id', $call->org_id)
            ->whereKey($call->lead_id)
            ->first();

        if (!$org || !$lead) {
            $this->finish($call->id, 'skipped', 'Organization or tenant-owned lead is unavailable.');
            return;
        }

        $config = is_array($org->dograh_config) ? $org->dograh_config : [];
        $outcomes = $config['post_call_whatsapp_outcomes']
            ?? ['completed', 'no-answer', 'busy', 'voicemail'];

        if (!is_array($outcomes)) {
            $this->finish($call->id, 'skipped', 'Invalid post-call outcome configuration.');
            return;
        }

        $allowedOutcomes = ['completed', 'no-answer', 'busy', 'voicemail', 'failed'];
        $outcomes = array_values(array_unique(array_filter(
            $outcomes,
            static fn ($outcome) => is_string($outcome) && in_array($outcome, $allowedOutcomes, true)
        )));

        if (!in_array($call->status, $outcomes, true)) {
            $this->finish($call->id, 'skipped', 'This final call outcome is not enabled by the organization.');
            return;
        }

        $entitlements = app(OrganizationEntitlementService::class);

        if (
            !$entitlements->allows($org, 'post_call_whatsapp') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            $this->finish($call->id, 'suspended', 'WhatsApp entitlement or service switch is disabled.');
            return;
        }

        $templateName = (string) ($config['post_call_whatsapp_template'] ?? '');
        $language = (string) ($config['post_call_whatsapp_language'] ?? '');

        if ($templateName === '' || $language === '') {
            $this->finish($call->id, 'skipped', 'No approved post-call WhatsApp template is configured.');
            return;
        }

        $template = DB::table('whatsapp_message_templates')
            ->where('org_id', $org->id)
            ->where('name', $templateName)
            ->where('language', $language)
            ->where('status', 'approved')
            ->first(['components']);

        if (!$template) {
            $this->finish($call->id, 'skipped', 'The configured tenant template is no longer approved.');
            return;
        }

        $components = is_string($template->components)
            ? json_decode($template->components, true)
            : $template->components;

        if (!is_array($components)) {
            $this->finish($call->id, 'skipped', 'Template component data is invalid.');
            return;
        }

        $componentJson = json_encode($components);

        if (
            !is_string($componentJson) ||
            preg_match('/\{\{\s*\d+\s*\}\}/', $componentJson)
        ) {
            $this->finish($call->id, 'skipped', 'Parameterized templates require configured variable mapping.');
            return;
        }

        foreach ($components as $component) {
            if (!is_array($component)) {
                $this->finish($call->id, 'skipped', 'Template component data is invalid.');
                return;
            }

            if (
                strtoupper((string) ($component['type'] ?? '')) === 'HEADER' &&
                strtoupper((string) ($component['format'] ?? 'TEXT')) !== 'TEXT'
            ) {
                $this->finish($call->id, 'skipped', 'Media-header templates are not supported for post-call messages.');
                return;
            }
        }

        $phoneService = app(WhatsappPhoneNumberService::class);
        $phone = $phoneService->normalizeLeadPhone((string) $lead->phone);

        if (!$phone) {
            $this->finish($call->id, 'skipped', 'Lead phone number is invalid.');
            return;
        }

        $conversation = WhatsappConversation::query()
            ->where('org_id', $org->id)
            ->where('lead_id', $lead->id)
            ->where('customer_opted_in', true)
            ->orderByDesc('last_message_at')
            ->get()
            ->first(fn ($item) =>
                $phoneService->normalizeWhatsAppId((string) $item->wa_id) === $phone
            );

        if (!$conversation) {
            $this->finish($call->id, 'skipped', 'No opted-in WhatsApp conversation matches this lead phone.');
            return;
        }

        $verifiedConsent = $phoneService->hasVerifiedWhatsAppIdConsent(
            (int) $org->id,
            (string) $conversation->wa_id
        );

        if (!$verifiedConsent) {
            $this->finish($call->id, 'skipped', 'Verified WhatsApp opt-in is missing or revoked.');
            return;
        }

        // Atomic claim: only one callback can move this call from pending to processing.
        $claimed = DB::table('calls')
            ->where('id', $call->id)
            ->where('org_id', $org->id)
            ->where('post_call_whatsapp_status', 'pending')
            ->where('status', $call->status)
            ->where('initiated_by', 'ai_initial')
            ->update([
                'post_call_whatsapp_status' => 'processing',
                'updated_at' => now(),
            ]);

        if (!$claimed) {
            return;
        }

        // Recheck entitlement immediately before the provider attempt.
        if (
            !$entitlements->allows($org, 'post_call_whatsapp') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            $this->finish($call->id, 'suspended', 'WhatsApp entitlement or service switch was disabled before sending.', 'processing');
            return;
        }

        $attemptMarked = DB::table('calls')
            ->where('id', $call->id)
            ->where('org_id', $org->id)
            ->where('post_call_whatsapp_status', 'processing')
            ->whereNull('post_call_whatsapp_attempted_at')
            ->update([
                'post_call_whatsapp_attempted_at' => now(),
                'updated_at' => now(),
            ]);

        if ($attemptMarked !== 1) {
            $this->finish($call->id, 'unknown', 'Send claim could not be confirmed; automatic retry is disabled.', 'processing');
            return;
        }

        try {
            $message = app(WhatsappCloudService::class)->sendTemplate(
                $org,
                $conversation,
                $templateName,
                $language
            );

            if (
                !$message ||
                (int) $message->org_id !== (int) $org->id ||
                (int) $message->conversation_id !== (int) $conversation->id ||
                $message->direction !== 'outbound' ||
                (!is_string($message->wamid) || trim($message->wamid) === '')
            ) {
                $this->finish($call->id, 'unknown', 'Provider result could not be safely reconciled.', 'processing');
                return;
            }

            $finalized = DB::table('calls')
                ->where('id', $call->id)
                ->where('org_id', $org->id)
                ->where('post_call_whatsapp_status', 'processing')
                ->update([
                    'post_call_whatsapp_status' => 'sent',
                    'post_call_whatsapp_message_id' => $message->id,
                    'post_call_whatsapp_error' => null,
                    'updated_at' => now(),
                ]);

            if ($finalized !== 1) {
                $this->finish($call->id, 'unknown', 'Provider accepted the message but final status could not be confirmed; automatic retry is disabled.', 'processing');
            }
        } catch (Throwable $e) {
            // A timeout may occur after Meta accepted the message. Never retry.
            $this->finish($call->id, 'unknown', 'WhatsApp send result is uncertain; automatic retry is disabled.', 'processing');
        }
    }

    private function finish(int $callId, string $status, string $reason, string $expectedStatus = 'pending'): void
    {
        DB::table('calls')
            ->where('id', $callId)
            ->where('post_call_whatsapp_status', $expectedStatus)
            ->update([
                'post_call_whatsapp_status' => $status,
                'post_call_whatsapp_error' => $reason,
                'updated_at' => now(),
            ]);
    }
}
