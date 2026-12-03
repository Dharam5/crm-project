<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadForm;
use App\Models\FormSubmission;
use App\Models\LeadStatusHistory;
use App\Models\PhoneCallConsent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublicFormController extends Controller
{
    public function show(string $slug)
    {
        $form = LeadForm::where('slug', $slug)
            ->where('status', 'published')
            ->firstOrFail();

        return view('forms.public', compact('form'));
    }

    public function submit(Request $r, string $slug)
    {
        $form = LeadForm::where('slug', $slug)
            ->where('status', 'published')
            ->firstOrFail();

        $data = $r->validate([
            'name' => 'required|string|max:160',
            'email' => 'nullable|email',
            'phone' => 'required|string|max:40',
            'phone_call_consent' => 'sometimes|accepted',
            'whatsapp_consent' => 'sometimes|accepted',
        ]);

        $normalizedPhone = null;

        if (($data['whatsapp_consent'] ?? null) === '1') {
            $normalizedPhone = app(\App\Services\WhatsappPhoneNumberService::class)
                ->normalizeLeadPhone($data['phone']);

            if (!$normalizedPhone) {
                throw ValidationException::withMessages([
                    'phone' => 'Enter a valid phone number to provide WhatsApp consent.',
                ]);
            }
        }

        $voicePhone = (($data['phone_call_consent'] ?? null) === '1')
            ? app(\App\Services\PhoneCallEligibilityService::class)->normalizePhone($data['phone'])
            : null;

        $submit = function () use ($r, $form, $data, $normalizedPhone, $voicePhone) {
            DB::transaction(function () use ($r, $form, $data, $normalizedPhone, $voicePhone) {
            $lead = Lead::create([
                'org_id' => $form->org_id,
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'],
                'source' => 'form',
                'stage' => 'new',
                'lead_status' => 'new_lead',
                'ai_initial_call_status' => 'pending',
                'ai_initial_call_count' => 0,
                'custom_fields' => array_diff_key(
                    $r->all(),
                    array_flip([
                        '_token', 'name', 'email', 'phone',
                        'phone_call_consent', 'whatsapp_consent',
                    ])
                ),
            ]);

            if ($voicePhone) {
                $voiceSuppressed = DB::table('phone_call_suppressions')
                    ->where('org_id', $form->org_id)
                    ->where('phone', $voicePhone)
                    ->where('is_active', true)
                    ->exists();

                if (!$voiceSuppressed) {
                    PhoneCallConsent::create([
                        'org_id' => $form->org_id,
                        'lead_id' => $lead->id,
                        'phone' => $voicePhone,
                        'status' => 'consented',
                        'source' => 'web_form',
                        'evidence_reference' => 'lead-form:' . $form->slug,
                        'evidence_notes' => 'Visitor checked the optional voice-call consent checkbox. Wording: I agree to receive automated and promotional voice calls about this enquiry. This consent is optional and is not required to submit the enquiry. I may withdraw my consent at any time.',
                        'consented_at' => now(),
                    ]);
                }
            }

            if ($normalizedPhone) {
                $now = now();

                DB::table('whatsapp_consents')->insertOrIgnore([
                    'org_id' => $form->org_id,
                    'phone' => $normalizedPhone,
                    'status' => 'opted_in',
                    'source' => 'web_form',
                    'consented_at' => $now,
                    'opted_out_at' => null,
                    'evidence_reference' => 'lead-form:' . $form->slug,
                    'evidence_notes' => 'Visitor explicitly checked the optional WhatsApp consent checkbox. Wording: I agree to receive WhatsApp messages about my enquiry, project updates and offers. This consent is optional and not required to submit the form. I can withdraw consent anytime by replying STOP.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('whatsapp_consents')
                    ->where('org_id', $form->org_id)
                    ->where('phone', $normalizedPhone)
                    ->where('status', 'opted_in')
                    ->update([
                        'source' => 'web_form',
                        'consented_at' => $now,
                        'evidence_reference' => 'lead-form:' . $form->slug,
                        'evidence_notes' => 'Visitor explicitly checked the optional WhatsApp consent checkbox. Wording: I agree to receive WhatsApp messages about my enquiry, project updates and offers. This consent is optional and not required to submit the form. I can withdraw consent anytime by replying STOP.',
                        'updated_at' => $now,
                    ]);
            }

            LeadStatusHistory::create([
                'lead_id' => $lead->id,
                'org_id' => $form->org_id,
                'changed_by' => null,
                'from_status' => null,
                'to_status' => 'new_lead',
                'changed_at' => now(),
                'change_source' => 'public_form',
                'change_reason' => 'Created from public lead form submission.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForNewLead($lead);

            FormSubmission::create([
                'form_id' => $form->id,
                'org_id' => $form->org_id,
                'lead_id' => $lead->id,
                'data' => $r->except('_token'),
            ]);

            $form->increment('submission_count');
            });
        };

        if ($voicePhone) {
            app(\App\Services\PhoneCallPolicyLock::class)->run(
                (int) $form->org_id,
                $voicePhone,
                $submit
            );
        } else {
            $submit();
        }

        return view('forms.thanks');
    }
}
