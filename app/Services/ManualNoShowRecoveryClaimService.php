<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Organization;
use App\Models\WhatsappConversation;
use Illuminate\Support\Facades\DB;
use Throwable;

class ManualNoShowRecoveryClaimService
{
    /**
     * Record one durable manual-RM No Show recovery claim.
     * This service deliberately does not send WhatsApp messages.
     */
    public function record(
        int $orgId,
        Lead $lead,
        int $appointmentId
    ): void {
        if ($orgId < 1 || (int) $lead->org_id !== $orgId) {
            return;
        }

        $manualNoShow = DB::table('appointments')
            ->where('org_id', $orgId)
            ->where('lead_id', $lead->id)
            ->where('id', $appointmentId)
            ->where('status', 'no_show')
            ->exists();

        if (!$manualNoShow) {
            return;
        }

        $org = Organization::query()
            ->whereKey($orgId)
            ->where('is_active', true)
            ->first();

        if (!$org || !$org->manual_no_show_recovery_enabled_at) {
            return;
        }

        $entitlements = app(OrganizationEntitlementService::class);

        if (
            !$entitlements->allows($org, 'missed_visit_whatsapp_recovery') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            return;
        }

        $reason = null;
        $conversationId = null;
        $templateName = null;
        $templateLanguage = null;

        try {
            $phoneService = app(WhatsappPhoneNumberService::class);
            $canonicalPhone = $phoneService->normalizeLeadPhone((string) $lead->phone);

            if (!$canonicalPhone) {
                $reason = 'Lead phone number is invalid; manual RM follow-up required.';
            } else {
                $conversation = WhatsappConversation::query()
                    ->where('org_id', $orgId)
                    ->where('lead_id', $lead->id)
                    ->where('customer_opted_in', true)
                    ->orderByDesc('last_message_at')
                    ->get()
                    ->first(fn ($item) =>
                        $phoneService->normalizeWhatsAppId((string) $item->wa_id) === $canonicalPhone
                    );

                if (!$conversation) {
                    $reason = 'No opted-in tenant WhatsApp conversation matches the lead phone.';
                } elseif (!$phoneService->hasVerifiedWhatsAppIdConsent(
                    $orgId,
                    (string) $conversation->wa_id
                )) {
                    $reason = 'Verified WhatsApp consent is missing or revoked.';
                } else {
                    $conversationId = (int) $conversation->id;
                }
            }

            $config = is_array($org->whatsapp_config)
                ? $org->whatsapp_config
                : [];

            $templateName = trim((string) ($config['missed_visit_whatsapp_template'] ?? ''));
            $templateLanguage = trim((string) ($config['missed_visit_whatsapp_language'] ?? ''));

            if (!$reason && ($templateName === '' || $templateLanguage === '')) {
                $reason = 'No approved missed-visit recovery template is configured.';
            }

            if (!$reason) {
                $approved = DB::table('whatsapp_message_templates')
                    ->where('org_id', $orgId)
                    ->where('name', $templateName)
                    ->where('language', $templateLanguage)
                    ->where('status', 'approved')
                    ->exists();

                if (!$approved) {
                    $reason = 'The configured tenant recovery template is not approved.';
                }
            }
        } catch (Throwable $e) {
            $reason = 'Recovery eligibility could not be verified; manual review required.';
        }

        // This stage is intentionally claim-only, even when all checks pass.
        if (!$reason) {
            $reason = 'Eligibility verified; automated sender is not enabled. Manual review required.';
        }

        DB::table('no_show_recoveries')->insertOrIgnore([
            'org_id' => $orgId,
            'appointment_id' => $appointmentId,
            'lead_id' => $lead->id,
            'channel' => 'whatsapp',
            'status' => 'manual_required',
            'attempt_number' => '0',
            'conversation_id' => $conversationId,
            'template_name' => $templateName !== '' ? $templateName : null,
            'template_language' => $templateLanguage !== '' ? $templateLanguage : null,
            'attempted_at' => null,
            'provider_message_id' => null,
            'last_error' => $reason,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
