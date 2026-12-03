<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\OrganizationEntitlementService;
use App\Services\WhatsappCloudService;
use App\Services\WhatsappPhoneNumberService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ProcessAppointmentAutomation extends Command
{
    protected $signature = 'crm:appointment-automation';

    protected $description = 'Send consent-checked 24-hour and 3-hour appointment reminders';

    public function handle(
        WhatsappCloudService $wa,
        OrganizationEntitlementService $entitlements,
        WhatsappPhoneNumberService $phones
    ): int {
        $now = now();

        $this->processWindow(
            '24h',
            $now->copy()->addHours(24)->subMinutes(5),
            $now->copy()->addHours(24),
            $wa,
            $entitlements,
            $phones
        );

        $this->processWindow(
            '3h',
            $now->copy()->addHours(3)->subMinutes(5),
            $now->copy()->addHours(3),
            $wa,
            $entitlements,
            $phones
        );

        return self::SUCCESS;
    }

    private function processWindow(
        string $slot,
        $from,
        $to,
        WhatsappCloudService $wa,
        OrganizationEntitlementService $entitlements,
        WhatsappPhoneNumberService $phones
    ): void {
        $prefix = $slot === '24h' ? 'reminder_24h' : 'reminder_3h';

        $appointments = DB::table('appointments as a')
            ->join('leads as l', function ($join) {
                $join->on('l.id', '=', 'a.lead_id')
                    ->on('l.org_id', '=', 'a.org_id');
            })
            ->whereIn('a.status', ['scheduled', 'confirmed'])
            ->where('l.lead_status', 'site_visit_scheduled')
            ->whereBetween('a.starts_at', [
                $from->format('Y-m-d H:i:s'),
                $to->format('Y-m-d H:i:s'),
            ])
            ->where('a.' . $prefix . '_status', 'pending')
            ->orderBy('a.starts_at')
            ->limit(100)
            ->get([
                'a.id',
                'a.org_id',
                'a.lead_id',
                'a.starts_at',
                'a.status',
                'l.phone',
            ]);

        foreach ($appointments as $appointment) {
            $this->processOne(
                $appointment,
                $prefix,
                $wa,
                $entitlements,
                $phones,
                $from->format('Y-m-d H:i:s'),
                $to->format('Y-m-d H:i:s')
            );
        }
    }

    private function processOne(
        object $appointment,
        string $prefix,
        WhatsappCloudService $wa,
        OrganizationEntitlementService $entitlements,
        WhatsappPhoneNumberService $phones,
        string $windowStart,
        string $windowEnd
    ): void {
        $org = Organization::query()->find($appointment->org_id);

        if (
            !$org ||
            !$org->is_active ||
            !$entitlements->allows($org, 'appointment_whatsapp_reminders') ||
            !$entitlements->allowsWhatsApp($org)
        ) {
            $this->markManualRequired($appointment, $prefix, 'Organization or package is not eligible.');
            return;
        }

        $config = is_array($org->whatsapp_config)
            ? $org->whatsapp_config
            : [];

        $name = $prefix === 'reminder_24h'
            ? ($config['appointment_reminder_24h_template'] ?? null)
            : ($config['appointment_reminder_3h_template'] ?? null);

        $language = $prefix === 'reminder_24h'
            ? ($config['appointment_reminder_24h_language'] ?? null)
            : ($config['appointment_reminder_3h_language'] ?? null);

        if (
            !is_string($name) || trim($name) === '' ||
            !is_string($language) || trim($language) === '' ||
            empty($config['access_token']) ||
            empty($config['phone_number_id']) ||
            !preg_match('/^\d+$/', (string) $config['phone_number_id'])
        ) {
            $this->markManualRequired($appointment, $prefix, 'Template or WhatsApp configuration is missing.');
            return;
        }

        $template = DB::table('whatsapp_message_templates')
            ->where('org_id', $org->id)
            ->where('name', $name)
            ->where('language', $language)
            ->where('status', 'approved')
            ->first(
                Schema::hasColumn('whatsapp_message_templates', 'components')
                    ? ['name', 'language', 'status', 'components']
                    : ['name', 'language', 'status']
            );

        if (!$template) {
            $this->markManualRequired($appointment, $prefix, 'Exact tenant-approved template is unavailable.');
            return;
        }

        // Sender supplies no components: accept only parameter-free text templates.
        $components = is_string($template->components ?? null)
            ? json_decode($template->components, true)
            : ($template->components ?? null);

        if (!is_array($components) || $components === []) {
            $this->markManualRequired($appointment, $prefix, 'Template component data is missing or invalid.');
            return;
        }

        $componentJson = json_encode($components);

        if (
            !is_string($componentJson) ||
            preg_match('/\\{\\{\\s*\\d+\\s*\\}\\}/', $componentJson)
        ) {
            $this->markManualRequired($appointment, $prefix, 'Template variables need verified parameter mapping.');
            return;
        }

        foreach ($components as $component) {
            if (!is_array($component)) {
                $this->markManualRequired($appointment, $prefix, 'Template component structure is invalid.');
                return;
            }

            $type = strtoupper((string) ($component['type'] ?? ''));

            if (!in_array($type, ['HEADER', 'BODY', 'FOOTER'], true)) {
                $this->markManualRequired($appointment, $prefix, 'Template contains an unsupported component or button.');
                return;
            }

            if (
                $type === 'HEADER' &&
                strtoupper((string) ($component['format'] ?? 'TEXT')) !== 'TEXT'
            ) {
                $this->markManualRequired($appointment, $prefix, 'Media-header templates require manual handling.');
                return;
            }
        }

        $conversation = $this->findEligibleConversation(
            (int) $appointment->org_id,
            (int) $appointment->lead_id,
            (string) $appointment->phone,
            $phones
        );

        if (!$conversation) {
            $this->markManualRequired($appointment, $prefix, 'Verified WhatsApp opt-in conversation is unavailable.');
            return;
        }

        // Lock in the same order as the Site Visit Calendar: lead, then appointment.
        $claimed = DB::transaction(function () use ($appointment, $prefix, $windowStart, $windowEnd) {
            $lead = DB::table('leads')
                ->where('id', $appointment->lead_id)
                ->where('org_id', $appointment->org_id)
                ->lockForUpdate()
                ->first(['id', 'lead_status']);

            $lockedAppointment = DB::table('appointments')
                ->where('id', $appointment->id)
                ->where('org_id', $appointment->org_id)
                ->lockForUpdate()
                ->first(['id', 'status', 'starts_at', $prefix . '_status']);

            if (
                !$lead ||
                $lead->lead_status !== 'site_visit_scheduled' ||
                !$lockedAppointment ||
                !in_array($lockedAppointment->status, ['scheduled', 'confirmed'], true) ||
                $lockedAppointment->starts_at < $windowStart ||
                $lockedAppointment->starts_at > $windowEnd ||
                $lockedAppointment->{$prefix . '_status'} !== 'pending'
            ) {
                return false;
            }

            return DB::table('appointments')
                ->where('id', $appointment->id)
                ->where('org_id', $appointment->org_id)
                ->where($prefix . '_status', 'pending')
                ->update([
                    $prefix . '_status' => 'processing',
                    $prefix . '_attempted_at' => now(),
                    'updated_at' => now(),
                ]) === 1;
        });

        if (!$claimed) {
            return;
        }

        // Recheck after claim, immediately before the provider request.
        $stillEligible = DB::table('appointments as a')
            ->join('leads as l', function ($join) {
                $join->on('l.id', '=', 'a.lead_id')
                    ->on('l.org_id', '=', 'a.org_id');
            })
            ->where('a.id', $appointment->id)
            ->where('a.org_id', $appointment->org_id)
            ->whereIn('a.status', ['scheduled', 'confirmed'])
            ->whereBetween('a.starts_at', [$windowStart, $windowEnd])
            ->where('l.lead_status', 'site_visit_scheduled')
            ->exists();

        if (!$stillEligible) {
            DB::table('appointments')
                ->where('id', $appointment->id)
                ->where('org_id', $appointment->org_id)
                ->where($prefix . '_status', 'processing')
                ->update([
                    $prefix . '_status' => 'manual_required',
                    'updated_at' => now(),
                ]);
            return;
        }

        // From this point onward, any exception is ambiguous.
        // Never reset the claim to pending and never automatically retry.
        try {
            $message = $wa->sendTemplate(
                $org,
                $conversation,
                $name,
                $language,
                [],
                null
            );

            if (
                !$message instanceof WhatsappMessage ||
                (int) $message->org_id !== (int) $appointment->org_id ||
                (int) $message->conversation_id !== (int) $conversation->id ||
                $message->direction !== 'outbound' ||
                !is_string($message->wamid) ||
                trim($message->wamid) === ''
            ) {
                throw new \RuntimeException('Provider result could not be confirmed.');
            }

            DB::table('appointments')
                ->where('id', $appointment->id)
                ->where('org_id', $appointment->org_id)
                ->where($prefix . '_status', 'processing')
                ->update([
                    $prefix . '_status' => 'sent',
                    $prefix . '_sent_at' => now(),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $e) {
            try {
                DB::table('appointments')
                    ->where('id', $appointment->id)
                    ->where('org_id', $appointment->org_id)
                    ->where($prefix . '_status', 'processing')
                    ->update([
                        $prefix . '_status' => 'unknown',
                        'updated_at' => now(),
                    ]);
            } catch (Throwable $markError) {
                Log::error('Appointment reminder outcome could not be recorded.', [
                    'org_id' => $appointment->org_id,
                    'appointment_id' => $appointment->id,
                    'slot' => $prefix,
                    'exception_class' => get_class($markError),
                ]);
            }

            Log::warning('Appointment reminder has an ambiguous provider outcome; automatic retry blocked.', [
                'org_id' => $appointment->org_id,
                'appointment_id' => $appointment->id,
                'slot' => $prefix,
                'exception_class' => get_class($e),
            ]);
        }
    }

    private function findEligibleConversation(
        int $orgId,
        int $leadId,
        string $phone,
        WhatsappPhoneNumberService $phones
    ): ?WhatsappConversation {
        $canonicalPhone = $phones->normalizeLeadPhone($phone);

        if ($canonicalPhone === null) {
            return null;
        }

        $conversation = WhatsappConversation::query()
            ->where('org_id', $orgId)
            ->where('lead_id', $leadId)
            ->where('customer_opted_in', true)
            ->get()
            ->first(fn ($candidate) =>
                $phones->normalizeWhatsAppId((string) $candidate->wa_id) === $canonicalPhone
            );

        if (
            !$conversation ||
            !$phones->hasVerifiedWhatsAppIdConsent($orgId, (string) $conversation->wa_id)
        ) {
            return null;
        }

        return $conversation;
    }

    private function markManualRequired(
        object $appointment,
        string $prefix,
        string $reason
    ): void {
        DB::table('appointments')
            ->where('id', $appointment->id)
            ->where('org_id', $appointment->org_id)
            ->where($prefix . '_status', 'pending')
            ->update([
                $prefix . '_status' => 'manual_required',
                'updated_at' => now(),
            ]);

        Log::info('Appointment reminder requires manual review; no WhatsApp message sent.', [
            'org_id' => $appointment->org_id,
            'appointment_id' => $appointment->id,
            'slot' => $prefix,
            'reason' => $reason,
        ]);
    }
}
