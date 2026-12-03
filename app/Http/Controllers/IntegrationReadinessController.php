<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Services\OrganizationEntitlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class IntegrationReadinessController extends Controller
{
    public function index(Request $request, OrganizationEntitlementService $entitlements)
    {
        abort_unless($request->user()?->is_super_admin, 403);

        $dograh = [
            'API key' => filled(config('services.dograh.api_key')),
            'Agent ID' => filled(config('services.dograh.agent_id')),
            'Caller ID' => filled(config('services.dograh.caller_id')),
            'Webhook secret' => filled(config('services.dograh.webhook_secret')),
            'Base URL' => filled(config('services.dograh.base_url')),
        ];

        $organizations = Organization::query()
            ->with(['subscription.package', 'serviceControl'])
            ->orderBy('name')
            ->get();

        $rows = $organizations->map(function ($org) use ($entitlements) {
            $wa = is_array($org->whatsapp_config) ? $org->whatsapp_config : [];
            $calling = is_array($org->dograh_config) ? $org->dograh_config : [];
            $control = $org->serviceControl;
            $subscription = $org->subscription;
            $package = $subscription?->package;

            $graphVersion = $wa['graph_api_version'] ?? 'v23.0';
            $whatsappConfigured = filled($wa['access_token'] ?? null)
                && preg_match('/^\d+$/', (string) ($wa['phone_number_id'] ?? ''))
                && preg_match('/^v\d+\.\d+$/', (string) $graphVersion);

            $templateCount = Schema::hasTable('whatsapp_message_templates')
                ? DB::table('whatsapp_message_templates')
                    ->where('org_id', $org->id)
                    ->where('status', 'approved')
                    ->count()
                : 0;

            return [
                'id' => $org->id,
                'name' => $org->name,
                'slug' => $org->slug,
                'active' => (bool) $org->is_active,
                'package' => $package?->name ?? 'Not assigned',
                'subscription_status' => $subscription?->status ?? 'None',
                'subscription_expiry' => $subscription?->expires_at,
                'organization_switch' => (bool) ($control?->organization_enabled ?? false),
                'ai_switch' => (bool) ($control?->ai_calling_enabled ?? false),
                'whatsapp_switch' => (bool) ($control?->whatsapp_automation_enabled ?? false),
                'ai_entitled' => $entitlements->allowsAiCalling($org),
                'whatsapp_entitled' => $entitlements->allowsWhatsApp($org),
                'whatsapp_configured' => (bool) $whatsappConfigured,
                'approved_templates' => $templateCount,
                'calling_hours_ready' => filled($calling['calling_hours_start'] ?? null)
                    && filled($calling['calling_hours_end'] ?? null)
                    && filled($calling['calling_timezone'] ?? null),
                'post_call_template_selected' => filled($calling['post_call_whatsapp_template'] ?? null)
                    && filled($calling['post_call_whatsapp_language'] ?? null),
            ];
        });

        return view('admin.integrations', [
            'dograh' => $dograh,
            'rows' => $rows,
        ]);
    }
}
