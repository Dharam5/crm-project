<?php

namespace App\Http\Controllers;

use App\Services\OrganizationEntitlementService;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SettingsController extends Controller
{
    public function index()
    {
        $org = auth()->user()->organization;
        abort_unless($org, 403, 'No organization attached to this account.');
        return view('settings.index', [
            'org' => $org,
            'canConfigurePostCallWhatsapp' => $org
                && app(OrganizationEntitlementService::class)->allows($org, 'post_call_whatsapp'),
            'postCallWhatsappTemplates' => DB::table('whatsapp_message_templates')
                ->where('org_id', $org->id)
                ->where('status', 'approved')
                ->orderBy('name')
                ->orderBy('language')
                ->get(['name', 'language']),
            'canConfigureMissedVisitWhatsapp' =>
                app(OrganizationEntitlementService::class)->allows($org, 'missed_visit_whatsapp_recovery')
                && app(OrganizationEntitlementService::class)->allowsWhatsApp($org),
            'missedVisitWhatsappTemplates' => DB::table('whatsapp_message_templates')
                ->where('org_id', $org->id)
                ->where('status', 'approved')
                ->orderBy('name')
                ->orderBy('language')
                ->get(['name', 'language']),
            'canConfigureAppointmentReminders' =>
                app(OrganizationEntitlementService::class)->allows($org, 'appointment_whatsapp_reminders')
                && app(OrganizationEntitlementService::class)->allowsWhatsApp($org),
            'appointmentReminderTemplates' => DB::table('whatsapp_message_templates')
                ->where('org_id', $org->id)
                ->where('status', 'approved')
                ->orderBy('name')
                ->orderBy('language')
                ->get(['name', 'language']),
        ]);
    }

    public function updateMissedVisitWhatsapp(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);

        $org = $r->user()->organization;
        abort_unless($org, 403, 'No organization attached to this account.');

        abort_unless(
            app(OrganizationEntitlementService::class)->allows(
                $org,
                'missed_visit_whatsapp_recovery'
            ) && app(OrganizationEntitlementService::class)->allowsWhatsApp($org),
            403,
            'Missed-visit WhatsApp recovery requires an eligible subscription and enabled WhatsApp service.'
        );

        $data = $r->validate([
            'missed_visit_whatsapp_template' => ['nullable', 'string', 'max:400'],
        ]);

        $choice = trim((string) ($data['missed_visit_whatsapp_template'] ?? ''));
        $templateName = null;
        $templateLanguage = null;

        if ($choice !== '') {
            $parts = explode('|', $choice, 2);
            abort_unless(
                count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '',
                422,
                'Invalid template selection.'
            );

            $templateName = trim($parts[0]);
            $templateLanguage = trim($parts[1]);

            $approved = DB::table('whatsapp_message_templates')
                ->where('org_id', $org->id)
                ->where('name', $templateName)
                ->where('language', $templateLanguage)
                ->where('status', 'approved')
                ->exists();

            abort_unless(
                $approved,
                422,
                'Select an approved WhatsApp template belonging to your organization.'
            );
        }

        $config = is_array($org->whatsapp_config) ? $org->whatsapp_config : [];
        $config['missed_visit_whatsapp_template'] = $templateName;
        $config['missed_visit_whatsapp_language'] = $templateLanguage;

        $org->whatsapp_config = $config;
        $org->save();

        return back()->with(
            'success',
            'Missed-visit recovery template setting saved. Automated sending remains disabled.'
        );
    }

    public function updateAppointmentReminderWhatsapp(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);

        $org = $r->user()->organization;
        abort_unless($org, 403, 'No organization attached to this account.');

        $entitlements = app(OrganizationEntitlementService::class);
        abort_unless(
            $entitlements->allows($org, 'appointment_whatsapp_reminders')
            && $entitlements->allowsWhatsApp($org),
            403,
            'Appointment reminders require an eligible subscription and enabled WhatsApp service.'
        );

        $data = $r->validate([
            'appointment_reminder_24h_template' => ['nullable', 'string', 'max:400'],
            'appointment_reminder_3h_template' => ['nullable', 'string', 'max:400'],
        ]);

        $config = is_array($org->whatsapp_config) ? $org->whatsapp_config : [];

        foreach (['24h', '3h'] as $slot) {
            $choice = trim((string) ($data["appointment_reminder_{$slot}_template"] ?? ''));
            $name = null;
            $language = null;

            if ($choice !== '') {
                $parts = explode('|', $choice, 2);
                abort_unless(
                    count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '',
                    422,
                    "Invalid {$slot} reminder template selection."
                );

                $name = trim($parts[0]);
                $language = trim($parts[1]);

                $approved = DB::table('whatsapp_message_templates')
                    ->where('org_id', $org->id)
                    ->where('name', $name)
                    ->where('language', $language)
                    ->where('status', 'approved')
                    ->exists();

                abort_unless(
                    $approved,
                    422,
                    'Select an approved template belonging to your organization.'
                );
            }

            $config["appointment_reminder_{$slot}_template"] = $name;
            $config["appointment_reminder_{$slot}_language"] = $language;
        }

        $org->whatsapp_config = $config;
        $org->save();

        return back()->with(
            'success',
            'Appointment reminder templates saved. Automated sending remains paused.'
        );
    }

    public function updateDograh(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);
        $org = $r->user()->organization;
        abort_unless($org, 403, 'No organization attached to this account.');

        $data = $r->validate([
            'calling_hours_start' => 'nullable|date_format:H:i',
            'calling_hours_end'   => 'nullable|date_format:H:i',
            'cooldown_minutes'    => 'nullable|integer|min:0|max:1440',
            'max_concurrent'      => 'nullable|integer|min:1|max:20',
            'calling_timezone'    => 'nullable|timezone',
            'post_call_whatsapp_outcomes_submitted' => 'sometimes|accepted',
            'post_call_whatsapp_outcomes' => 'sometimes|array',
            'post_call_whatsapp_outcomes.*' => 'string|in:completed,no-answer,busy,voicemail,failed',
            'post_call_whatsapp_template' => 'nullable|string|max:400',
        ]);

        abort_if(
            (
                $r->has('post_call_whatsapp_outcomes') ||
                $r->has('post_call_whatsapp_template')
            ) && !$r->has('post_call_whatsapp_outcomes_submitted'),
            422,
            'Invalid post-call WhatsApp settings submission.'
        );

        if ($r->has('post_call_whatsapp_outcomes_submitted')) {
            abort_unless(
                app(OrganizationEntitlementService::class)->allows($org, 'post_call_whatsapp'),
                403,
                'Post-call WhatsApp outcome settings require an eligible subscription.'
            );

            $data['post_call_whatsapp_outcomes'] = array_values(array_unique(
                $data['post_call_whatsapp_outcomes'] ?? []
            ));

            $templateChoice = trim((string) ($data['post_call_whatsapp_template'] ?? ''));
            if ($templateChoice !== '') {
                $parts = explode('|', $templateChoice, 2);
                abort_unless(count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '', 422);

                $approvedTemplate = DB::table('whatsapp_message_templates')
                    ->where('org_id', $org->id)
                    ->where('name', $parts[0])
                    ->where('language', $parts[1])
                    ->where('status', 'approved')
                    ->exists();

                abort_unless($approvedTemplate, 422, 'Select an approved WhatsApp template belonging to your organization.');

                $data['post_call_whatsapp_template'] = $parts[0];
                $data['post_call_whatsapp_language'] = $parts[1];
            } else {
                $data['post_call_whatsapp_template'] = null;
                $data['post_call_whatsapp_language'] = null;
            }

            unset($data['post_call_whatsapp_outcomes_submitted']);
        }

        $config = is_array($org->dograh_config) ? $org->dograh_config : [];

        // Tenant users may configure calling policy, never provider credentials.
        foreach ($data as $key => $value) {
            $config[$key] = $value;
        }

        $org->dograh_config = $config;
        $org->save();

        return back()->with('success', 'Calling policy settings saved.');
    }

    // ── NEW: Save Gemini API key ───────────────────────────────────────
    public function updateGemini(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);

        $data = $r->validate([
            'api_key' => 'nullable|string|max:200',
            'model'   => 'nullable|string|max:100',
        ]);

        $org = $r->user()->organization;

        // Merge (keep existing key if new field is blank)
        $existing = is_array($org->gemini_config) ? $org->gemini_config : [];
        if (!empty($data['api_key'])) {
            $existing['api_key'] = $data['api_key'];
        }
        if (!empty($data['model'])) {
            $existing['model'] = $data['model'];
        }

        $org->gemini_config = $existing;
        $org->save();

        return back()->with('success', 'Gemini API key saved. AI features are now active.');
    }

    public function updateMeta(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['owner', 'admin'], true), 403);
        $data = $r->validate([
            'page_id'      => 'nullable|string',
            'access_token' => 'nullable|string',
            'form_id'      => 'nullable|string',
        ]);
        $org = $r->user()->organization;
        $org->meta_page_id  = $data['page_id'] ?? $org->meta_page_id;
        $org->meta_config   = array_merge($org->meta_config ?? [], $data);
        $org->save();
        return back()->with('success', 'Meta settings saved.');
    }
}
