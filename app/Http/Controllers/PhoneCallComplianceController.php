<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\PhoneCallConsent;
use App\Models\PhoneCallSuppression;
use App\Services\PhoneCallEligibilityService;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PhoneCallComplianceController extends Controller
{
    private function lead(Request $request, int $id): Lead
    {
        $user = $request->user();

        abort_unless($user && $user->org_id, 403);

        return Lead::query()
            ->where('org_id', $user->org_id)
            ->findOrFail($id);
    }

    public function revokeConsent(Request $request, int $id, PhoneCallEligibilityService $eligibility)
    {
        $lead = $this->lead($request, $id);
        $data = $request->validate([
            'source' => ['required', Rule::in(['inbound_call', 'inbound_message', 'customer_request', 'other'])],
            'evidence_reference' => ['nullable', 'string', 'max:2000'],
            'evidence_notes' => ['required', 'string', 'min:5', 'max:5000'],
        ]);

        $phone = $eligibility->normalizePhone($lead->phone);
        if (!$phone) {
            return back()->withErrors(['phone' => 'The lead has no valid phone number.']);
        }

        try {
            app(\App\Services\PhoneCallPolicyLock::class)->run(
                (int) $lead->org_id,
                $phone,
                function () use ($request, $lead, $data, $phone) {
                    DB::transaction(function () use ($request, $lead, $data, $phone) {
                        $now = now();

                        PhoneCallConsent::create([
                            'org_id' => $lead->org_id,
                            'lead_id' => $lead->id,
                            'phone' => $phone,
                            'status' => 'revoked',
                            'source' => $data['source'],
                            'evidence_reference' => $data['evidence_reference'] ?? null,
                            'evidence_notes' => $data['evidence_notes'],
                            'revoked_at' => $now,
                            'recorded_by' => $request->user()->id,
                        ]);

                        try {
                            DB::table('phone_call_suppressions')->insert([
                                'org_id' => $lead->org_id,
                                'phone' => $phone,
                                'reason' => 'customer_opt_out',
                                'source' => $data['source'],
                                'evidence_reference' => $data['evidence_reference'] ?? null,
                                'notes' => $data['evidence_notes'],
                                'is_active' => true,
                                'suppressed_at' => $now,
                                'recorded_by' => $request->user()->id,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        } catch (QueryException $e) {
                            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                                throw $e;
                            }
                        }
                    });
                }
            );
        } catch (\App\Exceptions\CallPreflightRejectedException $e) {
            return back()->withErrors(['phone' => $e->getMessage()]);
        }

        return back()->with('success', 'Voice consent withdrawal recorded. Calls to this phone are blocked for this organization.');
    }

    public function addSuppression(Request $request, int $id, PhoneCallEligibilityService $eligibility)
    {
        $lead = $this->lead($request, $id);
        $data = $request->validate([
            'reason' => ['required', Rule::in(['internal_dnd', 'regulatory_dnd', 'other'])],
            'source' => ['required', Rule::in(['inbound_call', 'inbound_message', 'customer_request', 'compliance_review', 'other'])],
            'evidence_reference' => ['nullable', 'string', 'max:2000'],
            'notes' => ['required', 'string', 'min:5', 'max:5000'],
        ]);

        $phone = $eligibility->normalizePhone($lead->phone);
        if (!$phone) {
            return back()->withErrors(['phone' => 'The lead has no valid phone number.']);
        }

        try {
            app(\App\Services\PhoneCallPolicyLock::class)->run(
                (int) $lead->org_id,
                $phone,
                function () use ($request, $lead, $data, $phone) {
                    DB::transaction(function () use ($request, $lead, $data, $phone) {
                        $now = now();

                        DB::table('phone_call_suppressions')->insert([
                            'org_id' => $lead->org_id,
                            'phone' => $phone,
                            'reason' => $data['reason'],
                            'source' => $data['source'],
                            'evidence_reference' => $data['evidence_reference'] ?? null,
                            'notes' => $data['notes'],
                            'is_active' => true,
                            'suppressed_at' => $now,
                            'recorded_by' => $request->user()->id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    });
                }
            );
        } catch (\App\Exceptions\CallPreflightRejectedException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            return back()->withErrors(['reason' => 'This phone number is already suppressed.']);
        }

        return back()->with('success', 'Phone number added to the organization call suppression list.');
    }

    public function releaseSuppression(Request $request, int $lead, int $suppression)
    {
        $user = $request->user();
        abort_unless(
            $user && $user->org_id && in_array($user->role, ['owner', 'admin'], true),
            403
        );

        $leadRecord = $this->lead($request, $lead);
        $phone = app(PhoneCallEligibilityService::class)->normalizePhone($leadRecord->phone);
        abort_unless($phone, 404);

        $data = $request->validate([
            'release_notes' => ['required', 'string', 'min:5', 'max:5000'],
        ]);

        try {
            $released = app(\App\Services\PhoneCallPolicyLock::class)->run(
                (int) $user->org_id,
                $phone,
                function () use ($user, $phone, $suppression, $data) {
                    return DB::transaction(function () use ($user, $phone, $suppression, $data) {
                        $record = PhoneCallSuppression::query()
                            ->where('org_id', $user->org_id)
                            ->where('phone', $phone)
                            ->whereKey($suppression)
                            ->lockForUpdate()
                            ->firstOrFail();

                        if (!$record->is_active) {
                            return false;
                        }

                        $record->update([
                            'is_active' => false,
                            'released_at' => now(),
                            'released_by' => $user->id,
                            'release_notes' => $data['release_notes'],
                        ]);

                        return true;
                    });
                }
            );
        } catch (\App\Exceptions\CallPreflightRejectedException $e) {
            return back()->withErrors(['release_notes' => $e->getMessage()]);
        }

        if (!$released) {
            return back()->withErrors([
                'release_notes' => 'This suppression has already been released.',
            ]);
        }

        return back()->with('success', 'Suppression released. This does not restore phone-call consent.');
    }

}
