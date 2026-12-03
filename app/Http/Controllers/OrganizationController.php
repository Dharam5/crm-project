<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OrganizationController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()->is_super_admin, 403);

        return view('admin.organizations', [
            'organizations' => Organization::withCount('users')
                ->latest()
                ->paginate(25),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->is_super_admin, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'owner_name' => ['required', 'string', 'max:160'],
            'owner_email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        DB::transaction(function () use ($data) {
            $organization = Organization::create([
                'name' => $data['name'],
                'slug' => Str::slug($data['name']) . '-' . Str::lower(Str::random(8)),
                'call_mode' => 'manual',
                'is_active' => true,
            ]);

            $organization->users()->create([
                'name' => $data['owner_name'],
                'email' => strtolower(trim($data['owner_email'])),
                'password' => $data['owner_password'],
                'role' => 'owner',
                'is_super_admin' => false,
            ]);
        });

        return back()->with(
            'success',
            'Organization and owner account created successfully. Share the standard login URL with the owner.'
        );
    }

    public function update(Request $request, Organization $organization)
    {
        abort_unless($request->user()->is_super_admin, 403);

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $organization->update($data);

        return back()->with('success', 'Organization status updated.');
    }

    public function destroy(Request $request, Organization $organization)
    {
        abort_unless($request->user()->is_super_admin, 403);

        $data = $request->validate([
            'confirmation_name' => ['required', 'string', 'max:160'],
        ]);

        if (!hash_equals($organization->name, $data['confirmation_name'])) {
            return back()->withErrors([
                'confirmation_name' => 'The organization name confirmation does not match.',
            ]);
        }

        if ($organization->is_active) {
            return back()->withErrors([
                'delete_organization' => 'Deactivate this organization before permanently deleting it.',
            ]);
        }

        $orgId = (int) $organization->id;
        $userQuery = User::where('org_id', $orgId);

        if ((clone $userQuery)->where('is_super_admin', true)->exists()) {
            abort(403, 'An organization containing a Super Admin account cannot be deleted.');
        }

        $userIds = (clone $userQuery)->pluck('id')->all();
        $emails = (clone $userQuery)->pluck('email')->all();
        $profilePhotos = (clone $userQuery)->whereNotNull('profile_photo_path')
            ->pluck('profile_photo_path')->all();

        $journeyIds = DB::table('automation_journeys')
            ->where('org_id', $orgId)->pluck('id')->all();
        $campaignIds = DB::table('campaigns')
            ->where('org_id', $orgId)->pluck('id')->all();
        $leadIds = DB::table('leads')
            ->where('org_id', $orgId)->pluck('id')->all();
        $mediaPaths = [];

        if (Schema::hasTable('automation_journey_steps') && $journeyIds) {
            $mediaPaths = DB::table('automation_journey_steps')
                ->whereIn('journey_id', $journeyIds)
                ->whereNotNull('media_path')
                ->pluck('media_path')->all();
        }

        foreach ($mediaPaths as $path) {
            if (!is_string($path) ||
                !str_starts_with($path, "whatsapp-journeys/org_{$orgId}/") ||
                str_contains($path, '..') ||
                str_contains($path, '\\')) {
                abort(409, 'A journey media path failed the tenant ownership check. Deletion was stopped.');
            }
        }

        $organizationName = $organization->name;

        DB::transaction(function () use (
            $orgId, $organizationName, $userIds, $emails, $journeyIds, $campaignIds, $leadIds
        ) {
            foreach ([
                'subscription_payments',
                'organization_subscription_events',
                'package_upgrade_requests',
                'platform_audit_logs',
            ] as $historyTable) {
                if (Schema::hasTable($historyTable) &&
                    Schema::hasColumn($historyTable, 'organization_name_snapshot') &&
                    Schema::hasColumn($historyTable, 'org_id')) {
                    DB::table($historyTable)
                        ->where('org_id', $orgId)
                        ->whereNull('organization_name_snapshot')
                        ->update(['organization_name_snapshot' => $organizationName]);
                }
            }

            if ($userIds && Schema::hasTable('sessions')) {
                DB::table('sessions')->whereIn('user_id', $userIds)->delete();
            }

            if ($emails && Schema::hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
            }

            if ($emails && Schema::hasTable('login_attempts')) {
                DB::table('login_attempts')->whereIn('email', $emails)->delete();
            }

            if (Schema::hasTable('campaign_leads')) {
                DB::table('campaign_leads')
                    ->whereIn('campaign_id', $campaignIds)
                    ->orWhereIn('lead_id', $leadIds)
                    ->delete();
            }

            $orderedTables = [
                'automation_step_executions',
                'no_show_recoveries',
                'whatsapp_internal_notes',
                'whatsapp_messages',
                'whatsapp_message_templates',
                'whatsapp_conversations',
                'form_submissions',
                'automation_enrollments',
                'appointments',
                'follow_up_reminders',
                'lead_status_histories',
                'lead_score_signals',
                'meta_capi_events',
                'email_notification_log',
                'agent_activity_logs',
                'agent_configs',
                'ai_reports',
                'reengagement_executions',
                'referrals',
                'campaigns',
                'forms',
                'automation_journeys',
                'reengagement_campaigns',
                'referral_programs',
                'whatsapp_consents',
                'whatsapp_pending_statuses',
                'pipeline_stages',
                'calls',
                'leads',
                'users',
            ];

            foreach ($orderedTables as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'org_id')) {
                    DB::table($table)->where('org_id', $orgId)->delete();
                }

                if ($table === 'automation_step_executions' &&
                    $journeyIds && Schema::hasTable('automation_journey_steps')) {
                    DB::table('automation_journey_steps')
                        ->whereIn('journey_id', $journeyIds)->delete();
                }
            }

            DB::table('organizations')->where('id', $orgId)->delete();
        });

        foreach ($mediaPaths as $path) {
            Storage::disk('local')->delete($path);
        }

        foreach ($profilePhotos as $path) {
            if (is_string($path) &&
                str_starts_with($path, 'profile-photos/') &&
                !str_contains($path, '..') && !str_contains($path, '\\')) {
                Storage::disk('public')->delete($path);
            }
        }

        return redirect()->route('admin.organizations')
            ->with('success', 'Organization and its tenant data were permanently deleted.');
    }

}
