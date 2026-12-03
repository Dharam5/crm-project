<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\PhoneCallConsent;
use App\Models\PhoneCallSuppression;

class PhoneCallEligibilityService
{
    public function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) === 10) {
            return '+91' . $digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return '+' . $digits;
        }

        if (str_starts_with((string) $phone, '+') && strlen($digits) >= 8 && strlen($digits) <= 15) {
            return '+' . $digits;
        }

        return null;
    }

    public function check(Lead $lead): array
    {
        $phone = $this->normalizePhone($lead->phone);

        if (!$phone) {
            return ['allowed' => false, 'reason' => 'invalid_phone'];
        }

        $latestConsent = PhoneCallConsent::query()
            ->where('org_id', $lead->org_id)
            ->where('phone', $phone)
            ->where('lead_id', $lead->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if (
            !$latestConsent ||
            $latestConsent->status !== 'consented' ||
            !$latestConsent->consented_at ||
            !$latestConsent->source ||
            $latestConsent->revoked_at
        ) {
            return ['allowed' => false, 'reason' => 'phone_consent_missing_or_revoked'];
        }

        $suppressed = PhoneCallSuppression::query()
            ->where('org_id', $lead->org_id)
            ->where('phone', $phone)
            ->where('is_active', true)
            ->exists();

        if ($suppressed) {
            return ['allowed' => false, 'reason' => 'phone_suppressed'];
        }

        return ['allowed' => true, 'reason' => 'eligible'];
    }
}
