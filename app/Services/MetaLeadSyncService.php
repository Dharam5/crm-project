<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadStatusHistory;
use App\Models\Organization;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class MetaLeadSyncService
{
    private const PAGE_SIZE = 100;
    private const MAX_PAGES_PER_RUN = 5;

    /**
     * Import historical leads from the selected Meta Instant Form.
     * The encrypted organization meta_config stores only the opaque paging cursor,
     * never Meta's paging.next URL (which can contain an access token).
     */
    public function sync(Organization $organization): array
    {
        if (!$organization->is_active) {
            throw new RuntimeException('Meta sync is disabled for inactive organizations.');
        }

        $config = is_array($organization->meta_config) ? $organization->meta_config : [];
        $pageId = (string) ($organization->meta_page_id ?? '');
        $configuredPageId = (string) ($config['page_id'] ?? '');
        $selectedPageId = (string) ($config['selected_page']['id'] ?? '');
        $formId = (string) ($config['form_id'] ?? '');
        $accessToken = (string) ($config['page_access_token'] ?? $config['access_token'] ?? '');
        $forms = is_array($config['forms'] ?? null) ? $config['forms'] : [];

        if (
            $pageId === '' ||
            $configuredPageId !== $pageId ||
            $selectedPageId !== $pageId ||
            $formId === '' ||
            $accessToken === ''
        ) {
            throw new RuntimeException('The saved Meta Page connection is incomplete or inconsistent. Reconnect the Page before syncing.');
        }

        $selectedFormExists = collect($forms)->contains(
            fn ($form) => is_array($form) &&
                (string) ($form['id'] ?? '') === $formId
        );

        if (!$selectedFormExists) {
            throw new RuntimeException('The selected Lead Form is not part of the connected Page configuration. Reconnect the Page and select a valid form.');
        }

        $graphVersion = trim((string) config('services.meta.graph_version', 'v27.0'), '/');
        if ($graphVersion === '') {
            $graphVersion = 'v27.0';
        }

        $previous = is_array($config['lead_sync'] ?? null) ? $config['lead_sync'] : [];
        $cursor = null;
        if (($previous['form_id'] ?? null) === $formId) {
            $cursor = isset($previous['after_cursor']) && is_string($previous['after_cursor'])
                ? $previous['after_cursor']
                : null;
        }

        $stats = [
            'seen' => 0,
            'imported' => 0,
            'duplicates' => 0,
            'failed' => 0,
            'pages' => 0,
            'limit_reached' => false,
            'has_more' => false,
        ];
        $nextCursor = $cursor;
        $hasMore = false;

        for ($page = 0; $page < self::MAX_PAGES_PER_RUN; $page++) {
            $params = [
                'access_token' => $accessToken,
                'limit' => self::PAGE_SIZE,
                'fields' => implode(',', [
                    'id', 'created_time', 'field_data', 'form_id', 'ad_id', 'ad_name',
                    'adset_id', 'adset_name', 'campaign_id', 'campaign_name',
                    'is_organic', 'platform',
                ]),
            ];
            if ($nextCursor) {
                $params['after'] = $nextCursor;
            }

            $url = "https://graph.facebook.com/{$graphVersion}/{$formId}/leads";
            $response = Http::acceptJson()->timeout(40)->get($url, $params);
            if (!$response->successful()) {
                $body = $response->json();
                $message = is_array($body) ? ($body['error']['message'] ?? null) : null;
                Log::warning('Meta historical lead sync API request failed.', [
                    'organization_id' => $organization->id,
                    'form_id' => $formId,
                    'http_status' => $response->status(),
                    'meta_error' => is_string($message) ? mb_substr($message, 0, 300) : 'Unspecified Meta API error',
                ]);
                throw new RuntimeException('Meta could not return leads. Check the Page connection and lead retrieval permissions, then try again.');
            }

            $payload = $response->json();
            $leads = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $stats['pages']++;

            foreach ($leads as $metaLead) {
                if (!is_array($metaLead) || empty($metaLead['id'])) {
                    $stats['failed']++;
                    continue;
                }

                $stats['seen']++;
                $leadId = (string) $metaLead['id'];

                if (
                    empty($metaLead['form_id']) ||
                    (string) $metaLead['form_id'] !== $formId
                ) {
                    $stats['failed']++;
                    Log::warning('Meta historical sync rejected a lead with an unexpected form ID.', [
                        'organization_id' => $organization->id,
                        'expected_form_id' => $formId,
                    ]);
                    continue;
                }

                if (Lead::where('meta_lead_id', $leadId)->exists()) {
                    $stats['duplicates']++;
                    continue;
                }

                try {
                    if ($this->importLead($organization, $metaLead, $formId, $config)) {
                        $stats['imported']++;
                    } else {
                        $stats['duplicates']++;
                    }
                } catch (QueryException $e) {
                    // The unique meta_lead_id index is the final concurrency-safe duplicate guard.
                    if (Lead::where('meta_lead_id', $leadId)->exists()) {
                        $stats['duplicates']++;
                    } else {
                        $stats['failed']++;
                        Log::warning('Meta lead could not be imported.', [
                            'organization_id' => $organization->id,
                            'meta_lead_id' => $leadId,
                            'exception' => get_class($e),
                        ]);
                    }
                } catch (Throwable $e) {
                    $stats['failed']++;
                    Log::warning('Meta lead could not be imported.', [
                        'organization_id' => $organization->id,
                        'meta_lead_id' => $leadId,
                        'exception' => get_class($e),
                    ]);
                }
            }

            // Do not advance the cursor if any record on this page failed.
            // Successfully imported records will be skipped as duplicates on retry.
            if ($stats['failed'] > 0) {
                throw new RuntimeException(
                    'Some Meta leads could not be imported. The pagination cursor was not advanced; retry this batch after checking the application log.'
                );
            }

            $paging = is_array($payload['paging'] ?? null) ? $payload['paging'] : [];
            $hasMore = !empty($paging['next']);
            $after = $paging['cursors']['after'] ?? null;
            if ($hasMore && is_string($after) && $after !== '') {
                $nextCursor = $after;
            } elseif ($hasMore) {
                // Do not store or reuse paging.next: it may contain the access token.
                throw new RuntimeException('Meta returned an incomplete pagination cursor. Please retry the sync.');
            } else {
                $nextCursor = null;
                break;
            }
        }

        $stats['has_more'] = $hasMore;
        $stats['limit_reached'] = $hasMore && $stats['pages'] >= self::MAX_PAGES_PER_RUN;

        $config['lead_sync'] = [
            'form_id' => $formId,
            'after_cursor' => $hasMore ? $nextCursor : null,
            'has_more' => $hasMore,
            'last_sync_at' => now()->toDateTimeString(),
            'seen' => $stats['seen'],
            'imported' => $stats['imported'],
            'duplicates' => $stats['duplicates'],
            'failed' => $stats['failed'],
            'pages' => $stats['pages'],
        ];
        $organization->meta_config = $config;
        $organization->save();

        return $stats;
    }

    private function importLead(Organization $organization, array $metaLead, string $formId, array $config): bool
    {
        if (
            empty($metaLead['form_id']) ||
            (string) $metaLead['form_id'] !== $formId
        ) {
            throw new RuntimeException('Meta returned a lead outside the selected Instant Form.');
        }

        $answers = [];
        foreach (($metaLead['field_data'] ?? []) as $field) {
            if (!is_array($field) || empty($field['name'])) {
                continue;
            }
            $values = $field['values'] ?? [];
            $answers[(string) $field['name']] = is_array($values)
                ? implode(', ', array_map(static fn ($value) => is_scalar($value) ? (string) $value : '', $values))
                : (is_scalar($values) ? (string) $values : '');
        }

        $fullName = $this->answer($answers, ['full_name', 'name']);
        if ($fullName === '') {
            $fullName = trim($this->answer($answers, ['first_name']) . ' ' . $this->answer($answers, ['last_name']));
        }
        if ($fullName === '') {
            $fullName = 'Meta Lead ' . substr((string) $metaLead['id'], -6);
        }

        $createdAt = null;
        if (!empty($metaLead['created_time'])) {
            try {
                $createdAt = Carbon::parse($metaLead['created_time']);
            } catch (Throwable) {
                $createdAt = null;
            }
        }

        return DB::transaction(function () use ($organization, $metaLead, $formId, $config, $answers, $fullName, $createdAt) {
            // Check again inside the transaction. The unique index handles concurrent inserts.
            if (Lead::where('meta_lead_id', (string) $metaLead['id'])->exists()) {
                return false;
            }

            $lead = Lead::create([
                'org_id' => $organization->id,
                'name' => mb_substr($fullName, 0, 255),
                'email' => $this->nullableAnswer($answers, ['email']),
                'phone' => $this->nullableAnswer($answers, ['phone_number', 'phone', 'mobile_number']),
                'location_city' => $this->nullableAnswer($answers, ['city', 'town']),
                'source' => 'meta_lead',
                'meta_lead_id' => (string) $metaLead['id'],
                'stage' => 'new',
                'lead_status' => 'new_lead',
                'assigned_to' => null,
                'meta_created_time' => $createdAt,
                'meta_ad_id' => $metaLead['ad_id'] ?? null,
                'meta_ad_name' => $metaLead['ad_name'] ?? null,
                'meta_adset_id' => $metaLead['adset_id'] ?? null,
                'meta_adset_name' => $metaLead['adset_name'] ?? null,
                'meta_campaign_id' => $metaLead['campaign_id'] ?? null,
                'meta_campaign_name' => $metaLead['campaign_name'] ?? null,
                'meta_form_id' => $metaLead['form_id'] ?? $formId,
                'meta_form_name' => $config['form_name'] ?? null,
                'meta_is_organic' => $metaLead['is_organic'] ?? null,
                'meta_platform' => $metaLead['platform'] ?? null,
                'property_requirement' => $this->nullableAnswer($answers, ['property_requirement', 'property_type', 'looking_for', 'requirement']),
                'buying_timeframe' => $this->nullableAnswer($answers, ['buying_timeframe', 'purchase_timeline', 'when_to_buy', 'timeframe']),
                // Historical backfill must never enter the one-time AI call queue.
                'ai_initial_call_status' => 'not_applicable',
                'ai_initial_call_count' => 0,
                'custom_fields' => [
                    'meta_page_id' => $organization->meta_page_id,
                    'meta_form_id' => $formId,
                    'meta_answers' => $answers,
                    'raw_meta_lead' => $metaLead,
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
                'change_reason' => 'Historical lead imported from Meta Instant Form.',
            ]);

            return true;
        });
    }

    private function answer(array $answers, array $keys): string
    {
        foreach ($keys as $key) {
            foreach ($answers as $name => $value) {
                if (strtolower((string) $name) === strtolower($key) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }
        return '';
    }

    private function nullableAnswer(array $answers, array $keys): ?string
    {
        $value = $this->answer($answers, $keys);
        return $value === '' ? null : mb_substr($value, 0, 255);
    }
}
