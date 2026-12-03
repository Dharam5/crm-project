<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Lead;
use App\Models\LeadStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use Throwable;

class MetaWebhookController extends Controller
{
    /**
     * Meta webhook verification.
     */
    public function verify(Request $request)
    {
        $mode = $request->query('hub.mode', $request->query('hub_mode'));
        $token = $request->query('hub.verify_token', $request->query('hub_verify_token'));
        $challenge = $request->query('hub.challenge', $request->query('hub_challenge'));

        $expected = (string) config('services.meta.verify_token');

        if (
            $mode === 'subscribe' &&
            $expected !== '' &&
            hash_equals($expected, (string) $token)
        ) {
            return response((string) $challenge, 200)
                ->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Receive and process Meta Lead Ads webhook notifications.
     */
    public function receive(Request $request)
    {
        $raw = $request->getContent();

        $signature = (string) $request->header('X-Hub-Signature-256');
        $secret = (string) config('services.meta.app_secret');

        // Verify Meta webhook signature.
        if (
            $secret === '' ||
            !str_starts_with($signature, 'sha256=') ||
            !hash_equals(
                'sha256=' . hash_hmac('sha256', $raw, $secret),
                $signature
            )
        ) {
            Log::warning('Meta webhook signature verification failed.', [
                'signature_present' => $signature !== '',
                'app_secret_configured' => $secret !== '',
            ]);

            return response('Invalid signature', 403);
        }

        $payload = json_decode($raw, true) ?: [];
        $objectType = (string) ($payload['object'] ?? 'unknown');

        if ($objectType !== 'page') {
            Log::warning('Signed Meta webhook event ignored because its object type is not Page.', [
                'object_type' => $objectType,
            ]);

            return response()->json(['received' => true]);
        }

        Log::warning('Meta Page webhook event received.', [
            'entry_count' => count($payload['entry'] ?? []),
        ]);

        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? null) !== 'leadgen') {
                    continue;
                }

                $value = $change['value'] ?? [];

                $leadId = (string) ($value['leadgen_id'] ?? '');
                $pageId = (string) (
                    $value['page_id'] ??
                    $entry['id'] ??
                    ''
                );

                if ($leadId === '' || $pageId === '') {
                    continue;
                }

                // Find organization connected to this Facebook Page.
                $org = Organization::where('meta_page_id', $pageId)
                    ->where('is_active', true)
                    ->first();

                if (!$org) {
                    Log::warning(
                        'Meta Lead Ads notification received for an unconnected or inactive Page.',
                        [
                            'leadgen_id' => $leadId,
                            'page_id' => $pageId,
                        ]
                    );

                    continue;
                }

                try {
                    $cfg = is_array($org->meta_config)
                        ? $org->meta_config
                        : [];

                    // Fail closed unless this Page and selected Form belong to this organization.
                    $configuredPageId = (string) ($cfg['page_id'] ?? '');
                    $selectedPageId = (string) ($cfg['selected_page']['id'] ?? '');
                    $configuredFormId = (string) ($cfg['form_id'] ?? '');
                    $webhookFormId = (string) ($value['form_id'] ?? '');
                    $forms = is_array($cfg['forms'] ?? null) ? $cfg['forms'] : [];

                    $selectedFormExists = collect($forms)->contains(
                        fn ($form) => is_array($form) &&
                            (string) ($form['id'] ?? '') === $configuredFormId
                    );

                    if (
                        (string) $org->meta_page_id !== $pageId ||
                        $configuredPageId !== $pageId ||
                        $selectedPageId !== $pageId ||
                        $configuredFormId === '' ||
                        !$selectedFormExists ||
                        $webhookFormId === '' ||
                        !hash_equals($configuredFormId, $webhookFormId)
                    ) {
                        Log::warning('Meta webhook rejected an event with inconsistent Page or Form ownership.', [
                            'organization_id' => $org->id,
                            'page_id' => $pageId,
                            'expected_form_id' => $configuredFormId ?: null,
                        ]);

                        continue;
                    }

                    // Support both token keys for compatibility.
                    $token = $cfg['page_access_token']
                        ?? $cfg['access_token']
                        ?? null;

                    if (!$token) {
                        throw new \RuntimeException(
                            'No Page access token is stored for this organization.'
                        );
                    }

                    $graphVersion = config('services.meta.graph_version');

                    // Retrieve the complete lead from Meta Graph API.
                    $graphResponse = Http::timeout(25)->get(
                        'https://graph.facebook.com/' . $graphVersion . '/' . $leadId,
                        [
                            'fields' => 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,is_organic,platform',
                            'access_token' => $token,
                        ]
                    );

                    if (!$graphResponse->successful()) {
                        $graphError = $graphResponse->json('error');
                        $graphError = is_array($graphError) ? $graphError : [];

                        Log::error('Meta Graph API rejected the lead retrieval request.', [
                            'organization_id' => $org->id,
                            'page_id' => $pageId,
                            'http_status' => $graphResponse->status(),
                            'meta_error_code' => $graphError['code'] ?? null,
                            'meta_error_subcode' => $graphError['error_subcode'] ?? null,
                            'meta_error_type' => $graphError['type'] ?? null,
                            'meta_is_transient' => $graphError['is_transient'] ?? null,
                            'meta_trace_id' => $graphError['fbtrace_id'] ?? null,
                        ]);
                    }

                    $leadData = $graphResponse->throw()->json();

                    // Require the fetched Meta lead identity and Form ID to match exactly.
                    $fetchedLeadId = (string) ($leadData['id'] ?? '');
                    $fetchedFormId = (string) ($leadData['form_id'] ?? '');

                    if (
                        $fetchedLeadId === '' ||
                        !hash_equals($leadId, $fetchedLeadId) ||
                        $fetchedFormId === '' ||
                        !hash_equals($configuredFormId, $fetchedFormId)
                    ) {
                        Log::warning('Fetched Meta lead does not match the organization selected form.', [
                            'meta_lead_id' => $leadId,
                            'page_id' => $pageId,
                            'organization_id' => $org->id,
                            'configured_form_id' => $configuredFormId,
                            'fetched_form_id' => $fetchedFormId ?: null,
                        ]);

                        continue;
                    }

                    // Convert Meta field_data into a usable key/value array.
                    $fields = [];

                    foreach (($leadData['field_data'] ?? []) as $field) {
                        $key = strtolower((string) ($field['name'] ?? ''));

                        if ($key !== '') {
                            $fields[$key] = $field['values'][0] ?? null;
                        }
                    }

                    // Standard contact fields.
                    $fullName = $fields['full_name'] ?? trim(
                        ($fields['first_name'] ?? '') . ' ' .
                        ($fields['last_name'] ?? '')
                    );

                    $city = $fields['city'] ?? $fields['town'] ?? null;
                    $email = $fields['email'] ?? null;
                    $phone = $fields['phone_number'] ?? $fields['phone'] ?? null;

                    // Common real-estate lead form questions.
                    $propertyAnswer = $this->findAnswer(
                        $fields,
                        [
                            'what_type_of_property',
                            'property_requirement',
                            'property_type',
                            'what_are_you_looking_for',
                        ]
                    );

                    $timeframeAnswer = $this->findAnswer(
                        $fields,
                        [
                            'when_are_you_looking_to_buy',
                            'buying_timeframe',
                            'purchase_timeline',
                            'when_do_you_plan',
                        ]
                    );

                    // Import the lead and initial history atomically.
                    $importResult = DB::transaction(function () use (
                        $leadId,
                        $org,
                        $fullName,
                        $email,
                        $phone,
                        $city,
                        $leadData,
                        $value,
                        $pageId,
                        $fields,
                        $propertyAnswer,
                        $timeframeAnswer,
                        $cfg
                    ) {
                        // Idempotency check: never overwrite an existing lead.
                        $existing = Lead::where('meta_lead_id', $leadId)->first();

                        if ($existing) {
                            return [
                                'status' => (int) $existing->org_id === (int) $org->id
                                    ? 'duplicate_same_org'
                                    : 'cross_tenant_conflict',
                                'existing_org_id' => (int) $existing->org_id,
                            ];
                        }

                        $lead = new Lead();

                        $lead->fill([
                            'org_id' => $org->id,
                            'name' => $fullName ?: 'Meta Lead',
                            'email' => $email,
                            'phone' => $phone,
                            'location_city' => $city,
                            'source' => 'meta_lead',
                            'stage' => 'new',
                            'lead_status' => 'new_lead',
                            'assigned_to' => null,

                            // Exactly one initial AI call is allowed.
                            'ai_initial_call_status' => 'pending',
                            'ai_initial_call_count' => 0,

                            // Meta lead identity and attribution.
                            'meta_lead_id' => $leadId,

                            'meta_created_time' =>
                                $leadData['created_time'] ??
                                $value['created_time'] ??
                                null,

                            'meta_ad_id' =>
                                $leadData['ad_id'] ??
                                $value['ad_id'] ??
                                null,

                            'meta_ad_name' => $leadData['ad_name'] ?? null,

                            'meta_adset_id' =>
                                $leadData['adset_id'] ??
                                $value['adgroup_id'] ??
                                null,

                            'meta_adset_name' => $leadData['adset_name'] ?? null,

                            'meta_campaign_id' => $leadData['campaign_id'] ?? null,

                            'meta_campaign_name' => $leadData['campaign_name'] ?? null,

                            'meta_form_id' =>
                                $leadData['form_id'] ??
                                $value['form_id'] ??
                                null,

                            'meta_form_name' => $cfg['form_name'] ?? null,

                            'meta_is_organic' => array_key_exists('is_organic', $leadData)
                                ? (bool) $leadData['is_organic']
                                : null,

                            'meta_platform' => $leadData['platform'] ?? null,

                            // Real-estate requirements.
                            'property_requirement' => $propertyAnswer,
                            'buying_timeframe' => $timeframeAnswer,

                            // Preserve complete Meta lead information.
                            'custom_fields' => [
                                'meta' => [
                                    'page_id' => $pageId,
                                    'leadgen_id' => $leadId,
                                ],
                                'answers' => $fields,
                                'raw_meta_lead' => $leadData,
                            ],
                        ]);

                        $lead->save();

                        LeadStatusHistory::create([
                            'lead_id' => $lead->id,
                            'org_id' => $org->id,
                            'changed_by' => null,
                            'from_status' => null,
                            'to_status' => 'new_lead',
                            'changed_at' => now(),
                            'change_source' => 'meta_webhook',
                            'change_reason' => 'New lead imported from Meta Lead Ads webhook.',
                        ]);

                        app(\App\Services\WhatsappJourneyTriggerService::class)
                            ->enrollForNewLead($lead);

                        return [
                            'status' => 'imported',
                            'lead' => $lead,
                        ];
                    });

                    if (($importResult['status'] ?? null) === 'duplicate_same_org') {
                        Log::info('Duplicate Meta lead notification ignored.', [
                            'meta_lead_id' => $leadId,
                            'organization_id' => $org->id,
                        ]);

                        continue;
                    }

                    if (($importResult['status'] ?? null) === 'cross_tenant_conflict') {
                        Log::critical('Meta lead ID is already assigned to a different organization. Import blocked.', [
                            'meta_lead_id' => $leadId,
                            'notification_organization_id' => $org->id,
                            'existing_organization_id' => $importResult['existing_org_id'] ?? null,
                            'page_id' => $pageId,
                        ]);

                        continue;
                    }

                    $importedLead = $importResult['lead'] ?? null;

                    if (!$importedLead instanceof Lead) {
                        throw new \RuntimeException('Meta lead import did not return a saved Lead model.');
                    }

                    Log::info('Meta Lead Ads lead imported successfully.', [
                        'lead_id' => $importedLead->id,
                        'meta_lead_id' => $leadId,
                        'organization_id' => $org->id,
                        'ai_initial_call_status' => 'pending',
                        'ai_initial_call_count' => 0,
                    ]);

                } catch (QueryException $e) {
                    // A concurrent delivery may win the global unique-index race.
                    $existing = Lead::where('meta_lead_id', $leadId)->first();

                    if ($existing) {
                        if ((int) $existing->org_id === (int) $org->id) {
                            Log::info('Concurrent duplicate Meta lead notification ignored.', [
                                'meta_lead_id' => $leadId,
                                'organization_id' => $org->id,
                            ]);
                        } else {
                            Log::critical('Concurrent Meta lead ID collision across organizations. Import blocked.', [
                                'meta_lead_id' => $leadId,
                                'notification_organization_id' => $org->id,
                                'existing_organization_id' => (int) $existing->org_id,
                                'page_id' => $pageId,
                            ]);
                        }

                        continue;
                    }

                    Log::error('Meta Lead Ads database import failed.', [
                        'leadgen_id' => $leadId,
                        'page_id' => $pageId,
                        'organization_id' => $org->id,
                        'error_class' => get_class($e),
                        'sqlstate' => $e->errorInfo[0] ?? (string) $e->getCode(),
                    ]);

                    return response('Lead database processing failed.', 500);

                } catch (Throwable $e) {
                    Log::error('Meta Lead Ads webhook processing failed.', [
                        'leadgen_id' => $leadId,
                        'page_id' => $pageId,
                        'organization_id' => $org->id,
                        'error_class' => get_class($e),
                    ]);

                    return response(
                        'Lead processing failed; Meta may retry this notification.',
                        500
                    );
                }
            }
        }

        return response()->json(['received' => true]);
    }

    /**
     * Find common real-estate form answers.
     */
    private function findAnswer(
        array $fields,
        array $preferredKeys
    ): ?string {
        foreach ($preferredKeys as $key) {
            if (!empty($fields[$key])) {
                return is_scalar($fields[$key])
                    ? (string) $fields[$key]
                    : json_encode($fields[$key]);
            }
        }

        foreach ($fields as $key => $value) {
            if (
                (
                    str_contains($key, 'type') ||
                    str_contains($key, 'property')
                ) &&
                (
                    str_contains($key, 'what') ||
                    str_contains($key, 'looking')
                )
            ) {
                return is_scalar($value)
                    ? (string) $value
                    : null;
            }

            if (
                (
                    str_contains($key, 'when') ||
                    str_contains($key, 'time') ||
                    str_contains($key, 'week')
                ) &&
                is_scalar($value)
            ) {
                return (string) $value;
            }
        }

        return null;
    }
}
