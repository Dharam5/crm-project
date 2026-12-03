<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MetaCapiService
{
    // Lead status → Meta standard event mapping
    public const STATUS_EVENT_MAP = [
        'new_lead'               => 'Lead',
        'qualified'              => 'ViewContent',
        'site_visit_scheduled'   => 'Schedule',
        'site_visit_completed'   => 'InitiateCheckout',
        'booked'                 => 'Purchase',
    ];

    // Statuses that do NOT fire CAPI events
    private const NO_EVENT_STATUSES = ['not_qualified'];

    // ── Queue a CAPI event for a lead status change ───────────────────
    public function queueStatusEvent(Organization $org, Lead $lead, string $newStatus): ?int
    {
        if (
            !$org->exists ||
            !$org->is_active ||
            !$lead->exists ||
            (int) $lead->org_id !== (int) $org->id ||
            !DB::table('leads')
                ->where('id', $lead->id)
                ->where('org_id', $org->id)
                ->exists()
        ) {
            throw new \RuntimeException(
                'CAPI lead does not belong to the active organization.'
            );
        }

        if (in_array($newStatus, self::NO_EVENT_STATUSES, true)) {
            return null;
        }

        $eventName = self::STATUS_EVENT_MAP[$newStatus] ?? null;
        if (!$eventName) {
            return null;
        }

        $cfg = $this->config($org);
        if (empty($cfg['pixel_id']) || empty($cfg['access_token'])) {
            return null;
        }

        $eventId  = 'crm-' . $org->id . '-' . $lead->id . '-' . $newStatus . '-' . time();

        // Deduplicate: don't re-queue the same event within 10 minutes
        $recent = DB::table('meta_capi_events')
            ->where('org_id', $org->id)
            ->where('lead_id', $lead->id)
            ->where('event_name', $eventName)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->exists();

        if ($recent) {
            return null;
        }

        $userData = $this->buildUserData($lead);
        $payload  = $this->buildPayload($eventName, $eventId, $userData, $lead, $cfg);

        return DB::table('meta_capi_events')->insertGetId([
            'org_id'      => $org->id,
            'lead_id'     => $lead->id,
            'pixel_id'    => $cfg['pixel_id'],
            'event_name'  => $eventName,
            'event_id'    => $eventId,
            'payload'     => json_encode($payload),
            'user_data'   => json_encode($userData),
            'status'      => 'pending',
            'attempts'    => 0,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    // ── Send all pending events (called by scheduler) ─────────────────
    public function processPending(int $limit = 20): array
    {
        $results = ['sent' => 0, 'failed' => 0, 'unknown' => 0, 'skipped' => 0];

        $pending = DB::table('meta_capi_events')
            ->where('status', 'pending')
            ->where('attempts', '<', 3)
            ->where(function ($q) {
                $q->whereNull('next_retry_at')
                  ->orWhere('next_retry_at', '<=', now());
            })
            ->orderBy('created_at')
            ->limit(max(1, min($limit, 100)))
            ->get();

        foreach ($pending as $event) {
            // Claim only this exact event, tenant, status and attempt count.
            $claimed = DB::table('meta_capi_events')
                ->where('id', $event->id)
                ->where('org_id', $event->org_id)
                ->where('status', 'pending')
                ->where('attempts', $event->attempts)
                ->update([
                    'status' => 'processing',
                    'attempts' => (int) $event->attempts + 1,
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                continue;
            }

            $scope = DB::table('meta_capi_events')
                ->where('id', $event->id)
                ->where('org_id', $event->org_id)
                ->where('status', 'processing');

            try {
                $org = Organization::query()
                    ->whereKey($event->org_id)
                    ->where('is_active', true)
                    ->first();

                if (
                    !$org ||
                    !$event->lead_id ||
                    !DB::table('leads')
                        ->where('id', $event->lead_id)
                        ->where('org_id', $event->org_id)
                        ->exists()
                ) {
                    $scope->update([
                        'status' => 'skipped',
                        'error_message' => 'Organization or tenant-owned lead unavailable.',
                        'next_retry_at' => null,
                        'updated_at' => now(),
                    ]);
                    $results['skipped']++;
                    continue;
                }

                $cfg = $this->config($org);

                if (
                    empty($cfg['pixel_id']) ||
                    empty($cfg['access_token']) ||
                    (string) $cfg['pixel_id'] !== (string) $event->pixel_id
                ) {
                    $scope->update([
                        'status' => 'skipped',
                        'error_message' => 'Tenant pixel configuration unavailable or mismatched.',
                        'next_retry_at' => null,
                        'updated_at' => now(),
                    ]);
                    $results['skipped']++;
                    continue;
                }

                $payload = json_decode($event->payload, true);

                if (
                    !is_array($payload) ||
                    !isset($payload['data']) ||
                    !is_array($payload['data'])
                ) {
                    throw new \RuntimeException('Invalid queued CAPI payload.');
                }

                $response = $this->sendToMeta($cfg, $payload);

                $scope->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'response_code' => (string) $response['status'],
                    'response_message' => 'Accepted by Meta.',
                    'error_message' => null,
                    'next_retry_at' => null,
                    'updated_at' => now(),
                ]);

                $results['sent']++;
            } catch (\Throwable $e) {
                // The provider may have accepted the event before a timeout or
                // transport error. Keep the outcome unknown and never auto-retry.
                $scope->update([
                    'status' => 'unknown',
                    'error_message' => 'Delivery outcome uncertain. Verify in Meta Events Manager before any manual action.',
                    'next_retry_at' => null,
                    'updated_at' => now(),
                ]);

                Log::warning('Meta CAPI delivery requires reconciliation.', [
                    'event_id' => $event->id,
                    'org_id' => $event->org_id,
                    'exception' => get_class($e),
                ]);

                $results['unknown']++;
            }
        }

        return $results;
    }

    // ── Send to Meta Conversions API ──────────────────────────────────
    private function sendToMeta(array $cfg, array $payload): array
    {
        $version = $cfg['graph_api_version'] ?? 'v23.0';
        $pixelId = $cfg['pixel_id'];
        $token   = $cfg['access_token'];
        $url     = "https://graph.facebook.com/{$version}/{$pixelId}/events?access_token={$token}";

        $response = Http::timeout(20)->post($url, $payload);

        if (!$response->successful()) {
            throw new \RuntimeException(
                'Meta CAPI request failed with HTTP status '
                . $response->status() . '.'
            );
        }

        return ['status' => $response->status()];
    }

    // ── Build CAPI payload ─────────────────────────────────────────────
    private function buildPayload(string $eventName, string $eventId, array $userData, Lead $lead, array $cfg): array
    {
        $event = [
            'event_name'       => $eventName,
            'event_id'         => $eventId,
            'event_time'       => time(),
            'action_source'    => 'crm',
            'user_data'        => $userData,
            'custom_data'      => [
                'lead_id'     => $lead->id,
                'lead_source' => $lead->source,
                'lead_score'  => $lead->score ?? 0,
            ],
        ];

        if ($eventName === 'Purchase' && $lead->bill_per_month) {
            $event['custom_data']['value']    = (float) $lead->bill_per_month;
            $event['custom_data']['currency'] = 'INR';
        }

        return [
            'data'       => [$event],
            'test_event_code' => $cfg['test_event_code'] ?? null,
        ];
    }

    // ── Hash PII for user_data ────────────────────────────────────────
    private function buildUserData(Lead $lead): array
    {
        $ud = [];

        if ($lead->phone) {
            // Normalize Indian phone: strip spaces/dashes, add +91 if needed
            $phone = preg_replace('/\D/', '', $lead->phone);
            if (strlen($phone) === 10) {
                $phone = '91' . $phone;
            }
            $ud['ph'] = hash('sha256', $phone);
        }

        if ($lead->email) {
            $ud['em'] = hash('sha256', strtolower(trim($lead->email)));
        }

        if ($lead->location_city) {
            $ud['ct'] = hash('sha256', strtolower(trim($lead->location_city)));
        }

        // Always include country = India
        $ud['country'] = hash('sha256', 'in');

        return $ud;
    }

    // ── Get org CAPI config ───────────────────────────────────────────
    private function config(Organization $org): array
    {
        return is_array($org->meta_config) ? $org->meta_config : (json_decode((string)$org->meta_config, true) ?? []);
    }
}
