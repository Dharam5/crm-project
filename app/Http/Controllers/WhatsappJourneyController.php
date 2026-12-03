<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Organization;
use App\Services\OrganizationEntitlementService;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WhatsappJourneyController extends Controller
{
    private function org(Request $request): int
    {
        $id = (int) ($request->user()->org_id ?? session('active_org_id'));
        abort_unless($id > 0, 403, 'No active organization.');
        return $id;
    }

    private function assertJourneyEntitlement(int $orgId): void
    {
        $organization = Organization::query()
            ->whereKey($orgId)
            ->where('is_active', true)
            ->first();

        $entitlements = app(OrganizationEntitlementService::class);

        abort_unless(
            $organization &&
            $entitlements->allows($organization, 'whatsapp_journeys') &&
            $entitlements->allowsWhatsApp($organization),
            403,
            'WhatsApp journeys require an active AUTOLEAD PRO subscription and enabled WhatsApp automation.'
        );
    }

    public function index(Request $request)
    {
        $org = $this->org($request);

        abort_unless(
            Schema::hasTable('automation_journeys')
            && Schema::hasTable('automation_journey_steps')
            && Schema::hasTable('automation_enrollments')
            && Schema::hasTable('automation_step_executions'),
            503,
            'WhatsApp journey tables are unavailable.'
        );

        $journeys = DB::table('automation_journeys')
            ->where('org_id', $org)
            ->orderBy('name')
            ->get();

        $steps = DB::table('automation_journey_steps as s')
            ->join('automation_journeys as j', 'j.id', '=', 's.journey_id')
            ->where('j.org_id', $org)
            ->select('s.*')
            ->orderBy('s.step_number')
            ->get()
            ->groupBy('journey_id');

        $enrollments = DB::table('automation_enrollments as e')
            ->join('automation_journeys as j', 'j.id', '=', 'e.journey_id')
            ->join('leads as l', 'l.id', '=', 'e.lead_id')
            ->where('e.org_id', $org)
            ->where('j.org_id', $org)
            ->where('l.org_id', $org)
            ->select([
                'e.*',
                'j.name as journey_name',
                'l.name as lead_name',
                'l.phone as lead_phone',
            ])
            ->addSelect([
                'next_pending_at' => DB::table('automation_step_executions as pending_exec')
                    ->selectRaw('MIN(pending_exec.scheduled_at)')
                    ->whereColumn('pending_exec.enrollment_id', 'e.id')
                    ->whereColumn('pending_exec.org_id', 'e.org_id')
                    ->where('pending_exec.status', 'pending'),
            ])
            ->orderByDesc('e.created_at')
            ->limit(250)
            ->get();

        $executions = DB::table('automation_step_executions as e')
            ->join('automation_enrollments as en', 'en.id', '=', 'e.enrollment_id')
            ->join('automation_journeys as j', 'j.id', '=', 'en.journey_id')
            ->join('automation_journey_steps as s', 's.id', '=', 'e.step_id')
            ->join('leads as l', 'l.id', '=', 'en.lead_id')
            ->where('e.org_id', $org)
            ->where('en.org_id', $org)
            ->where('j.org_id', $org)
            ->where('l.org_id', $org)
            ->whereColumn('en.journey_id', 'j.id')
            ->whereColumn('s.journey_id', 'j.id')
            ->select([
                'e.*',
                's.step_number',
                'en.lead_id',
                'en.journey_id',
                'l.name as lead_name',
            ])
            ->orderByDesc('e.scheduled_at')
            ->limit(500)
            ->get();

        $leads = Lead::where('org_id', $org)
            ->latest()
            ->limit(500)
            ->get(['id', 'name', 'phone']);

        $templates = DB::table('whatsapp_message_templates')
            ->where('org_id', $org)
            ->where('status', 'approved')
            ->where('language', 'en')
            ->orderBy('name')
            ->get(['name', 'language', 'status', 'components']);

        return view('centers.whatsapp-journeys', compact(
            'journeys',
            'steps',
            'enrollments',
            'executions',
            'leads',
            'templates'
        ));
    }


    public function syncTemplates(Request $request)
    {
        $orgId = $this->org($request);

        abort_unless(Schema::hasTable('whatsapp_message_templates'), 503);

        $organization = Organization::query()
            ->whereKey($orgId)
            ->where('is_active', true)
            ->firstOrFail();

        $config = $organization->whatsapp_config;

        if (!is_array($config)) {
            return back()->withErrors([
                'templates' => 'WhatsApp is not configured for this organization.',
            ]);
        }

        $wabaId = (string) ($config['waba_id'] ?? '');
        $token = (string) ($config['access_token'] ?? '');
        $version = (string) ($config['graph_api_version'] ?? '');

        if (
            !preg_match('/^[0-9]+$/', $wabaId) ||
            $token === '' ||
            !preg_match('/^v[0-9]+\.[0-9]+$/', $version)
        ) {
            return back()->withErrors([
                'templates' => 'The organization WhatsApp configuration is incomplete.',
            ]);
        }

        $url = "https://graph.facebook.com/{$version}/{$wabaId}/message_templates";
        $after = null;
        $synced = 0;
        $pages = 0;

        do {
            $params = [
                'fields' => 'name,language,status,category,components',
                'limit' => 100,
            ];

            if ($after !== null) {
                $params['after'] = $after;
            }

            try {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(25)
                    ->get($url, $params);
            } catch (\Throwable $e) {
                return back()->withErrors([
                    'templates' => 'Meta could not be reached. No message was sent.',
                ]);
            }

            if (!$response->successful()) {
                return back()->withErrors([
                    'templates' => 'Meta template sync failed. Check the WhatsApp connection and permissions.',
                ]);
            }

            $items = $response->json('data', []);

            if (!is_array($items)) {
                return back()->withErrors([
                    'templates' => 'Meta returned an unexpected template response.',
                ]);
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $name = $item['name'] ?? null;
                $language = $item['language'] ?? null;
                $status = $item['status'] ?? null;

                if (
                    !is_string($name) || $name === '' ||
                    !is_string($language) || $language === '' ||
                    !is_string($status) || $status === ''
                ) {
                    continue;
                }

                $key = [
                    'org_id' => $orgId,
                    'name' => $name,
                    'language' => $language,
                ];

                $values = [
                    'status' => strtolower($status),
                    'category' => isset($item['category'])
                        ? strtolower((string) $item['category'])
                        : null,
                    'components' => json_encode(
                        is_array($item['components'] ?? null)
                            ? $item['components']
                            : [],
                        JSON_INVALID_UTF8_SUBSTITUTE
                    ),
                    'updated_at' => now(),
                ];

                $existing = DB::table('whatsapp_message_templates')
                    ->where($key)
                    ->exists();

                if ($existing) {
                    DB::table('whatsapp_message_templates')
                        ->where($key)
                        ->update($values);
                } else {
                    DB::table('whatsapp_message_templates')->insert(
                        array_merge($key, $values, [
                            'created_at' => now(),
                        ])
                    );
                }

                $synced++;
            }

            $after = $response->json('paging.cursors.after');
            $hasNext = !empty($response->json('paging.next')) && is_string($after) && $after !== '';
            $pages++;
        } while ($hasNext && $pages < 20);

        if ($hasNext) {
            return back()->withErrors([
                'templates' => 'Sync reached its safe page limit. Run the manual sync again to continue.',
            ]);
        }

        return back()->with(
            'success',
            "WhatsApp template sync completed. {$synced} template records were processed for this organization."
        );
    }

    private function journeyTemplateHeaderFormat(int $org, string $template): ?string
    {
        $record = DB::table('whatsapp_message_templates')
            ->where('org_id', $org)
            ->where('name', $template)
            ->where('language', 'en')
            ->where('status', 'approved')
            ->first(['components']);

        if (!$record) {
            return null;
        }

        $components = is_string($record->components)
            ? json_decode($record->components, true)
            : $record->components;

        if (!is_array($components)) {
            throw ValidationException::withMessages([
                'journey' => 'Template component data is invalid. Sync the template again.',
            ]);
        }

        $headers = [];

        foreach ($components as $component) {
            if (!is_array($component)) {
                throw ValidationException::withMessages([
                    'journey' => 'Template component data is invalid.',
                ]);
            }

            if (strtoupper((string) ($component['type'] ?? '')) === 'HEADER') {
                $headers[] = strtoupper((string) ($component['format'] ?? ''));
            }
        }

        if (count($headers) > 1) {
            throw ValidationException::withMessages([
                'journey' => 'Template has an unsupported multiple-header configuration.',
            ]);
        }

        $format = $headers[0] ?? null;

        if (
            $format !== null &&
            !in_array($format, ['TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'], true)
        ) {
            throw ValidationException::withMessages([
                'journey' => 'This template header format is not supported for journey delivery.',
            ]);
        }

        return $format;
    }

    private function validateJourneyMedia($file, string $format, int $day): array
    {
        if (!$file || !$file->isValid()) {
            throw ValidationException::withMessages([
                "steps.$day.media" => 'The uploaded attachment is invalid.',
            ]);
        }

        $mime = strtolower((string) $file->getMimeType());
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $size = (int) $file->getSize();

        $rules = [
            'IMAGE' => [
                'mimes' => ['image/jpeg', 'image/png'],
                'extensions' => ['jpg', 'jpeg', 'png'],
                'max' => 5 * 1024 * 1024,
                'type' => 'image',
            ],
            'VIDEO' => [
                'mimes' => ['video/mp4'],
                'extensions' => ['mp4'],
                'max' => 25 * 1024 * 1024,
                'type' => 'video',
            ],
            'DOCUMENT' => [
                'mimes' => ['application/pdf'],
                'extensions' => ['pdf'],
                'max' => 16 * 1024 * 1024,
                'type' => 'document',
            ],
        ];

        if (!isset($rules[$format])) {
            throw ValidationException::withMessages([
                "steps.$day.media" => 'This template does not have a supported media header.',
            ]);
        }

        $rule = $rules[$format];

        if (
            !in_array($mime, $rule['mimes'], true) ||
            !in_array($extension, $rule['extensions'], true)
        ) {
            throw ValidationException::withMessages([
                "steps.$day.media" => "Upload a valid {$format} file for this template.",
            ]);
        }

        if ($size < 1 || $size > $rule['max']) {
            throw ValidationException::withMessages([
                "steps.$day.media" => "The {$format} attachment exceeds its permitted size.",
            ]);
        }

        return [
            'type' => $rule['type'],
            'mime' => $mime,
            'size' => $size,
            'extension' => $extension,
            'original_name' => Str::limit(
                basename((string) $file->getClientOriginalName()),
                250,
                ''
            ),
        ];
    }

    private function journeyMediaPath(int $org, int $journey, int $day, string $extension): string
    {
        return 'whatsapp-journeys/org_' . $org
            . '/journey_' . $journey
            . '/day_' . $day
            . '/' . Str::uuid() . '.' . $extension;
    }

    private function deletePrivateJourneyMedia(?string $path, int $org): void
    {
        if (!is_string($path) || $path === '') {
            return;
        }

        $prefix = 'whatsapp-journeys/org_' . $org . '/';

        if (
            !str_starts_with($path, $prefix) ||
            str_contains($path, '..') ||
            str_contains($path, '\\')
        ) {
            return;
        }

        Storage::disk('local')->delete($path);
    }

    public function save(Request $request, ?int $id = null)
    {
        $org = $this->org($request);

        $this->assertJourneyEntitlement($org);

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'trigger_statuses' => 'nullable|array',
            'trigger_statuses.*' => 'in:qualified,site_visit_scheduled,site_visit_completed',
            'steps' => 'required|array|min:1|max:15',
            'steps.*.fallback_text' => 'nullable|string|max:4096',
            'steps.*.schedule_anchor' => 'nullable|in:enrollment,appointment',
            'steps.*.appointment_offset_minutes' => 'nullable|integer|min:-10080|max:10080',
            'steps.*.template_name' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9_]+$/',
            ],
            'steps.*.media' => 'nullable|file|max:25600',
            'steps.*.remove_media' => 'nullable|boolean',
        ]);

        $triggerRules = [
            'trigger_new_lead' => false,
            'trigger_statuses' => array_values(array_unique($data['trigger_statuses'] ?? [])),
            'trigger_ai_outcomes' => [],
        ];

        $prepared = [];
        $hasAppointmentAnchor = false;

        foreach ($data['steps'] as $day => $step) {
            if (!is_numeric($day) || (int) $day < 0 || (int) $day > 14) {
                throw ValidationException::withMessages([
                    'steps' => 'Only Day 0 through Day 14 are supported.',
                ]);
            }

            $day = (int) $day;
            $text = trim((string) ($step['fallback_text'] ?? ''));
            $template = trim((string) ($step['template_name'] ?? ''));
            $anchor = (string) ($step['schedule_anchor'] ?? 'enrollment');
            $offset = $step['appointment_offset_minutes'] ?? null;

            if ($anchor === 'appointment') {
                $hasAppointmentAnchor = true;

                if ($offset === null || $offset === '') {
                    throw ValidationException::withMessages([
                        "steps.$day.appointment_offset_minutes" =>
                            'Enter the number of minutes relative to the appointment.',
                    ]);
                }
            } else {
                $offset = null;
            }
            $file = $request->file("steps.$day.media");
            $remove = $request->boolean("steps.$day.remove_media");

            if ($file && $remove) {
                throw ValidationException::withMessages([
                    "steps.$day.media" => 'Choose either a replacement attachment or remove the existing attachment, not both.',
                ]);
            }

            if ($template !== '') {
                $format = $this->journeyTemplateHeaderFormat($org, $template);

                if ($format === null) {
                    $approved = DB::table('whatsapp_message_templates')
                        ->where('org_id', $org)
                        ->where('name', $template)
                        ->where('language', 'en')
                        ->where('status', 'approved')
                        ->exists();

                    if (!$approved) {
                        throw ValidationException::withMessages([
                            "steps.$day.template_name" =>
                                'This template is not approved and registered for your organization in English.',
                        ]);
                    }
                }

                if ($file && !in_array($format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
                    throw ValidationException::withMessages([
                        "steps.$day.media" => 'This template does not have a supported media header.',
                    ]);
                }

                if ($file) {
                    $media = $this->validateJourneyMedia($file, $format, $day);
                } else {
                    $media = null;
                }
            } else {
                if ($file) {
                    throw ValidationException::withMessages([
                        "steps.$day.template_name" => 'Select an approved media-header template before attaching a file.',
                    ]);
                }

                $media = null;
                $format = null;
            }

            $prepared[$day] = [
                'text' => $text,
                'template' => $template,
                'file' => $file,
                'remove' => $remove,
                'format' => $format,
                'media' => $media,
                'schedule_anchor' => $anchor,
                'appointment_offset_minutes' => $offset,
            ];
        }

        if (
            $hasAppointmentAnchor &&
            !in_array('site_visit_scheduled', $triggerRules['trigger_statuses'], true)
        ) {
            throw ValidationException::withMessages([
                'trigger_statuses' =>
                    'A journey with appointment-relative steps must use the Site Visit Scheduled trigger.',
            ]);
        }

        $newFiles = [];
        $oldFiles = [];
        $retainedFiles = [];

        try {
            DB::transaction(function () use (
                $org,
                $id,
                $data,
                $prepared,
                $triggerRules,
                &$newFiles,
                &$oldFiles,
                &$retainedFiles
            ) {
                $journey = null;
                $oldSteps = collect();

                if ($id !== null) {
                    $journey = DB::table('automation_journeys')
                        ->where('org_id', $org)
                        ->where('id', $id)
                        ->lockForUpdate()
                        ->first();

                    abort_unless($journey, 404);

                    if ($journey->is_active) {
                        throw ValidationException::withMessages([
                            'journey' => 'Pause this journey before editing it.',
                        ]);
                    }

                    $hasEnrollments = DB::table('automation_enrollments')
                        ->where('org_id', $org)
                        ->where('journey_id', $id)
                        ->exists();

                    if ($hasEnrollments) {
                        throw ValidationException::withMessages([
                            'journey' =>
                                'This journey already has enrollments. Create a new journey to change its schedule or messages; existing enrollment history is protected.',
                        ]);
                    }

                    $oldSteps = DB::table('automation_journey_steps')
                        ->where('journey_id', $id)
                        ->get()
                        ->keyBy('step_number');

                    foreach ($oldSteps as $oldStep) {
                        if (!empty($oldStep->media_path)) {
                            $oldFiles[] = $oldStep->media_path;
                        }
                    }

                    $existingRules = json_decode((string) ($journey->rules ?? ''), true);
                    if (!is_array($existingRules)) {
                        $existingRules = [];
                    }

                    $mergedRules = array_merge($existingRules, $triggerRules);

                    DB::table('automation_journeys')
                        ->where('org_id', $org)
                        ->where('id', $id)
                        ->update([
                            'name' => $data['name'],
                            'duration_days' => 14,
                            'rules' => json_encode($mergedRules),
                            'updated_at' => now(),
                        ]);

                    $journeyId = $id;
                } else {
                    $journeyId = DB::table('automation_journeys')->insertGetId([
                        'org_id' => $org,
                        'name' => $data['name'],
                        'journey_type' => 'whatsapp_nurture',
                        'is_active' => false,
                        'duration_days' => 14,
                        'steps' => null,
                        'rules' => json_encode(array_merge([
                            'stop_on_reply' => true,
                            'requires_verified_opt_in' => true,
                        ], $triggerRules)),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                if ($id !== null) {
                    DB::table('automation_journey_steps')->where('journey_id', $journeyId)->delete();
                }

                foreach ($prepared as $day => $item) {
                    $oldStep = $oldSteps->get($day);
                    $oldPath = $oldStep->media_path ?? null;
                    $oldType = $oldStep->media_type ?? null;

                    if ($oldPath) {
                        $expectedPrefix = 'whatsapp-journeys/org_' . $org
                            . '/journey_' . $journeyId . '/';

                        if (
                            !is_string($oldPath) ||
                            !str_starts_with($oldPath, $expectedPrefix) ||
                            str_contains($oldPath, '..') ||
                            str_contains($oldPath, '\\') ||
                            !Storage::disk('local')->exists($oldPath)
                        ) {
                            throw ValidationException::withMessages([
                                "steps.$day.media" => 'The existing private attachment is missing or has an invalid ownership path. Upload it again before saving.',
                            ]);
                        }
                    }

                    $mediaPath = $oldPath;
                    $mediaType = $oldType;
                    $mediaName = $oldStep->media_original_name ?? null;
                    $mediaMime = $oldStep->media_mime_type ?? null;
                    $mediaSize = $oldStep->media_size ?? null;

                    if ($item['remove']) {
                        $mediaPath = $mediaType = $mediaName = $mediaMime = $mediaSize = null;
                    }

                    if ($item['file']) {
                        $expectedType = strtolower($item['format']);

                        if ($oldPath && $oldType && !$item['remove']) {
                            // A replacement is allowed; the new file becomes authoritative.
                        }

                        $path = $this->journeyMediaPath(
                            $org,
                            $journeyId,
                            $day,
                            $item['media']['extension']
                        );

                        $stored = $item['file']->storeAs(
                            dirname($path),
                            basename($path),
                            'local'
                        );

                        if (!$stored) {
                            throw new \RuntimeException('Private attachment storage failed.');
                        }

                        $newFiles[] = $stored;
                        $mediaPath = $stored;
                        $mediaType = $item['media']['type'];
                        $mediaName = $item['media']['original_name'];
                        $mediaMime = $item['media']['mime'];
                        $mediaSize = $item['media']['size'];
                    }

                    $template = $item['template'];
                    $format = $item['format'];

                    if (in_array($format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
                        if (!$mediaPath || !$mediaType) {
                            throw ValidationException::withMessages([
                                "steps.$day.media" => "This template requires a {$format} attachment.",
                            ]);
                        }

                        if ($mediaType !== strtolower($format)) {
                            throw ValidationException::withMessages([
                                "steps.$day.media" => "The existing attachment does not match this {$format} template. Upload a matching file.",
                            ]);
                        }
                    } elseif ($mediaPath && !$item['file'] && !$item['remove']) {
                        if ($template === '') {
                            throw ValidationException::withMessages([
                                "steps.$day.template_name" => 'Select the matching media template or remove the existing attachment.',
                            ]);
                        }

                        throw ValidationException::withMessages([
                            "steps.$day.media" => 'Remove the existing attachment before using a template without a media header.',
                        ]);
                    }

                    if (
                        $item['text'] === '' &&
                        $template === '' &&
                        !$mediaPath
                    ) {
                        continue;
                    }

                    if ($mediaPath) {
                        $retainedFiles[] = $mediaPath;
                    }

                    DB::table('automation_journey_steps')->insert([
                        'journey_id' => $journeyId,
                        'step_number' => $day,
                        'delay_hours' => max(0, ($day - 1) * 24),
                        'schedule_anchor' => $item['schedule_anchor'],
                        'appointment_offset_minutes' => $item['appointment_offset_minutes'],
                        'channel' => 'whatsapp',
                        'template_name' => $template !== '' ? $template : null,
                        'template_params' => null,
                        'fallback_text' => $item['text'] !== '' ? $item['text'] : null,
                        'requires_opt_in' => true,
                        'stop_on_reply' => true,
                        'media_path' => $mediaPath,
                        'media_type' => $mediaType,
                        'media_original_name' => $mediaName,
                        'media_mime_type' => $mediaMime,
                        'media_size' => $mediaSize,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                if (!DB::table('automation_journey_steps')
                    ->where('journey_id', $journeyId)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'steps' => 'Configure at least one day before saving.',
                    ]);
                }

            });
        } catch (\Throwable $e) {
            foreach ($newFiles as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }

        foreach (array_unique($oldFiles) as $path) {
            if (!in_array($path, $retainedFiles, true)) {
                $this->deletePrivateJourneyMedia($path, $org);
            }
        }

        return redirect()
            ->route('centers.whatsapp-journeys')
            ->with('success', 'Journey configuration saved. It remains paused until explicitly activated.');
    }

    public function activate(Request $request, int $id)
    {
        $org = $this->org($request);

        $this->assertJourneyEntitlement($org);

        DB::transaction(function () use ($org, $id) {
            $journey = DB::table('automation_journeys')
                ->where('org_id', $org)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            abort_unless($journey, 404);

            $steps = DB::table('automation_journey_steps')
                ->where('journey_id', $id)
                ->orderBy('step_number')
                ->get();

            if ($steps->isEmpty()) {
                throw ValidationException::withMessages([
                    'journey' => 'Add at least one configured day before activation.',
                ]);
            }

            foreach ($steps as $step) {
                if (empty($step->template_name)) {
                    throw ValidationException::withMessages([
                        'journey' => 'Every configured day needs an approved English WhatsApp template before activation.',
                    ]);
                }

                $template = DB::table('whatsapp_message_templates')
                    ->where('org_id', $org)
                    ->where('name', $step->template_name)
                    ->where('language', 'en')
                    ->where('status', 'approved')
                    ->first(['components']);

                if (!$template) {
                    throw ValidationException::withMessages([
                        'journey' => 'An approved template is missing for one or more configured days.',
                    ]);
                }

                $components = is_string($template->components)
                    ? json_decode($template->components, true)
                    : $template->components;

                if (!is_array($components)) {
                    throw ValidationException::withMessages([
                        'journey' => 'Template component data is invalid. Sync the template again.',
                    ]);
                }

                $headers = [];
                foreach ($components as $component) {
                    if (!is_array($component)) {
                        throw ValidationException::withMessages([
                            'journey' => 'Template component data is invalid.',
                        ]);
                    }
                    if (strtoupper((string) ($component['type'] ?? '')) === 'HEADER') {
                        $headers[] = strtoupper((string) ($component['format'] ?? ''));
                    }
                }

                if (count($headers) > 1) {
                    throw ValidationException::withMessages([
                        'journey' => 'Template has an unsupported multiple-header configuration.',
                    ]);
                }

                $format = $headers[0] ?? null;
                $rules = [
                    'IMAGE' => ['image', ['jpg', 'jpeg', 'png'], ['image/jpeg', 'image/png'], 5242880],
                    'VIDEO' => ['video', ['mp4'], ['video/mp4'], 26214400],
                    'DOCUMENT' => ['document', ['pdf'], ['application/pdf'], 16777216],
                ];

                $fields = [
                    $step->media_path,
                    $step->media_type,
                    $step->media_original_name,
                    $step->media_mime_type,
                    $step->media_size,
                ];
                $hasMedia = count(array_filter($fields, fn ($v) => $v !== null && $v !== '')) > 0;

                if (isset($rules[$format])) {
                    [$expectedType, $extensions, $mimes, $maxSize] = $rules[$format];

                    if (
                        !$hasMedia ||
                        !is_string($step->media_path) ||
                        !is_string($step->media_type) ||
                        !is_string($step->media_original_name) ||
                        trim($step->media_original_name) === '' ||
                        !is_string($step->media_mime_type) ||
                        !is_numeric($step->media_size) ||
                        !is_numeric($step->step_number) ||
                        (int) $step->step_number < 0 ||
                        (int) $step->step_number > 14 ||
                        $step->media_type !== $expectedType
                    ) {
                        throw ValidationException::withMessages([
                            'journey' => 'A media template has missing or mismatched attachment details.',
                        ]);
                    }

                    $prefix = 'whatsapp-journeys/org_' . $org
                        . '/journey_' . $id
                        . '/day_' . (int) $step->step_number . '/';

                    $relative = str_starts_with($step->media_path, $prefix)
                        ? substr($step->media_path, strlen($prefix))
                        : '';

                    if (
                        !preg_match('/^[a-f0-9-]{36}\.(jpg|jpeg|png|mp4|pdf)$/i', $relative)
                    ) {
                        throw ValidationException::withMessages([
                            'journey' => 'Attachment path does not match this organization, journey, and day.',
                        ]);
                    }

                    $disk = \Illuminate\Support\Facades\Storage::disk('local');

                    if (!$disk->exists($step->media_path)) {
                        throw ValidationException::withMessages([
                            'journey' => 'A configured attachment is missing from private storage.',
                        ]);
                    }

                    $actualSize = $disk->size($step->media_path);
                    $actualMime = $disk->mimeType($step->media_path);
                    $extension = strtolower(pathinfo($step->media_path, PATHINFO_EXTENSION));

                    if (
                        (int) $step->media_size < 1 ||
                        $actualSize !== (int) $step->media_size ||
                        $actualSize > $maxSize ||
                        !in_array($extension, $extensions, true) ||
                        !in_array($actualMime, $mimes, true) ||
                        $actualMime !== $step->media_mime_type
                    ) {
                        throw ValidationException::withMessages([
                            'journey' => 'Attachment failed file integrity or template compatibility checks.',
                        ]);
                    }
                } elseif ($hasMedia) {
                    throw ValidationException::withMessages([
                        'journey' => 'An attachment is configured for a template without a supported media header.',
                    ]);
                } elseif ($format !== null && $format !== 'TEXT') {
                    throw ValidationException::withMessages([
                        'journey' => 'This template header format is not supported for journey delivery.',
                    ]);
                }
            }

            DB::table('automation_journeys')
                ->where('org_id', $org)
                ->where('id', $id)
                ->update(['is_active' => true, 'updated_at' => now()]);
        });

        return back()->with('success', 'Journey activated. Leads enter only through selected triggers or manual enrollment.');
    }

    public function pause(Request $request, int $id)
    {
        $org = $this->org($request);

        $updated = DB::table('automation_journeys')
            ->where('org_id', $org)
            ->where('id', $id)
            ->update(['is_active' => false, 'updated_at' => now()]);

        abort_unless($updated === 1, 404);

        return back()->with('success', 'Journey paused. Pending steps will not be processed while it is paused.');
    }

    public function enroll(Request $request, int $id)
    {
        $org = $this->org($request);
        $this->assertJourneyEntitlement($org);

        $data = $request->validate([
            'lead_id' => 'required|integer',
        ]);

        $lead = Lead::where('org_id', $org)->findOrFail($data['lead_id']);

        if (!in_array($lead->lead_status, [
            'qualified', 'site_visit_scheduled', 'site_visit_completed',
        ], true)) {
            throw ValidationException::withMessages([
                'lead_id' => 'Only Qualified, Site Visit Scheduled, or Site Visit Completed leads may be enrolled.',
            ]);
        }

        DB::transaction(function () use ($org, $id, $lead) {
            $lockedLead = Lead::where('org_id', $org)
                ->lockForUpdate()
                ->findOrFail($lead->id);

            $journey = DB::table('automation_journeys')
                ->where('org_id', $org)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();

            abort_unless($journey, 404);

            if (!$journey->is_active) {
                throw ValidationException::withMessages([
                    'journey' => 'Activate the journey before enrolling a lead.',
                ]);
            }

            $steps = DB::table('automation_journey_steps')
                ->where('journey_id', $id)
                ->where('channel', 'whatsapp')
                ->orderBy('step_number')
                ->get();

            if ($steps->isEmpty()) {
                throw ValidationException::withMessages([
                    'journey' => 'This journey has no configured steps.',
                ]);
            }

            if (DB::table('automation_enrollments')
                ->where('org_id', $org)
                ->where('journey_id', $id)
                ->where('lead_id', $lockedLead->id)
                ->exists()) {
                throw ValidationException::withMessages([
                    'lead_id' => 'This lead already has an enrollment in this journey.',
                ]);
            }

            $hasAppointmentSteps = $steps->contains(
                fn ($step) => ($step->schedule_anchor ?? 'enrollment') === 'appointment'
            );

            $appointment = null;

            if ($hasAppointmentSteps) {
                if ($lockedLead->lead_status !== 'site_visit_scheduled') {
                    throw ValidationException::withMessages([
                        'lead_id' => 'Appointment-relative journeys require a Site Visit Scheduled lead.',
                    ]);
                }

                $activeAppointments = DB::table('appointments')
                    ->where('org_id', $org)
                    ->where('lead_id', $lockedLead->id)
                    ->whereIn('status', ['scheduled', 'confirmed'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($activeAppointments->count() !== 1) {
                    throw ValidationException::withMessages([
                        'lead_id' => 'Exactly one active site visit appointment is required.',
                    ]);
                }

                $appointment = $activeAppointments->first();
            }

            $baseTime = now();
            $scheduled = [];

            foreach ($steps as $step) {
                if (($step->schedule_anchor ?? 'enrollment') === 'appointment') {
                    if ($appointment === null || $step->appointment_offset_minutes === null) {
                        throw ValidationException::withMessages([
                            'journey' => 'An appointment-relative step is missing its appointment or offset.',
                        ]);
                    }

                    $when = \Illuminate\Support\Carbon::parse(
                        $appointment->starts_at,
                        config('app.timezone', 'Asia/Kolkata')
                    )->addMinutes((int) $step->appointment_offset_minutes);
                } else {
                    $when = $baseTime->copy()->addHours(
                        max(0, (int) $step->delay_hours)
                    );
                }

                $scheduled[] = ['step' => $step, 'when' => $when];
            }

            $nextRunAt = collect($scheduled)->pluck('when')->sort()->first();

            $enrollmentId = DB::table('automation_enrollments')->insertGetId([
                'org_id' => $org,
                'journey_id' => $id,
                'lead_id' => $lockedLead->id,
                'status' => 'active',
                'current_step' => 0,
                'next_run_at' => $nextRunAt,
                'stopped_at' => null,
                'stop_reason' => null,
                'created_at' => $baseTime,
                'updated_at' => $baseTime,
            ]);

            foreach ($scheduled as $item) {
                DB::table('automation_step_executions')->insert([
                    'org_id' => $org,
                    'enrollment_id' => $enrollmentId,
                    'step_id' => $item['step']->id,
                    'appointment_id' => (
                        ($item['step']->schedule_anchor ?? 'enrollment') === 'appointment'
                            ? $appointment->id
                            : null
                    ),
                    'status' => 'pending',
                    'scheduled_at' => $item['when'],
                    'executed_at' => null,
                    'wa_message_id' => null,
                    'error_message' => null,
                    'created_at' => $baseTime,
                    'updated_at' => $baseTime,
                ]);
            }
        });

        return back()->with('success', 'Lead enrolled. Appointment-relative steps are linked to the active visit; sending remains subject to consent and WhatsApp checks.');
    }

}
