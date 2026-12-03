<?php

namespace App\Services;

use App\Models\Organization;

class OrganizationEntitlementService
{
    public function allows(Organization $org, string $feature): bool
    {
        if (!$org->exists || !$org->is_active) {
            return false;
        }

        $subscription = $org->subscription()
            ->with('package')
            ->first();

        if (!$subscription || $subscription->status !== 'active') {
            return false;
        }

        $now = now();

        if ($subscription->starts_at && $subscription->starts_at->gt($now)) {
            return false;
        }

        if ($subscription->expires_at && $subscription->expires_at->lt($now)) {
            return false;
        }

        $package = $subscription->package;

        if (!$package || !$package->is_active) {
            return false;
        }

        $features = is_array($package->features) ? $package->features : [];

        return ($features[$feature] ?? false) === true;
    }

    public function allowsAiCalling(Organization $org): bool
    {
        if (!$this->allows($org, 'ai_calling')) {
            return false;
        }

        $control = $org->serviceControl()->first();

        return $control !== null
            && $control->organization_enabled
            && $control->ai_calling_enabled;
    }

    public function allowsWhatsApp(Organization $org): bool
    {
        if (!$this->allows($org, 'whatsapp_integration')) {
            return false;
        }

        $control = $org->serviceControl()->first();

        return $control !== null
            && $control->organization_enabled
            && $control->whatsapp_automation_enabled;
    }
}
