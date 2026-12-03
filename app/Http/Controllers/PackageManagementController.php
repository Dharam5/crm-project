<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\OrganizationServiceControl;
use App\Models\OrganizationSubscription;
use App\Models\OrganizationSubscriptionEvent;
use App\Models\PackageUpgradeRequest;
use App\Models\PlatformAuditLog;
use App\Models\SubscriptionPackage;
use App\Models\SubscriptionPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PackageManagementController extends Controller
{
    public function index()
    {
        $organizations = Organization::query()
            ->with([
                'subscription.package',
                'serviceControl',
            ])
            ->withCount('users')
            ->orderBy('name')
            ->paginate(20, ['*'], 'organizations_page');

        $packages = SubscriptionPackage::orderBy('sort_order')->get();

        $upgradeRequests = PackageUpgradeRequest::with([
            'organization:id,name',
            'requestedPackage:id,name',
            'requestedBy:id,name,email',
            'reviewedBy:id,name',
        ])->latest()->paginate(15, ['*'], 'requests_page');

        $payments = SubscriptionPayment::with([
            'organization:id,name',
            'package:id,name',
            'recordedBy:id,name',
        ])->latest()->paginate(25, ['*'], 'payments_page');

        $events = OrganizationSubscriptionEvent::with([
            'organization:id,name',
            'fromPackage:id,name',
            'toPackage:id,name',
            'actor:id,name',
        ])->latest()->paginate(25, ['*'], 'events_page');

        $auditLogs = PlatformAuditLog::with([
            'organization:id,name',
            'actor:id,name',
        ])->latest()->paginate(25, ['*'], 'audit_page');

        return view('admin.packages', compact(
            'organizations',
            'packages',
            'upgradeRequests',
            'payments',
            'events',
            'auditLogs'
        ));
    }

    public function updatePackage(Request $request, SubscriptionPackage $package)
    {
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:2000'],
            'monthly_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'annual_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'is_active' => ['required', 'boolean'],
        ]);

        $before = [
            'description' => $package->description,
            'monthly_price' => $package->monthly_price,
            'annual_price' => $package->annual_price,
            'is_active' => $package->is_active,
        ];

        DB::transaction(function () use ($package, $data, $before, $request) {
            $package->update($data);

            $this->audit(
                $request,
                'package.updated',
                null,
                $package,
                $before,
                [
                    'description' => $package->description,
                    'monthly_price' => $package->monthly_price,
                    'annual_price' => $package->annual_price,
                    'is_active' => $package->is_active,
                ]
            );
        });

        return back()->with('success', 'Package pricing and settings updated.');
    }

    public function saveSubscription(Request $request, Organization $organization)
    {
        $data = $request->validate([
            'package_id' => [
                'required',
                'integer',
                Rule::exists('subscription_packages', 'id')->where('is_active', true),
            ],
            'status' => ['required', Rule::in(['active', 'suspended', 'cancelled'])],
            'billing_cycle' => ['required', Rule::in(['monthly', 'annual'])],
            'starts_at' => ['required', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'agreed_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $data['discount_amount'] = $data['discount_amount'] ?? 0;
        $data['currency'] = 'INR';
        $data['assigned_by'] = $request->user()->id;

        DB::transaction(function () use ($organization, $data, $request) {
            $subscription = OrganizationSubscription::where('org_id', $organization->id)
                ->lockForUpdate()
                ->first();

            $oldPackageId = $subscription?->package_id;
            $before = $subscription?->only([
                'package_id', 'status', 'billing_cycle', 'starts_at',
                'expires_at', 'agreed_price', 'discount_amount', 'notes',
            ]);

            if ($subscription) {
                $subscription->update($data);
            } else {
                $subscription = OrganizationSubscription::create([
                    'org_id' => $organization->id,
                    ...$data,
                ]);
            }

            $newPackageId = (int) $subscription->package_id;

            OrganizationSubscriptionEvent::create([
                'org_id' => $organization->id,
                'subscription_id' => $subscription->id,
                'from_package_id' => $oldPackageId,
                'to_package_id' => $newPackageId,
                'event_type' => $oldPackageId === null
                    ? 'package_assigned'
                    : ($oldPackageId === $newPackageId ? 'subscription_updated' : 'package_changed'),
                'billing_cycle' => $subscription->billing_cycle,
                'price_snapshot' => $subscription->agreed_price,
                'starts_at' => $subscription->starts_at,
                'expires_at' => $subscription->expires_at,
                'actor_id' => $request->user()->id,
                'notes' => $subscription->notes,
                'metadata' => [
                    'status' => $subscription->status,
                    'discount_amount' => $subscription->discount_amount,
                ],
            ]);

            $this->audit(
                $request,
                'organization.subscription_saved',
                $organization->id,
                $subscription,
                $before,
                $subscription->only([
                    'package_id', 'status', 'billing_cycle', 'starts_at',
                    'expires_at', 'agreed_price', 'discount_amount', 'notes',
                ])
            );
        });

        return back()->with('success', 'Organization subscription saved and history recorded.');
    }

    public function recordPayment(Request $request, Organization $organization)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99'],
            'payment_method' => ['required', Rule::in(['upi', 'bank_transfer', 'cash', 'other'])],
            'status' => ['required', Rule::in(['pending', 'paid', 'failed', 'refunded'])],
            'reference' => ['nullable', 'string', 'max:255'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $subscription = $organization->subscription;
        $data['org_id'] = $organization->id;
        $data['subscription_id'] = $subscription?->id;
        $data['package_id'] = $subscription?->package_id;
        $data['currency'] = 'INR';
        $data['recorded_by'] = $request->user()->id;

        if ($data['status'] === 'paid' && empty($data['paid_at'])) {
            $data['paid_at'] = now();
        }

        if ($data['status'] !== 'paid') {
            $data['paid_at'] = null;
        }

        DB::transaction(function () use ($data, $organization, $request) {
            $payment = SubscriptionPayment::create($data);

            $this->audit(
                $request,
                'subscription.payment_recorded',
                $organization->id,
                $payment,
                null,
                $payment->only([
                    'amount', 'currency', 'payment_method',
                    'status', 'reference', 'paid_at',
                ])
            );
        });

        return back()->with('success', 'Payment record saved.');
    }

    public function updateServiceControls(Request $request, Organization $organization)
    {
        $data = $request->validate([
            'organization_enabled' => ['required', 'boolean'],
            'ai_calling_enabled' => ['required', 'boolean'],
            'whatsapp_automation_enabled' => ['required', 'boolean'],
            'manual_no_show_recovery_enabled' => ['required', 'boolean'],
        ]);

        $recoveryEnabled = (bool) $data['manual_no_show_recovery_enabled'];
        unset($data['manual_no_show_recovery_enabled']);

        DB::transaction(function () use ($organization, $data, $request, $recoveryEnabled) {
            $lockedOrganization = Organization::whereKey($organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            $control = OrganizationServiceControl::where('org_id', $organization->id)
                ->lockForUpdate()
                ->first();

            $before = $control
                ? array_merge(
                    $control->only([
                        'organization_enabled',
                        'ai_calling_enabled',
                        'whatsapp_automation_enabled',
                    ]),
                    [
                        'manual_no_show_recovery_enabled_at' =>
                            $lockedOrganization->manual_no_show_recovery_enabled_at,
                    ]
                )
                : null;

            if ($recoveryEnabled) {
                $lockedOrganization->manual_no_show_recovery_enabled_at =
                    $lockedOrganization->manual_no_show_recovery_enabled_at ?? now();
            } else {
                $lockedOrganization->manual_no_show_recovery_enabled_at = null;
            }

            $lockedOrganization->save();

            if (!$control) {
                $control = OrganizationServiceControl::create([
                    'org_id' => $organization->id,
                    ...$data,
                    'changed_by' => $request->user()->id,
                ]);
            } else {
                $control->update([
                    ...$data,
                    'changed_by' => $request->user()->id,
                ]);
            }

            $after = array_merge(
                $control->only([
                    'organization_enabled',
                    'ai_calling_enabled',
                    'whatsapp_automation_enabled',
                ]),
                [
                    'manual_no_show_recovery_enabled_at' =>
                        $lockedOrganization->manual_no_show_recovery_enabled_at,
                ]
            );

            $this->audit(
                $request,
                'organization.service_controls_updated',
                $organization->id,
                $control,
                $before,
                $after
            );
        });

        return back()->with('success', 'Organization service controls updated.');
    }

    private function audit(
        Request $request,
        string $action,
        ?int $organizationId,
        $subject,
        ?array $before,
        ?array $after
    ): void {
        PlatformAuditLog::create([
            'org_id' => $organizationId,
            'actor_user_id' => $request->user()->id,
            'action' => $action,
            'subject_type' => is_object($subject) ? get_class($subject) : null,
            'subject_id' => is_object($subject) ? $subject->getKey() : null,
            'before_data' => $before,
            'after_data' => $after,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 2000),
        ]);
    }
}
