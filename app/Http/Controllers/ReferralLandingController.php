<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReferralLandingController extends Controller
{
    public function show(string $code)
    {
        $referral = DB::table('referrals')->where('referral_code', strtoupper($code))->first();
        abort_unless($referral && $referral->status === 'pending', 404, 'This referral link is not valid or has expired.');

        $program = DB::table('referral_programs')->find($referral->program_id);
        $org = \App\Models\Organization::find($referral->org_id);

        return view('referral.landing', compact('referral', 'program', 'org', 'code'));
    }

    public function submit(Request $r, string $code)
    {
        $d = $r->validate([
            'name' => 'required|string|max:160',
            'phone' => 'required|string|max:40',
            'email' => 'nullable|email|max:160',
            'phone_call_consent' => 'sometimes|accepted',
            'whatsapp_consent' => 'sometimes|accepted',
        ]);

        $normalizedPhone = null;

        if (($d['whatsapp_consent'] ?? null) === '1') {
            $normalizedPhone = app(\App\Services\WhatsappPhoneNumberService::class)
                ->normalizeLeadPhone($d['phone']);

            if (!$normalizedPhone) {
                throw ValidationException::withMessages([
                    'phone' => 'Enter a valid phone number to provide WhatsApp consent.',
                ]);
            }
        }

        $voicePhone = (($d['phone_call_consent'] ?? null) === '1')
            ? app(\App\Services\PhoneCallEligibilityService::class)->normalizePhone($d['phone'])
            : null;

        $orgIdForLock = null;

        if ($voicePhone) {
            $referralForLock = DB::table('referrals')
                ->where('referral_code', strtoupper($code))
                ->where('status', 'pending')
                ->first();

            abort_unless($referralForLock, 404);
            $orgIdForLock = (int) $referralForLock->org_id;
        }

        $submit = function () use ($d, $code, $normalizedPhone, $voicePhone, $orgIdForLock) {
            DB::transaction(function () use ($d, $code, $normalizedPhone, $voicePhone, $orgIdForLock) {
            $referral = DB::table('referrals')
                ->where('referral_code', strtoupper($code))
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();

            abort_unless($referral, 404);
            abort_unless(
                !$voicePhone || (int) $referral->org_id === $orgIdForLock,
                404
            );

            $org = \App\Models\Organization::findOrFail($referral->org_id);

            $lead = \App\Models\Lead::create([
                'org_id' => $org->id,
                'name' => $d['name'],
                'phone' => $d['phone'],
                'email' => $d['email'] ?? null,
                'source' => 'referral',
                'lead_status' => 'new_lead',
                'stage' => 'new',
                'ai_initial_call_status' => 'pending',
                'ai_initial_call_count' => 0,
            ]);

            if ($voicePhone) {
                $voiceSuppressed = DB::table('phone_call_suppressions')
                    ->where('org_id', $org->id)
                    ->where('phone', $voicePhone)
                    ->where('is_active', true)
                    ->exists();

                if (!$voiceSuppressed) {
                    \App\Models\PhoneCallConsent::create([
                        'org_id' => $org->id,
                        'lead_id' => $lead->id,
                        'phone' => $voicePhone,
                        'status' => 'consented',
                        'source' => 'referral',
                        'evidence_reference' => 'referral-code:' . strtoupper($code),
                        'evidence_notes' => 'Visitor checked the optional voice-call consent checkbox. Wording: I agree to receive automated and promotional voice calls about this enquiry. This consent is optional and is not required to submit the enquiry. I may withdraw my consent at any time.',
                        'consented_at' => now(),
                    ]);
                }
            }

            if ($normalizedPhone) {
                $now = now();

                DB::table('whatsapp_consents')->insertOrIgnore([
                    'org_id' => $org->id,
                    'phone' => $normalizedPhone,
                    'status' => 'opted_in',
                    'source' => 'referral',
                    'consented_at' => $now,
                    'opted_out_at' => null,
                    'evidence_reference' => 'referral-code:' . strtoupper($code),
                    'evidence_notes' => 'Visitor explicitly checked the optional WhatsApp consent checkbox. Wording: I agree to receive WhatsApp messages about my enquiry, project updates and offers. This consent is optional and not required to submit the form. I can withdraw consent anytime by replying STOP.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('whatsapp_consents')
                    ->where('org_id', $org->id)
                    ->where('phone', $normalizedPhone)
                    ->where('status', 'opted_in')
                    ->update([
                        'source' => 'referral',
                        'consented_at' => $now,
                        'evidence_reference' => 'referral-code:' . strtoupper($code),
                        'evidence_notes' => 'Visitor explicitly checked the optional WhatsApp consent checkbox. Wording: I agree to receive WhatsApp messages about my enquiry, project updates and offers. This consent is optional and not required to submit the form. I can withdraw consent anytime by replying STOP.',
                        'updated_at' => $now,
                    ]);
            }

            \App\Models\LeadStatusHistory::create([
                'lead_id' => $lead->id,
                'org_id' => $org->id,
                'changed_by' => null,
                'from_status' => null,
                'to_status' => 'new_lead',
                'changed_at' => now(),
                'change_source' => 'referral',
                'change_reason' => 'Lead created from referral submission.',
            ]);

            app(\App\Services\WhatsappJourneyTriggerService::class)
                ->enrollForNewLead($lead);

            DB::table('referrals')
                ->where('referral_code', strtoupper($code))
                ->where('status', 'pending')
                ->update([
                    'referred_lead_id' => $lead->id,
                    'referred_name' => $d['name'],
                    'referred_phone' => $d['phone'],
                    'status' => 'converted',
                    'converted_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        };

        if ($voicePhone) {
            app(\App\Services\PhoneCallPolicyLock::class)->run(
                $orgIdForLock,
                $voicePhone,
                $submit
            );
        } else {
            $submit();
        }

        return redirect("/r/{$code}/thanks");
    }

    public function thanks(string $code)
    {
        return view('referral.thanks', compact('code'));
    }
}
