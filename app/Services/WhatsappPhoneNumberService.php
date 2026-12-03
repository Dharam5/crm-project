<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WhatsappPhoneNumberService
{
    /**
     * Normalize a lead-entered phone number to E.164.
     * Unprefixed 10-digit numbers are treated as Indian numbers.
     */
    public function normalizeLeadPhone(?string $phone): ?string
    {
        if (!is_string($phone) || trim($phone) === '') {
            return null;
        }

        $phone = trim($phone);
        $explicitPlus = str_starts_with($phone, '+');
        $digits = preg_replace('/\D+/', '', $phone);

        if (!is_string($digits) || $digits === '') {
            return null;
        }

        if ($explicitPlus) {
            return strlen($digits) >= 8 && strlen($digits) <= 15
                ? '+' . $digits
                : null;
        }

        if (strlen($digits) === 10) {
            return '+91' . $digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return '+' . $digits;
        }

        return null;
    }

    /**
     * Meta wa_id is a country-code-prefixed digit string, not a local lead number.
     */
    public function normalizeWhatsAppId(?string $waId): ?string
    {
        if (!is_string($waId)) {
            return null;
        }

        $waId = trim($waId);

        if ($waId === '' || !preg_match('/^\d{8,15}$/', $waId)) {
            return null;
        }

        return '+' . $waId;
    }

    public function toWhatsAppId(?string $phone): ?string
    {
        $canonical = $this->normalizeLeadPhone($phone);

        return $canonical !== null ? substr($canonical, 1) : null;
    }

    public function hasVerifiedLeadConsent(int $orgId, ?string $phone): bool
    {
        return $this->hasVerifiedCanonicalConsent(
            $orgId,
            $this->normalizeLeadPhone($phone)
        );
    }

    public function hasVerifiedWhatsAppIdConsent(int $orgId, ?string $waId): bool
    {
        return $this->hasVerifiedCanonicalConsent(
            $orgId,
            $this->normalizeWhatsAppId($waId)
        );
    }

    /**
     * Compatibility helper for callers whose input may be either a lead
     * number or a Meta wa_id. Prefer the explicit methods above.
     */
    public function hasVerifiedConsent(int $orgId, ?string $phone): bool
    {
        $canonical = $this->normalizeLeadPhone($phone)
            ?? $this->normalizeWhatsAppId($phone);

        return $this->hasVerifiedCanonicalConsent($orgId, $canonical);
    }

    private function hasVerifiedCanonicalConsent(
        int $orgId,
        ?string $canonical
    ): bool {
        if ($orgId < 1 || $canonical === null) {
            return false;
        }

        return DB::table('whatsapp_consents')
            ->where('org_id', $orgId)
            ->where('phone', $canonical)
            ->where('status', 'opted_in')
            ->whereNotNull('consented_at')
            ->whereNull('opted_out_at')
            ->exists();
    }
}
