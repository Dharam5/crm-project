<?php

namespace App\Services;

use App\Models\CrmCall;
use App\Models\Lead;
use App\Models\Organization;
use App\Exceptions\CallPreflightRejectedException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DograhService
{
    public function initiateCall(
        Organization $org,
        Lead $lead,
        string $initiatedBy = 'ai_initial'
    ): CrmCall {
        if (!$org->exists || !$org->is_active) {
            throw new \RuntimeException('Organization is not active.');
        }

        if (
            !$lead->exists ||
            (int) $lead->org_id !== (int) $org->id ||
            !DB::table('leads')
                ->where('id', $lead->id)
                ->where('org_id', $org->id)
                ->exists()
        ) {
            throw new \RuntimeException(
                'Lead does not belong to the calling organization.'
            );
        }

        // Enforce the same policy for automatic and manually initiated AI calls.
        $normalizedPhone = $this->assertCallPolicy($org, $lead);

        // Provider credentials and caller identity are centrally managed.
        $apiKey = config('services.dograh.api_key');
        $agentId = config('services.dograh.agent_id');
        $callerId = config('services.dograh.caller_id');
        $baseUrl = rtrim(
            (string) config('services.dograh.base_url', 'https://api.dograh.com'),
            '/'
        );

        if (!$apiKey) {
            throw new \RuntimeException('Dograh API key is not configured.');
        }

        if (!$agentId) {
            throw new \RuntimeException('Dograh agent ID is not configured.');
        }

        if (!$baseUrl) {
            throw new \RuntimeException('Dograh API base URL is not configured.');
        }

        if (empty($lead->phone)) {
            throw new \RuntimeException('Lead has no phone number.');
        }

        // Manual AI calls must acquire the same one-call allowance.
        if ($initiatedBy === 'human') {
            $claimed = DB::table('leads')
                ->where('id', $lead->id)
                ->where('org_id', $org->id)
                ->where('ai_initial_call_status', 'pending')
                ->where('ai_initial_call_count', 0)
                ->update([
                    'ai_initial_call_status' => 'claimed',
                    'ai_initial_call_count' => 1,
                    'ai_initial_call_attempted_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                throw new CallPreflightRejectedException(
                    'This lead has already used or reserved its one AI voice call.'
                );
            }
        }

        // Both automatic and manual AI calls require the same atomic claim.
        if (in_array($initiatedBy, ['ai_initial', 'human'], true)) {
            $this->assertClaimedInitialCall($org, $lead);
        }

        // Generate a Gemini script when configured. Failure is non-fatal.
        $script = null;

        try {
            $gemCfg = is_array($org->gemini_config)
                ? $org->gemini_config
                : [];

            if (!empty($gemCfg['api_key'])) {
                $gemini = app(GeminiService::class);
                $script = $gemini->generateCallScript($org, $lead);
            }
        } catch (\Throwable $e) {
            Log::warning('Gemini script generation failed; using default call script.', [
                'lead_id' => $lead->id,
                'exception' => get_class($e),
            ]);
        }

        $payload = [
            'to_number' => $normalizedPhone,
            'agent_id' => $agentId,
            'metadata' => [
                'lead_id' => $lead->id,
                'org_id' => $org->id,
                'lead_name' => $lead->name,
                'initiated_by' => $initiatedBy,
            ],
        ];

        if ($callerId) {
            $payload['caller_id'] = $callerId;
        }

        if ($script) {
            $payload['dynamic_data'] = [
                'call_script' => $script,
            ];
        }

        try {
            return app(PhoneCallPolicyLock::class)->run(
                (int) $org->id,
                $normalizedPhone,
                function () use ($org, $lead, $initiatedBy, $payload, $apiKey, $baseUrl, $normalizedPhone) {
                    $lockedPhone = $normalizedPhone;
            // Refresh tenant records and recheck policy immediately before
            // contacting Dograh, after any potentially lengthy script generation.
            $freshOrg = Organization::query()
                ->whereKey($org->id)
                ->where('is_active', true)
                ->first();

            $freshLead = Lead::query()
                ->whereKey($lead->id)
                ->where('org_id', $org->id)
                ->first();

            try {
                if (!$freshOrg || !$freshLead) {
                    throw new CallPreflightRejectedException(
                        'Organization or lead is no longer eligible for calling.'
                    );
                }

                $org = $freshOrg;
                $lead = $freshLead;
                $normalizedPhone = $this->assertCallPolicy($org, $lead);

                if (!hash_equals($lockedPhone, $normalizedPhone)) {
                    throw new CallPreflightRejectedException(
                        'The lead phone number changed while preparing the call. Please review and try again.'
                    );
                }

                $payload['to_number'] = $normalizedPhone;
            } catch (CallPreflightRejectedException $e) {
                // No provider request was made; release a manual claim safely.
                if ($initiatedBy === 'human') {
                    DB::table('leads')
                        ->where('id', $lead->id)
                        ->where('org_id', $org->id)
                        ->where('ai_initial_call_status', 'claimed')
                        ->where('ai_initial_call_count', 1)
                        ->update([
                            'ai_initial_call_status' => 'pending',
                            'ai_initial_call_count' => 0,
                            'ai_initial_call_attempted_at' => null,
                            'updated_at' => now(),
                        ]);
                }

                throw $e;
            }

            try {
                // Do not automatically retry this HTTP request. A timeout may occur
                // after Dograh has already accepted the call.
                $response = Http::timeout(20)
                    ->withToken($apiKey)
                    ->acceptJson()
                    ->post("{$baseUrl}/v1/calls/outbound", $payload);

                if (!$response->successful()) {
                    // Never expose provider response bodies in application errors.
                    throw new \RuntimeException(
                        'Dograh request failed with HTTP status '
                        . $response->status() . '.'
                    );
                }

                $dograhCallId = $response->json('call_id')
                    ?? $response->json('id');

                // Record the provider response. A missing provider ID is retained
                // as a nullable value for manual reconciliation.
                $call = CrmCall::create([
                    'org_id' => $org->id,
                    'lead_id' => $lead->id,
                    'dograh_call_id' => $dograhCallId,
                    'direction' => 'outbound',
                    'status' => 'dialing',
                    'initiated_by' => $initiatedBy,
                    'post_call_whatsapp_status' => $initiatedBy === 'ai_initial'
                        ? 'pending'
                        : ($initiatedBy === 'human' ? 'not_applicable' : 'historical'),
                ]);

                if (in_array($initiatedBy, ['ai_initial', 'human'], true)) {
                    DB::table('leads')
                        ->where('id', $lead->id)
                        ->where('org_id', $org->id)
                        ->where('ai_initial_call_status', 'claimed')
                        ->where('ai_initial_call_count', 1)
                        ->update([
                            'ai_initial_call_status' => 'initiated',
                            'ai_initial_call_started_at' => now(),
                            'ai_initial_call_provider_id' => $dograhCallId,
                            'last_contacted_at' => now(),
                            'updated_at' => now(),
                        ]);
                }

            } catch (\Throwable $e) {
                if ($initiatedBy === 'human') {
                    DB::table('leads')
                        ->where('id', $lead->id)
                        ->where('org_id', $org->id)
                        ->where('ai_initial_call_status', 'claimed')
                        ->where('ai_initial_call_count', 1)
                        ->update([
                            'ai_initial_call_status' => 'unknown',
                            'ai_initial_call_outcome' => 'manual_call_result_unknown',
                            'updated_at' => now(),
                        ]);
                }

                throw $e;
            }

            return $call;
                }
            );
        } catch (CallPreflightRejectedException $e) {
            // A lock timeout or final policy rejection means no provider call
            // was dispatched. Release a manual claim only if still uninitiated.
            if ($initiatedBy === 'human') {
                DB::table('leads')
                    ->where('id', $lead->id)
                    ->where('org_id', $org->id)
                    ->where('ai_initial_call_status', 'claimed')
                    ->where('ai_initial_call_count', 1)
                    ->update([
                        'ai_initial_call_status' => 'pending',
                        'ai_initial_call_count' => 0,
                        'ai_initial_call_attempted_at' => null,
                        'updated_at' => now(),
                    ]);
            }

            throw $e;
        }
    }

    public function assertCallPolicy(Organization $org, Lead $lead): string
    {
        $entitlements = app(OrganizationEntitlementService::class);

        if (!$entitlements->allowsAiCalling($org)) {
            throw new CallPreflightRejectedException(
                'AI calling is not enabled for this organization or subscription.'
            );
        }

        $eligibility = app(PhoneCallEligibilityService::class)->check($lead);

        if (!$eligibility['allowed']) {
            throw new CallPreflightRejectedException(
                'Phone call blocked by consent or suppression policy: '
                . $eligibility['reason']
            );
        }

        $hours = app(CallingHoursPolicyService::class)->check($org);

        if (!$hours['allowed']) {
            throw new CallPreflightRejectedException(
                'Phone call blocked by calling-hours policy: ' . $hours['reason']
            );
        }

        return app(PhoneCallEligibilityService::class)
            ->normalizePhone($lead->phone);
    }

    private function assertClaimedInitialCall(
        Organization $org,
        Lead $lead
    ): void {
        $row = DB::table('leads')
            ->where('id', $lead->id)
            ->where('org_id', $org->id)
            ->first([
                'ai_initial_call_count',
                'ai_initial_call_status',
            ]);

        if (
            !$row ||
            (int) $row->ai_initial_call_count !== 1 ||
            $row->ai_initial_call_status !== 'claimed'
        ) {
            throw new \RuntimeException(
                "Lead #{$lead->id} is not eligible for an initial AI call. "
                . 'The lead must be claimed with call count exactly one.'
            );
        }
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 10) {
            return '+91' . $digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return '+' . $digits;
        }

        return '+' . $digits;
    }
}
