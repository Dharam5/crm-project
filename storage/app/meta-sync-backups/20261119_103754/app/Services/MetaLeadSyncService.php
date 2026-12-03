<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

class MetaLeadSyncService
{
    private const MAX_PAGES = 5;
    private const PAGE_SIZE = 100;

    public function sync(Organization $organization): array
    {
        $config = $organization->meta_config ?? [];
        $pageId = (string) ($organization->meta_page_id ?? '');
        $formId = (string) ($config['form_id'] ?? '');
        $token = $config['page_access_token'] ?? $config['access_token'] ?? null;

        if ($pageId === '' || $formId === '' || !$token) {
            throw new RuntimeException('Connect a Facebook Page, select a Lead Form, and ensure its Page access token is saved before syncing.');
        }

        // If the saved forms list is present, ensure the selected form still belongs to this Page.
        if (!empty($config['forms']) && !collect($config['forms'])->contains(fn ($form) => (string) ($form['id'] ?? '') === $formId)) {
            throw new RuntimeException('The selected form is no longer in the connected Page form list. Reconnect the Page and select the form again.');
        }

        $version = config('services.meta.graph_version', 'v27.0');
        $url = 'https://graph.facebook.com/' . $version . '/' . rawurlencode($formId) . '/leads';
        $params = [
            'access_token' => $token,
            'fields' => 'id,created_time,field_data,form_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,is_organic,platform',
            'limit' => self::PAGE_SIZE,
        ];

        $seen = 0;
        $imported = 0;
        $duplicates = 0;
        $failed = 0;
        $pageCount = 0;

        while ($url && $pageCount < self::MAX_PAGES) {
            $response = $pageCount === 0
                ? Http::timeout(30)->get($url, $params)
                : Http::timeout(30)->get($url);

            if (!$response->successful()) {
                $message = $response->json('error.message') ?: 'Meta Graph API returned HTTP ' . $response->status();
                throw new RuntimeException('Meta could not return form leads: ' . $message);
            }

            $body = $response->json();
            if (!is_array($body) || !isset($body['data']) || !is_array($body['data'])) {
                throw new RuntimeException('Meta returned an unexpected response while reading the selected form.');
            }

            foreach ($body['data'] as $leadData) {
                $leadId = (string) ($leadData['id'] ?? '');
                if ($leadId === '') {
                    $failed++;
                    continue;
                }
                $seen++;

                if (Lead::where('meta_lead_id', $leadId)->exists()) {
                    $duplicates++;
                    continue;
                }

                try {
                    if ($this->importLead($organization, $pageId, $formId, $config, $leadData)) {
                        $imported++;
                    } else {
                        $duplicates++;
                    }
                } catch (QueryException $e) {
                    // A webhook or another sync may have inserted the same Meta ID concurrently.
                    if (Lead::where('meta_lead_id', $leadId)->exists()) {
                        $duplicates++;
                    } else {
                        $failed++;
                        report($e);
                    }
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                }
            }

            $pageCount++;
            $url = data_get($body, 'paging.next');
        }

        $config['lead_sync'] = array_merge($config['lead_sync'] ?? [], [
            'last_sync_at' => now()->toIso8601String(),
            'last_sync_seen' => $seen,
            'last_sync_imported' => $imported,
            'last_sync_duplicates' => $duplicates,
            'last_sync_failed' => $failed,
            'last_sync_pages' => $pageCount,
            'last_sync_limit_reached' => $pageCount >= self::MAX_PAGES && !empty($url),
        ]);
        $organization->meta_config = $config;
        $organization->save();

        return compact('seen', 'imported', 'duplicates', 'failed', 'pageCount') + [
            'limit_reached' => $pageCount >= self::MAX_PAGES && !empty($url),
        ];
    }

    private function importLead(Organization $organization, string $pageId, string $formId, array $config, array $data): bool
    {
        $leadId = (string) $data['id'];
        $fields = [];
        foreach (($data['field_data'] ?? []) as $field) {
            $key = strtolower(trim((string) ($field['name'] ?? '')));
            if ($key !== '') {
                $values = $field['values'] ?? [];
                $fields[$key] = $values[0] ?? null;
            }
        }

        $fullName = $fields['full_name'] ?? trim((string) ($fields['first_name'] ?? '') . ' ' . (string) ($fields['last_name'] ?? ''));
        $email = $fields['email'] ?? null;
        $phone = $fields['phone_number'] ?? $fields['phone'] ?? null;
        $city = $fields['city'] ?? $fields['town'] ?? null;
        $property = $this->findAnswer($fields, ['what_type_of_property', 'property_requirement', 'property_type', 'what_are_you_looking_for']);
        $timeframe = $this->findAnswer($fields, ['when_are_you_looking_to_buy', 'buying_timeframe', 'purchase_timeline', 'when_do_you_plan']);

        return DB::transaction(function () use ($organization, $pageId, $formId, $config, $data, $leadId, $fields, $fullName, $email, $phone, $city, $property, $timeframe) {
            if (Lead::where('meta_lead_id', $leadId)->lockForUpdate()->exists()) {
                return false;
            }

            $lead = Lead::create([
                'org_id' => $organization->id,
                'name' => $fullName ?: 'Meta Lead',
                'email' => is_scalar($email) ? $email : null,
                'phone' => is_scalar($phone) ? $phone : null,
                'location_city' => is_scalar($city) ? $city : null,
                'source' => 'meta_lead',
                'meta_lead_id' => $leadId,
                'stage' => 'new',
                'lead_status' => 'new_lead',
                'assigned_to' => null,
                'meta_created_time' => $data['created_time'] ?? null,
                'meta_ad_id' => $data['ad_id'] ?? null,
                'meta_ad_name' => $data['ad_name'] ?? null,
                'meta_adset_id' => $data['adset_id'] ?? null,
                'meta_adset_name' => $data['adset_name'] ?? null,
                'meta_campaign_id' => $data['campaign_id'] ?? null,
                'meta_campaign_name' => $data['campaign_name'] ?? null,
                'meta_form_id' => $data['form_id'] ?? $formId,
                'meta_form_name' => $config['form_name'] ?? null,
                'meta_is_organic' => array_key_exists('is_organic', $data) ? (bool) $data['is_organic'] : null,
                'meta_platform' => $data['platform'] ?? null,
                'property_requirement' => $property,
                'buying_timeframe' => $timeframe,
                // Backfilled leads are historical records: do not place them in the one-time AI call queue.
                'ai_initial_call_status' => 'not_applicable',
                'ai_initial_call_count' => 0,
                'custom_fields' => [
                    'meta' => ['page_id' => $pageId, 'leadgen_id' => $leadId],
                    'answers' => $fields,
                    'raw_meta_lead' => $data,
                    'import_method' => 'manual_meta_sync',
                ],
            ]);

            LeadStatusHistory::create([
                'lead_id' => $lead->id,
                'org_id' => $organization->id,
                'changed_by' => null,
                'from_status' => null,
                'to_status' => 'new_lead',
                'changed_at' => now(),
                'change_source' => 'meta_sync',
                'change_reason' => 'Imported from Meta Lead Ads form sync',
            ]);

            return true;
        });
    }

    private function findAnswer(array $fields, array $preferredKeys): ?string
    {
        foreach ($preferredKeys as $key) {
            if (!empty($fields[$key])) {
                return is_scalar($fields[$key]) ? (string) $fields[$key] : json_encode($fields[$key]);
            }
        }

        foreach ($fields as $key => $value) {
            if ((str_contains($key, 'type') || str_contains($key, 'property')) &&
                (str_contains($key, 'what') || str_contains($key, 'looking')) && is_scalar($value)) {
                return (string) $value;
            }
            if ((str_contains($key, 'when') || str_contains($key, 'time') || str_contains($key, 'week')) && is_scalar($value)) {
                return (string) $value;
            }
        }

        return null;
    }
}
