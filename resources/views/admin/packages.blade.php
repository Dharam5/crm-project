@extends('layouts.app')

@section('title', 'Package Management')
@section('heading', 'Platform administration')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">

    <div>
        <h1 class="text-2xl font-bold">Package Management</h1>
        <p class="text-sm text-slate-500 mt-1">Configure plans, subscriptions, payments and organization service access.</p>
    </div>

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 text-green-800 rounded-lg p-3">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="bg-red-50 border border-red-200 text-red-800 rounded-lg p-3">
            <strong>Please correct the following:</strong>
            <ul class="list-disc pl-5 mt-1">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- PACKAGE CATALOG --}}
    <section>
        <h2 class="text-lg font-bold mb-3">Package catalogue and pricing</h2>
        <div class="grid lg:grid-cols-3 gap-4">
            @foreach($packages as $package)
                <form method="POST" action="{{ route('admin.packages.update', $package) }}"
                      class="bg-white border rounded-xl p-5 space-y-3">
                    @csrf
                    @method('PATCH')

                    <div class="flex justify-between items-start gap-2">
                        <div>
                            <h3 class="font-bold text-lg">{{ $package->name }}</h3>
                            <p class="text-xs text-slate-500">{{ $package->slug }}</p>
                        </div>
                        <span class="text-xs rounded-full px-2 py-1 {{ $package->is_active ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-600' }}">
                            {{ $package->is_active ? 'Active' : 'Inactive' }}
                        </span>
                    </div>

                    <div>
                        <label class="block text-sm font-medium mb-1">Description</label>
                        <textarea name="description" rows="2" maxlength="2000"
                                  class="w-full border rounded-lg p-2">{{ old('description', $package->description) }}</textarea>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-sm font-medium mb-1">Monthly price (₹)</label>
                            <input type="number" step="0.01" min="0" name="monthly_price"
                                   value="{{ old('monthly_price', $package->monthly_price) }}"
                                   class="w-full border rounded-lg p-2">
                        </div>
                        <div>
                            <label class="block text-sm font-medium mb-1">Annual price (₹)</label>
                            <input type="number" step="0.01" min="0" name="annual_price"
                                   value="{{ old('annual_price', $package->annual_price) }}"
                                   class="w-full border rounded-lg p-2">
                        </div>
                    </div>

                    <label class="flex items-center gap-2 text-sm">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" value="1" @checked($package->is_active)>
                        Package available for new assignments
                    </label>

                    <button class="w-full bg-slate-900 hover:bg-slate-800 text-white rounded-lg py-2 font-semibold">
                        Save package settings
                    </button>

                    @if(is_array($package->features))
                        <div class="border-t pt-3">
                            <p class="text-xs font-semibold text-slate-500 mb-2">CONFIGURED FEATURES</p>
                            <div class="space-y-1">
                                @foreach($package->features as $feature => $enabled)
                                    <div class="flex justify-between gap-2 text-xs">
                                        <span class="text-slate-600">{{ ucwords(str_replace('_', ' ', $feature)) }}</span>
                                        <span class="{{ $enabled ? 'text-green-700' : 'text-slate-400' }}">
                                            {{ $enabled ? 'Included' : 'Not included' }}
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </form>
            @endforeach
        </div>
    </section>

    {{-- ORGANIZATIONS --}}
    <section>
        <h2 class="text-lg font-bold mb-3">Organization subscriptions and service controls</h2>

        <div class="space-y-5">
            @forelse($organizations as $organization)
                @php
                    $subscription = $organization->subscription;
                    $control = $organization->serviceControl;
                @endphp

                <div class="bg-white border rounded-xl overflow-hidden">
                    <div class="p-4 bg-slate-50 border-b flex flex-wrap justify-between gap-2">
                        <div>
                            <h3 class="font-bold">{{ $organization->name }}</h3>
                            <p class="text-xs text-slate-500">
                                {{ $organization->slug }} · {{ $organization->users_count }} team members
                                · Organization record: {{ $organization->is_active ? 'Active' : 'Inactive' }}
                            </p>
                        </div>
                        <div class="text-sm">
                            <span class="font-medium">Current package:</span>
                            {{ $subscription?->package?->name ?? 'Not assigned' }}
                            <span class="text-slate-500">({{ $subscription?->status ?? 'No subscription' }})</span>
                        </div>
                    </div>

                    <div class="p-4 grid xl:grid-cols-2 gap-6">

                        {{-- SUBSCRIPTION FORM --}}
                        <form method="POST"
                              action="{{ route('admin.organizations.subscription', $organization) }}"
                              class="space-y-3">
                            @csrf
                            @method('PUT')

                            <h4 class="font-semibold">Assign or update subscription</h4>

                            <div>
                                <label class="block text-sm font-medium mb-1">Package</label>
                                <select name="package_id" required class="w-full border rounded-lg p-2">
                                    <option value="">Select package</option>
                                    @foreach($packages->where('is_active', true) as $package)
                                        <option value="{{ $package->id }}"
                                            @selected((int) old('package_id', $subscription?->package_id) === (int) $package->id)>
                                            {{ $package->name }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-sm font-medium mb-1">Subscription status</label>
                                    <select name="status" required class="w-full border rounded-lg p-2">
                                        @foreach(['active', 'suspended', 'cancelled'] as $status)
                                            <option value="{{ $status }}" @selected(old('status', $subscription?->status ?? 'active') === $status)>
                                                {{ ucfirst($status) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium mb-1">Billing cycle</label>
                                    <select name="billing_cycle" required class="w-full border rounded-lg p-2">
                                        <option value="monthly" @selected(old('billing_cycle', $subscription?->billing_cycle ?? 'monthly') === 'monthly')>Monthly</option>
                                        <option value="annual" @selected(old('billing_cycle', $subscription?->billing_cycle ?? 'monthly') === 'annual')>Annual</option>
                                    </select>
                                </div>
                            </div>

                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-sm font-medium mb-1">Start date</label>
                                    <input type="date" name="starts_at" required
                                           value="{{ old('starts_at', $subscription?->starts_at?->format('Y-m-d') ?? now()->format('Y-m-d')) }}"
                                           class="w-full border rounded-lg p-2">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium mb-1">Expiry date</label>
                                    <input type="date" name="expires_at"
                                           value="{{ old('expires_at', $subscription?->expires_at?->format('Y-m-d')) }}"
                                           class="w-full border rounded-lg p-2">
                                </div>
                            </div>

                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-sm font-medium mb-1">Agreed price (₹)</label>
                                    <input type="number" step="0.01" min="0" name="agreed_price"
                                           value="{{ old('agreed_price', $subscription?->agreed_price) }}"
                                           class="w-full border rounded-lg p-2">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium mb-1">Discount (₹)</label>
                                    <input type="number" step="0.01" min="0" name="discount_amount"
                                           value="{{ old('discount_amount', $subscription?->discount_amount ?? 0) }}"
                                           class="w-full border rounded-lg p-2">
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-medium mb-1">Admin notes</label>
                                <textarea name="notes" rows="2" maxlength="5000"
                                          class="w-full border rounded-lg p-2">{{ old('notes', $subscription?->notes) }}</textarea>
                            </div>

                            <button class="bg-blue-700 hover:bg-blue-800 text-white rounded-lg px-4 py-2 font-semibold">
                                Save subscription
                            </button>
                        </form>

                        {{-- SERVICE CONTROLS FORM --}}
                        <form method="POST"
                              action="{{ route('admin.organizations.service-controls', $organization) }}"
                              class="space-y-3">
                            @csrf
                            @method('PUT')

                            <h4 class="font-semibold">Independent service controls</h4>
                            <p class="text-xs text-slate-500">These switches are separate from the organization's existing active/inactive record status.</p>

                            @foreach([
                                'organization_enabled' => 'Entire organization access',
                                'ai_calling_enabled' => 'AI calling',
                                'whatsapp_automation_enabled' => 'WhatsApp automation'
                            ] as $field => $label)
                                <label class="flex items-center justify-between gap-3 border rounded-lg p-3">
                                    <span class="text-sm font-medium">{{ $label }}</span>
                                    <span class="flex items-center gap-2 text-sm">
                                        <span class="text-slate-500">OFF</span>
                                        <input type="hidden" name="{{ $field }}" value="0">
                                        <input type="checkbox" name="{{ $field }}" value="1"
                                               class="w-5 h-5"
                                               @checked((bool) ($control?->$field ?? true))>
                                        <span class="text-green-700">ON</span>
                                    </span>
                                </label>
                            @endforeach

                            <label class="flex items-center justify-between gap-3 border border-amber-300 rounded-lg p-3">
                                <span>
                                    <span class="block text-sm font-medium">Manual RM No Show recovery eligibility</span>
                                    <span class="block text-xs text-slate-500">Admin authorization only. Does not enable automatic sending.</span>
                                </span>
                                <span class="flex items-center gap-2 text-sm">
                                    <span class="text-slate-500">OFF</span>
                                    <input type="hidden" name="manual_no_show_recovery_enabled" value="0">
                                    <input type="checkbox" name="manual_no_show_recovery_enabled" value="1"
                                           class="w-5 h-5"
                                           @checked((bool) $organization->manual_no_show_recovery_enabled_at)>
                                    <span class="text-green-700">ON</span>
                                </span>
                            </label>

                            <button class="bg-slate-900 hover:bg-slate-800 text-white rounded-lg px-4 py-2 font-semibold">
                                Save service controls
                            </button>
                        </form>

                        {{-- PAYMENT FORM --}}
                        <form method="POST"
                              action="{{ route('admin.organizations.payments', $organization) }}"
                              class="space-y-3 border-t xl:border-t-0 xl:border-l pt-5 xl:pt-0 xl:pl-5">
                            @csrf

                            <h4 class="font-semibold">Record payment</h4>
                            <p class="text-xs text-slate-500">Payment records are manual. Mark a payment as paid only after verification.</p>

                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-sm font-medium mb-1">Amount (₹)</label>
                                    <input type="number" name="amount" min="0.01" step="0.01" required
                                           class="w-full border rounded-lg p-2">
                                </div>
                                <div>
                                    <label class="block text-sm font-medium mb-1">Payment method</label>
                                    <select name="payment_method" required class="w-full border rounded-lg p-2">
                                        <option value="upi">UPI</option>
                                        <option value="bank_transfer">Bank transfer</option>
                                        <option value="cash">Cash</option>
                                        <option value="other">Other</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium mb-1">Payment status</label>
                                    <select name="status" required class="w-full border rounded-lg p-2">
                                        <option value="pending">Pending</option>
                                        <option value="paid">Paid / verified</option>
                                        <option value="failed">Failed</option>
                                        <option value="refunded">Refunded</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-sm font-medium mb-1">Payment date</label>
                                    <input type="datetime-local" name="paid_at"
                                           class="w-full border rounded-lg p-2">
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-medium mb-1">Transaction reference</label>
                                <input name="reference" maxlength="255"
                                       class="w-full border rounded-lg p-2"
                                       placeholder="UPI UTR / bank reference">
                            </div>
                            <div>
                                <label class="block text-sm font-medium mb-1">Payment notes</label>
                                <textarea name="notes" rows="2" maxlength="3000"
                                          class="w-full border rounded-lg p-2"></textarea>
                            </div>

                            <button class="bg-green-700 hover:bg-green-800 text-white rounded-lg px-4 py-2 font-semibold">
                                Save payment record
                            </button>
                        </form>

                        {{-- CURRENT PAYMENT HISTORY --}}
                        <div class="border-t pt-5">
                            <h4 class="font-semibold mb-2">Recent payments</h4>
                            @php
                                $organizationPayments = $payments->where('org_id', $organization->id);
                            @endphp
                            @forelse($organizationPayments as $payment)
                                <div class="flex flex-wrap justify-between gap-2 border-b py-2 text-sm">
                                    <span>
                                        ₹{{ number_format((float) $payment->amount, 2) }}
                                        · {{ strtoupper(str_replace('_', ' ', $payment->payment_method)) }}
                                    </span>
                                    <span class="{{ $payment->status === 'paid' ? 'text-green-700' : 'text-slate-500' }}">
                                        {{ ucfirst($payment->status) }}
                                    </span>
                                </div>
                            @empty
                                <p class="text-sm text-slate-400">No payment records in recent history.</p>
                            @endforelse
                        </div>

                    </div>
                </div>
            @empty
                <div class="bg-white border rounded-xl p-6 text-slate-500">No organizations found.</div>
            @endforelse
        </div>

        <div class="mt-4">{{ $organizations->links() }}</div>
    </section>

    {{-- PLATFORM-WIDE PAYMENT HISTORY --}}
    <section class="bg-white border rounded-xl p-5">
        <h2 class="text-lg font-bold mb-3">Platform-wide payment history</h2>
        <p class="text-sm text-slate-500 mb-3">Latest 30 payment records, including records belonging to deleted organizations.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="p-3">Organization</th>
                        <th class="p-3">Package</th>
                        <th class="p-3">Amount</th>
                        <th class="p-3">Method / Reference</th>
                        <th class="p-3">Status</th>
                        <th class="p-3">Paid at</th>
                        <th class="p-3">Recorded by</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $payment)
                        <tr class="border-t">
                            <td class="p-3">{{ $payment->organization?->name ?? $payment->organization_name_snapshot ?? 'Deleted organization' }}</td>
                            <td class="p-3">{{ $payment->package?->name ?? '—' }}</td>
                            <td class="p-3">₹{{ number_format((float) $payment->amount, 2) }}</td>
                            <td class="p-3">
                                {{ strtoupper(str_replace('_', ' ', $payment->payment_method)) }}
                                @if($payment->reference)
                                    <div class="text-xs text-slate-500">{{ $payment->reference }}</div>
                                @endif
                            </td>
                            <td class="p-3">{{ ucfirst($payment->status) }}</td>
                            <td class="p-3">{{ $payment->paid_at?->format('d M Y, h:i A') ?? '—' }}</td>
                            <td class="p-3">{{ $payment->recordedBy?->name ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-4 text-slate-400">No payment records found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
            <div class="mt-3">{{ $payments->links() }}</div>
    </section>

    {{-- UPGRADE REQUESTS --}}
    <section class="bg-white border rounded-xl p-5">
        <h2 class="text-lg font-bold mb-3">Package upgrade requests</h2>
        <p class="text-sm text-slate-500 mb-3">Requests are displayed for review. Approval and package activation must follow payment verification.</p>

        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="p-3">Organization</th>
                        <th class="p-3">Requested package</th>
                        <th class="p-3">Source</th>
                        <th class="p-3">Requester</th>
                        <th class="p-3">Status</th>
                        <th class="p-3">Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($upgradeRequests as $request)
                        <tr class="border-t">
                            <td class="p-3">{{ $request->organization?->name ?? $request->organization_name_snapshot ?? '—' }}</td>
                            <td class="p-3">{{ $request->requestedPackage?->name ?? '—' }}</td>
                            <td class="p-3">{{ ucfirst($request->source) }}</td>
                            <td class="p-3">{{ $request->requestedBy?->name ?? '—' }}</td>
                            <td class="p-3">{{ ucfirst($request->status) }}</td>
                            <td class="p-3">{{ $request->created_at?->format('d M Y, h:i A') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-4 text-slate-400">No upgrade requests found.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $upgradeRequests->links() }}</div>
    </section>

    {{-- SUBSCRIPTION EVENTS --}}
    <section class="bg-white border rounded-xl p-5">
        <h2 class="text-lg font-bold mb-3">Recent subscription history</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="p-3">Organization</th>
                        <th class="p-3">Event</th>
                        <th class="p-3">Package change</th>
                        <th class="p-3">Price</th>
                        <th class="p-3">Performed by</th>
                        <th class="p-3">Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($events as $event)
                        <tr class="border-t">
                            <td class="p-3">{{ $event->organization?->name ?? $event->organization_name_snapshot ?? '—' }}</td>
                            <td class="p-3">{{ ucfirst(str_replace('_', ' ', $event->event_type)) }}</td>
                            <td class="p-3">{{ $event->fromPackage?->name ?? 'New' }} → {{ $event->toPackage?->name ?? '—' }}</td>
                            <td class="p-3">{{ $event->price_snapshot !== null ? '₹'.number_format((float) $event->price_snapshot, 2) : '—' }}</td>
                            <td class="p-3">{{ $event->actor?->name ?? '—' }}</td>
                            <td class="p-3">{{ $event->created_at?->format('d M Y, h:i A') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="p-4 text-slate-400">No subscription events recorded.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
            <div class="mt-3">{{ $events->links() }}</div>
    </section>

    {{-- PLATFORM AUDIT --}}
    <section class="bg-white border rounded-xl p-5">
        <h2 class="text-lg font-bold mb-3">Recent platform audit log</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="p-3">Organization</th>
                        <th class="p-3">Action</th>
                        <th class="p-3">Actor</th>
                        <th class="p-3">Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($auditLogs as $log)
                        <tr class="border-t">
                            <td class="p-3">{{ $log->organization?->name ?? $log->organization_name_snapshot ?? 'Platform' }}</td>
                            <td class="p-3">{{ $log->action }}</td>
                            <td class="p-3">{{ $log->actor?->name ?? 'System' }}</td>
                            <td class="p-3">{{ $log->created_at?->format('d M Y, h:i A') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-4 text-slate-400">No audit entries recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
            <div class="mt-3">{{ $auditLogs->links() }}</div>
    </section>

</div>
@endsection
