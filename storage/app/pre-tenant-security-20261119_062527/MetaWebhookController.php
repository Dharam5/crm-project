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
            return response('Invalid signature', 403);
        }

        $payload = json_decode($raw, true) ?: [];

        if (($payload['object'] ?? null) !== 'page') {
            return response()->json(['received' => true]);
        }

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
                $org = Organization::where('meta_page_id', $pageId)->first();

                if (!$org) {
                    Log::warning(
                        'Meta Lead Ads notification received for an unconnected Page.',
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

                    // If a specific form is selected, ignore other forms.
                    if (
                        !empty($cfg['form_id']) &&
                        (string) $cfg['form_id'] !==
                        (string) ($value['form_id'] ?? '')
                    ) {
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
                    $leadData = Http::timeout(25)->get(
                        'https://graph.facebook.com/' . $graphVersion . '/' . $leadId,
                        [
                            'fields' => 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,is_organic,platform',
                            'access_token' => $token,
                        ]
                    )->throw()->json();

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
                    $importedLead = DB::transaction(function () use (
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
                            return null;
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
                        ]);

                        return $lead;
                    });

                    if (!$importedLead) {
                        Log::info('Duplicate Meta lead notification ignored.', [
                            'meta_lead_id' => $leadId,
                            'organization_id' => $org->id,
                        ]);

                        continue;
                    }

                    Log::info('Meta Lead Ads lead imported successfully.', [
                        'lead_id' => $importedLead->id,
                        'meta_lead_id' => $leadId,
                        'organization_id' => $org->id,
                        'ai_initial_call_status' => 'pending',
                        'ai_initial_call_count' => 0,
                    ]);

                } catch (QueryException $e) {
                    // Concurrent webhook deliveries can race on the unique
                    // meta_lead_id index. Treat an already-created lead as a
                    // duplicate; do not turn a successful import into a retry.
                    if (Lead::where('meta_lead_id', $leadId)->exists()) {
                        Log::info('Concurrent duplicate Meta lead notification ignored.', [
                            'meta_lead_id' => $leadId,
                            'organization_id' => $org->id,
                        ]);

                        continue;
                    }

                    Log::error('Meta Lead Ads database import failed.', [
                        'leadgen_id' => $leadId,
                        'page_id' => $pageId,
                        'organization_id' => $org->id,
                        'error' => $e->getMessage(),
                    ]);

                    return response('Lead database processing failed.', 500);

                } catch (Throwable $e) {
                    Log::error('Meta Lead Ads webhook processing failed.', [
                        'leadgen_id' => $leadId,
                        'page_id' => $pageId,
                        'organization_id' => $org->id,
                        'error' => $e->getMessage(),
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
