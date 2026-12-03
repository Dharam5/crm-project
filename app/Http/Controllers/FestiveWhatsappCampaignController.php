<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappPhoneNumberService;
use App\Services\FestiveWhatsappCampaignService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FestiveWhatsappCampaignController extends Controller
{
    private const LEAD_STATUSES = [
        'new_lead',
        'qualified',
        'site_visit_scheduled',
        'site_visit_completed',
        'booked',
    ];

    private function organization(Request $request): Organization
    {
        $id = (int) ($request->user()->org_id ?? session('active_org_id'));

        abort_unless($id > 0, 403, 'No active organization.');

        $organization = Organization::query()
            ->whereKey($id)
            ->where('is_active', true)
            ->first();

        abort_unless($organization, 403, 'Active organization not found.');

        $entitlements = app(OrganizationEntitlementService::class);

        abort_unless(
            $entitlements->allows($organization, 'festive_whatsapp_campaigns')
            && $entitlements->allowsWhatsApp($organization),
            403,
            'Festive & Offers Campaigns require AUTOLEAD PRO and enabled WhatsApp automation.'
        );

        return $organization;
    }

    public function index(Request $request)
    {
        $org = $this->organization($request);

        abort_unless(
            Schema::hasTable('festive_whatsapp_campaigns')
            && Schema::hasTable('festive_whatsapp_campaign_executions'),
            503,
            'Festive campaign tables are not installed yet.'
        );

        $campaigns = DB::table('festive_whatsapp_campaigns')
            ->where('org_id', $org->id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        $staleClaims = DB::table('festive_whatsapp_campaign_executions')
            ->select('campaign_id', DB::raw('COUNT(*) AS aggregate'))
            ->where('org_id', $org->id)
            ->where('delivery_status', 'pending')
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<=', now()->subMinutes(30))
            ->groupBy('campaign_id')
            ->pluck('aggregate', 'campaign_id');

        foreach ($campaigns as $campaign) {
            $campaign->stale_claim_count = (int) ($staleClaims[$campaign->id] ?? 0);
        }

        $templates = Schema::hasTable('whatsapp_message_templates')
            ? DB::table('whatsapp_message_templates')
                ->where('org_id', $org->id)
                ->where('status', 'approved')
                ->where('category', 'marketing')
                ->orderBy('name')
                ->get(['name', 'language', 'category', 'status', 'components'])
            : collect();

        return view('centers.festive', compact('campaigns', 'templates'));
    }

    public function save(Request $request)
    {
        $org = $this->organization($request);

        abort_unless(Schema::hasTable('festive_whatsapp_campaigns'), 503);

        $data = $request->validate([
            'name' => 'required|string|max:150',
            'campaign_type' => 'required|in:text,image,video',
            'lead_statuses' => 'required|array|min:1',
            'lead_statuses.*' => 'required|in:' . implode(',', self::LEAD_STATUSES),
            'template_name' => ['nullable', 'string', 'max:255', 'regex:/^[a-zA-Z0-9_]+$/'],
            'template_language' => 'nullable|string|max:35',
            'message_text' => 'nullable|string|max:4096',
            'template_variables' => 'nullable|array|max:20',
            'template_variables.*' => 'nullable|string|max:1024',
            'media' => 'nullable|file',
        ]);

        $type = $data['campaign_type'];
        $file = $request->file('media');

        $templateVariables = [];
        foreach (($data['template_variables'] ?? []) as $value) {
            foreach (preg_split('/\\r\\n|\\r|\\n/', (string) $value) as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $templateVariables[] = $line;
                }
            }
        }

        if (count($templateVariables) > 20) {
            throw ValidationException::withMessages([
                'template_variables' => 'A maximum of 20 template variables is allowed.',
            ]);
        }

        if ($type === 'image') {
            if (!$file) {
                throw ValidationException::withMessages([
                    'media' => 'An image is required for an image campaign.',
                ]);
            }

            $request->validate([
                'media' => 'required|file|mimes:jpg,jpeg,png|max:5120',
            ]);
        } elseif ($type === 'video') {
            if (!$file) {
                throw ValidationException::withMessages([
                    'media' => 'An MP4 video is required for a video campaign.',
                ]);
            }

            $request->validate([
                'media' => 'required|file|mimes:mp4|max:25600',
            ]);
        } elseif ($file) {
            throw ValidationException::withMessages([
                'media' => 'Text campaigns cannot contain an attachment.',
            ]);
        }

        $campaignId = DB::table('festive_whatsapp_campaigns')->insertGetId([
            'org_id' => $org->id,
            'created_by' => $request->user()->id,
            'name' => trim($data['name']),
            'campaign_type' => $type,
            'lead_statuses' => json_encode(
                array_values(array_unique($data['lead_statuses'])),
                JSON_THROW_ON_ERROR
            ),
            'template_name' => $data['template_name'] ?? null,
            'template_language' => $data['template_language'] ?? 'en',
            'message_text' => trim((string) ($data['message_text'] ?? '')),
            'template_variables' => json_encode(
                $templateVariables,
                JSON_THROW_ON_ERROR
            ),
            'status' => 'draft',
            'audience_count' => 0,
            'eligible_count' => 0,
            'sent_count' => 0,
            'delivered_count' => 0,
            'failed_count' => 0,
            'unknown_count' => 0,
            'replied_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($file) {
            $extension = strtolower($file->getClientOriginalExtension());

            $path = 'whatsapp-festive-campaigns/org_' . $org->id
                . '/campaign_' . $campaignId . '/' . Str::uuid() . '.' . $extension;

            try {
                $stored = $file->storeAs(
                    dirname($path),
                    basename($path),
                    'local'
                );

                if (!$stored) {
                    throw new \RuntimeException('Private media storage failed.');
                }

                DB::table('festive_whatsapp_campaigns')
                    ->where('org_id', $org->id)
                    ->where('id', $campaignId)
                    ->update([
                        'media_path' => $path,
                        'media_original_name' => $file->getClientOriginalName(),
                        'media_mime_type' => $file->getMimeType(),
                        'media_size' => $file->getSize(),
                        'updated_at' => now(),
                    ]);
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($path);

                DB::table('festive_whatsapp_campaigns')
                    ->where('org_id', $org->id)
                    ->where('id', $campaignId)
                    ->delete();

                report($e);

                throw ValidationException::withMessages([
                    'media' => 'The campaign attachment could not be stored.',
                ]);
            }
        }

        return redirect()
            ->route('centers.festive.index')
            ->with('success', 'Draft saved. Template verification and launch are separate steps.');
    }

    public function preview(
        Request $request,
        int $id,
        WhatsappPhoneNumberService $phones
    ) {
        $org = $this->organization($request);

        abort_unless(
            Schema::hasTable('festive_whatsapp_campaigns')
            && Schema::hasTable('leads')
            && Schema::hasTable('whatsapp_conversations')
            && Schema::hasTable('whatsapp_consents'),
            503,
            'Audience preview dependencies are not installed.'
        );

        $campaign = DB::table('festive_whatsapp_campaigns')
            ->where('org_id', $org->id)
            ->where('id', $id)
            ->first();

        abort_unless($campaign, 404);

        $statuses = json_decode((string) $campaign->lead_statuses, true);
        $statuses = is_array($statuses)
            ? array_values(array_unique(array_intersect($statuses, self::LEAD_STATUSES)))
            : [];

        abort_if(!$statuses, 422, 'This campaign has no valid selected lead statuses.');

        $leads = DB::table('leads')
            ->where('org_id', $org->id)
            ->whereIn('lead_status', $statuses)
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'lead_status']);

        $statusCounts = array_fill_keys($statuses, 0);
        $excluded = [
            'invalid_phone' => 0,
            'no_opted_in_conversation' => 0,
            'no_verified_consent' => 0,
        ];

        foreach ($leads as $lead) {
            $statusCounts[$lead->lead_status] =
                ($statusCounts[$lead->lead_status] ?? 0) + 1;
        }

        $uniqueLeads = [];
        $seenPhones = [];
        $duplicatePhones = 0;

        foreach ($leads as $lead) {
            $canonical = $phones->normalizeLeadPhone($lead->phone);

            if ($canonical === null) {
                $excluded['invalid_phone']++;
                continue;
            }

            if (isset($seenPhones[$canonical])) {
                $duplicatePhones++;
                continue;
            }

            $seenPhones[$canonical] = true;
            $uniqueLeads[] = [
                'lead' => $lead,
                'phone' => $canonical,
                'wa_id' => substr($canonical, 1),
            ];
        }

        $waIds = array_values(array_unique(array_column($uniqueLeads, 'wa_id')));
        $conversations = $waIds
            ? DB::table('whatsapp_conversations')
                ->where('org_id', $org->id)
                ->where('customer_opted_in', true)
                ->whereIn('wa_id', $waIds)
                ->get(['id', 'wa_id'])
                ->keyBy('wa_id')
            : collect();

        $canonicalPhones = array_values(array_unique(array_column($uniqueLeads, 'phone')));
        $verifiedPhones = $canonicalPhones
            ? DB::table('whatsapp_consents')
                ->where('org_id', $org->id)
                ->whereIn('phone', $canonicalPhones)
                ->where('status', 'opted_in')
                ->whereNotNull('consented_at')
                ->whereNull('opted_out_at')
                ->pluck('phone')
                ->flip()
            : collect();

        $eligibleByStatus = array_fill_keys($statuses, 0);
        $eligibleCount = 0;

        foreach ($uniqueLeads as $entry) {
            $lead = $entry['lead'];
            $phone = $entry['phone'];
            $waId = $entry['wa_id'];

            if (!$conversations->has($waId)) {
                $excluded['no_opted_in_conversation']++;
                continue;
            }

            if (!$verifiedPhones->has($phone)) {
                $excluded['no_verified_consent']++;
                continue;
            }

            $eligibleCount++;
            $eligibleByStatus[$lead->lead_status] =
                ($eligibleByStatus[$lead->lead_status] ?? 0) + 1;
        }

        $preview = [
            'campaign_name' => $campaign->name,
            'audience_count' => $leads->count(),
            'eligible_count' => $eligibleCount,
            'status_counts' => $statusCounts,
            'eligible_by_status' => $eligibleByStatus,
            'excluded' => $excluded,
            'duplicate_phone_count' => $duplicatePhones,
        ];

        return redirect()
            ->route('centers.festive.index')
            ->with('festive_preview', $preview);
    }



    public function launch(
        Request $request,
        int $id,
        FestiveWhatsappCampaignService $campaigns
    ) {
        $org = $this->organization($request);

        try {
            $result = $campaigns->launch($org, $id);

            return redirect()
                ->route('centers.festive.index')
                ->with('success', 'Campaign launch batch processed. Review its status before continuing.');
        } catch (\RuntimeException $e) {
            return back()->withErrors(['campaign' => $e->getMessage()]);
        }
    }

    public function continueCampaign(
        Request $request,
        int $id,
        FestiveWhatsappCampaignService $campaigns
    ) {
        $org = $this->organization($request);

        try {
            $result = $campaigns->continueBatch($org, $id);

            return redirect()
                ->route('centers.festive.index')
                ->with('success', 'Campaign batch processed. Review its status before continuing.');
        } catch (\RuntimeException $e) {
            return back()->withErrors(['campaign' => $e->getMessage()]);
        }
    }

    public function reconcileStale(
        Request $request,
        int $id,
        FestiveWhatsappCampaignService $campaigns
    ) {
        $org = $this->organization($request);

        try {
            $result = $campaigns->reconcileStaleClaims($org, $id);

            return redirect()
                ->route('centers.festive.index')
                ->with(
                    'success',
                    $result['reconciled'] . ' stale execution(s) marked unknown. ' .
                    'No messages were resent. Verify ambiguous outcomes with the provider before taking further action.'
                );
        } catch (\RuntimeException $e) {
            return back()->withErrors(['campaign' => $e->getMessage()]);
        }
    }

    public function pause(
        Request $request,
        int $id,
        FestiveWhatsappCampaignService $campaigns
    ) {
        $org = $this->organization($request);

        try {
            $campaigns->pause($org, $id);

            return redirect()
                ->route('centers.festive.index')
                ->with('success', 'Campaign paused. No further recipients will be claimed until you continue it.');
        } catch (\RuntimeException $e) {
            return back()->withErrors(['campaign' => $e->getMessage()]);
        }
    }

}
