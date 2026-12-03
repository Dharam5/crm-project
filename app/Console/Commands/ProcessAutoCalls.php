<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\Lead;
use App\Models\CrmCall;
use App\Services\DograhService;
use App\Services\OrganizationEntitlementService;
use App\Exceptions\CallPreflightRejectedException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProcessAutoCalls extends Command
{
    protected $signature = 'crm:auto-calls {--limit=100}';

    protected $description = 'Initiate exactly one initial AI call for each eligible new lead';

    public function handle(DograhService $dograh, OrganizationEntitlementService $entitlements): int
    {
        $started = 0;
        $attempted = 0;
        $unknown = 0;

        $limit = max(1, min(500, (int) $this->option('limit')));

        foreach (Organization::where('is_active', true)->get() as $org) {
            if (!$entitlements->allowsAiCalling($org)) {
                continue;
            }

            if ($attempted >= $limit) {
                break;
            }

            $lock = Cache::lock('crm:auto-call-org-' . $org->id, 900);

            if (!$lock->get()) {
                continue;
            }

            try {
                $cfg = is_array($org->dograh_config)
                    ? $org->dograh_config
                    : [];

                // Provider credentials are centrally managed.
                $apiKey = config('services.dograh.api_key');
                $agentId = config('services.dograh.agent_id');
                $baseUrl = config('services.dograh.base_url');

                if (!$apiKey || !$agentId || !$baseUrl) {
                    $this->warn("Organization {$org->id}: Dograh credentials incomplete.");
                    continue;
                }

                $maxConcurrent = max(
                    1,
                    min(100, (int) ($cfg['max_concurrent'] ?? 1))
                );

                $active = CrmCall::where('org_id', $org->id)
                    ->whereIn('status', ['dialing', 'ringing', 'in_progress'])
                    ->count();

                $slots = max(0, $maxConcurrent - $active);

                if ($slots < 1) {
                    continue;
                }

                // Leads without phone numbers cannot be called.
                Lead::where('org_id', $org->id)
                    ->where('ai_initial_call_status', 'pending')
                    ->where(function ($query) {
                        $query->whereNull('phone')
                            ->orWhere('phone', '');
                    })
                    ->update([
                        'ai_initial_call_status' => 'ineligible',
                    ]);

                $remaining = $limit - $attempted;

                $leads = Lead::where('org_id', $org->id)
                    ->where('ai_initial_call_status', 'pending')
                    ->where('ai_initial_call_count', 0)
                    ->whereNotNull('phone')
                    ->where('phone', '!=', '')
                    ->orderBy('created_at')
                    ->limit(min($slots, $remaining))
                    ->get();

                foreach ($leads as $candidate) {
                    if ($attempted >= $limit) {
                        break 2;
                    }

                    // Policy checks happen before claiming; blocked leads stay pending.
                    try {
                        $dograh->assertCallPolicy($org, $candidate);
                    } catch (CallPreflightRejectedException $e) {
                        $this->line(
                            "Lead {$candidate->id} remains pending: {$e->getMessage()}"
                        );
                        continue;
                    }

                    // Conditional UPDATE atomically claims a tenant-owned lead.
                    $claimed = DB::table('leads')
                        ->where('id', $candidate->id)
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
                        continue;
                    }

                    $attempted++;

                    // Reload the lead through the same tenant boundary.
                    $claimedLead = Lead::query()
                        ->whereKey($candidate->id)
                        ->where('org_id', $org->id)
                        ->first();

                    if (!$claimedLead) {
                        DB::table('leads')
                            ->where('id', $candidate->id)
                            ->where('org_id', $org->id)
                            ->where('ai_initial_call_status', 'claimed')
                            ->update([
                                'ai_initial_call_status' => 'unknown',
                                'ai_initial_call_outcome' => 'lead_unavailable_after_claim',
                                'updated_at' => now(),
                            ]);

                        $unknown++;
                        continue;
                    }

                    try {
                        $dograh->initiateCall(
                            $org,
                            $claimedLead,
                            'ai_initial'
                        );

                        $started++;
                    } catch (CallPreflightRejectedException $e) {
                        // No provider request was made; safely release the claim.
                        $released = DB::table('leads')
                            ->where('id', $candidate->id)
                            ->where('org_id', $org->id)
                            ->where('ai_initial_call_status', 'claimed')
                            ->where('ai_initial_call_count', 1)
                            ->update([
                                'ai_initial_call_status' => 'pending',
                                'ai_initial_call_count' => 0,
                                'ai_initial_call_attempted_at' => null,
                                'updated_at' => now(),
                            ]);

                        if ($released === 1) {
                            $attempted--;
                        }

                        $this->line(
                            "Lead {$candidate->id} returned to pending: {$e->getMessage()}"
                        );
                    } catch (\Throwable $e) {
                        // Never retry automatically: the provider may have
                        // accepted the request even if our connection failed.
                        report($e);

                        Lead::whereKey($candidate->id)
                            ->where('org_id', $org->id)
                            ->where('ai_initial_call_status', 'claimed')
                            ->update([
                                'ai_initial_call_status' => 'unknown',
                                'ai_initial_call_outcome' => 'provider_result_unknown',
                                'updated_at' => now(),
                            ]);

                        $unknown++;

                        $this->error(
                            "Lead {$candidate->id}: provider result unknown; no retry will be made."
                        );
                    }
                }
            } finally {
                $lock->release();
            }
        }

        $this->info("Initial AI call attempts claimed: {$attempted}");
        $this->info("Initial AI calls started: {$started}");
        $this->info("Uncertain provider results: {$unknown}");

        return self::SUCCESS;
    }
}
