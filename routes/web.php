<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\{
    AuthController, DashboardController, LeadController,
    CallModeController, SettingsController, PipelineController,
    PublicFormController, OrganizationController, CampaignController,
    CallController, LeadCsvController, TeamController, AnalyticsController,
    ReminderController, MetaOAuthController, WhatsappController,
    ReferralLandingController
};
use App\Http\Controllers\PasswordResetController;

// ── Public routes ─────────────────────────────────────────────────────
Route::get('/login',  [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout',[AuthController::class, 'logout'])->middleware('auth')->name('logout');


// Password reset routes (public; protected by request throttling and Laravel's password broker).
Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm'])
    ->name('password.request');

Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])
    ->middleware('throttle:5,1')
    ->name('password.email');

Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])
    ->name('password.reset');

Route::post('/reset-password', [PasswordResetController::class, 'reset'])
    ->middleware('throttle:5,1')
    ->name('password.update');

// Public lead forms
Route::get('/f/{slug}',  [PublicFormController::class, 'show'])->name('forms.public');
Route::post('/f/{slug}', [PublicFormController::class, 'submit'])->middleware('throttle:10,1');

// Referral landing pages (public)
Route::get('/r/{code}',        [ReferralLandingController::class, 'show'])->name('referral.landing');
Route::post('/r/{code}',       [ReferralLandingController::class, 'submit'])->name('referral.submit')->middleware('throttle:5,1');
Route::get('/r/{code}/thanks', [ReferralLandingController::class, 'thanks'])->name('referral.thanks');

// Personal account routes: authenticated users, including Super Admin.
// Deliberately outside tenant middleware.
Route::middleware('auth')->group(function () {
    Route::get('/profile', [\App\Http\Controllers\ProfileController::class, 'index'])->name('profile.edit');
    Route::patch('/profile', [\App\Http\Controllers\ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [\App\Http\Controllers\ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::post('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'updatePhoto'])->name('profile.photo.update');
    Route::delete('/profile/photo', [\App\Http\Controllers\ProfileController::class, 'deletePhoto'])->name('profile.photo.delete');
});

// ── Authenticated routes ──────────────────────────────────────────────
// Authenticated landing page: platform administrators and tenant users have separate homes.
Route::middleware('auth')->get('/', function (\Illuminate\Http\Request $request) {
    return $request->user()->is_super_admin
        ? redirect()->route('admin.dashboard')
        : redirect()->route('dashboard');
});
Route::middleware(['auth', 'tenant'])->group(function () {

    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/reengagement-tasks/{id}/complete', [App\Http\Controllers\ReengagementTaskController::class, 'complete'])->whereNumber('id')->name('reengagement-tasks.complete');

    // WhatsApp
    Route::get('/whatsapp',                 [WhatsappController::class, 'index'])->middleware('permission:whatsapp.view')->name('whatsapp.index');
    Route::get('/whatsapp/{id}/messages',   [WhatsappController::class, 'messages'])->middleware('permission:whatsapp.view')->name('whatsapp.messages');
    Route::post('/whatsapp/send',           [WhatsappController::class, 'send'])->middleware('permission:whatsapp.send')->name('whatsapp.send');
    Route::post('/whatsapp/template',       [WhatsappController::class, 'sendTemplate'])->middleware('permission:whatsapp.send')->name('whatsapp.template');
    Route::patch('/whatsapp/{id}/assign',   [WhatsappController::class, 'assign'])->middleware('permission:whatsapp.manage')->name('whatsapp.assign');
    Route::post('/whatsapp/{id}/notes',     [WhatsappController::class, 'note'])->middleware('permission:whatsapp.manage')->name('whatsapp.note');
    Route::patch('/whatsapp/{id}',          [WhatsappController::class, 'updateConversation'])->middleware('permission:whatsapp.manage')->name('whatsapp.update');
    Route::post('/whatsapp/{id}/consent', [WhatsappController::class, 'recordConsent'])->middleware('permission:whatsapp.manage')->name('whatsapp.consent.record');
    Route::post('/whatsapp/{id}/consent/revoke', [WhatsappController::class, 'revokeConsent'])->middleware('permission:whatsapp.manage')->name('whatsapp.consent.revoke');
    Route::post('/settings/whatsapp',       [WhatsappController::class, 'configure'])->name('settings.whatsapp');

    // Analytics
    Route::get('/analytics', [AnalyticsController::class, 'index'])->middleware('permission:analytics.view')->name('analytics');

    // ── WhatsApp nurture journey manager ──────────────────────────────
    Route::middleware('role:owner,admin')->prefix('/centers')->name('centers.')->group(function () {
        $journeys = App\Http\Controllers\WhatsappJourneyController::class;
        Route::get('/whatsapp-journeys', [$journeys, 'index'])->name('whatsapp-journeys');
        Route::post('/whatsapp-journeys/templates/sync', [$journeys, 'syncTemplates'])->name('whatsapp-journeys.templates.sync');
        Route::post('/whatsapp-journeys', [$journeys, 'save'])->name('whatsapp-journeys.save');
        Route::put('/whatsapp-journeys/{id}', [$journeys, 'save'])->whereNumber('id')->name('whatsapp-journeys.update');
        Route::post('/whatsapp-journeys/{id}/activate', [$journeys, 'activate'])->whereNumber('id')->name('whatsapp-journeys.activate');
        Route::post('/whatsapp-journeys/{id}/pause', [$journeys, 'pause'])->whereNumber('id')->name('whatsapp-journeys.pause');
        Route::post('/whatsapp-journeys/{id}/enroll', [$journeys, 'enroll'])->whereNumber('id')->name('whatsapp-journeys.enroll');
    });

    // ── AUTOLEADS PRO Centers ─────────────────────────────────────────
    Route::prefix('/centers')->name('centers.')->middleware('role:owner,admin')->group(function () {
        $c = App\Http\Controllers\ProCentersController::class;

        $festive = App\Http\Controllers\FestiveWhatsappCampaignController::class;
        Route::get('/festive', [$festive, 'index'])->name('festive.index');
        Route::post('/festive', [$festive, 'save'])->name('festive.save');
        Route::post('/festive/{id}/preview', [$festive, 'preview'])
            ->whereNumber('id')
            ->name('festive.preview');
        Route::post('/festive/{id}/launch', [$festive, 'launch'])
            ->whereNumber('id')
            ->name('festive.launch');
        Route::post('/festive/{id}/continue', [$festive, 'continueCampaign'])
            ->whereNumber('id')
            ->name('festive.continue');
        Route::post('/festive/{id}/pause', [$festive, 'pause'])
            ->whereNumber('id')
            ->name('festive.pause');
        Route::post('/festive/{id}/reconcile-stale', [$festive, 'reconcileStale'])
            ->whereNumber('id')
            ->name('festive.reconcile-stale');

        Route::get('/{center?}', [$c, 'index'])
            ->where('center', 'overview|whatsapp|festive|appointments|capi|reengagement|referrals|reports|agents')
            ->name('index');

        // Appointments
        Route::post('/appointments',          [$c, 'appointment'])->name('appointment');
        Route::patch('/appointments/{id}',    [$c, 'appointmentStatus'])->name('appointment.status');

        // CAPI
        Route::post('/capi/{id}/retry',       [$c, 'capiRetry'])->name('capi.retry');

        // Re-engagement
        Route::post('/reengagement/campaigns', [$c, 'reengagementCampaign'])->name('reengagement.campaign');

        // Referrals
        Route::post('/referrals/programs',    [$c, 'referralProgram'])->name('referral.program');
        Route::post('/referrals/links',       [$c, 'referralLink'])->name('referral.link');

        // Reports
        Route::post('/reports/generate',      [$c, 'report'])->name('report.generate');
        Route::post('/reports/{id}/email',    [$c, 'reportEmail'])->name('report.email');

        // Agents
        Route::post('/agents',                [$c, 'agent'])->name('agent');
    });

    // Reminders
    Route::get('/reminders',                  [ReminderController::class, 'index'])->middleware('permission:reminders.view')->name('reminders');
    Route::post('/leads/{lead}/reminder',     [ReminderController::class, 'store'])->middleware('permission:reminders.manage')->name('leads.reminder');

    // Team
    Route::get('/team',                       [TeamController::class, 'index'])->middleware('role:owner,admin')->name('team.index');
    Route::post('/team',                      [TeamController::class, 'store'])->middleware('role:owner')->name('team.store');
    Route::patch('/team/{member}',            [TeamController::class, 'update'])->middleware('role:owner')->name('team.update');
    Route::delete('/team/{member}',           [TeamController::class, 'destroy'])->middleware('role:owner')->name('team.destroy');

    // Lead-profile appointment booking (available to leads.edit users)
    Route::post('/leads/{lead}/appointments', [\App\Http\Controllers\LeadAppointmentController::class, 'store'])
        ->middleware('permission:leads.edit')->name('leads.appointments.store');
    Route::patch('/leads/{lead}/appointments/{appointment}', [\App\Http\Controllers\LeadAppointmentController::class, 'updateStatus'])
        ->whereNumber('appointment')->middleware('permission:leads.edit')->name('leads.appointments.status');

    // Leads
    Route::post('/leads/import',              [LeadCsvController::class, 'import'])->middleware('permission:leads.create')->name('leads.import');
    Route::get('/leads-export',               [LeadCsvController::class, 'export'])->middleware('permission:leads.view')->name('leads.export');
    Route::get('/leads',                      [LeadController::class, 'index'])->middleware('permission:leads.view')->name('leads.index');
    Route::get('/leads/create',               [LeadController::class, 'create'])->middleware('permission:leads.create')->name('leads.create');
    Route::post('/leads',                     [LeadController::class, 'store'])->middleware('permission:leads.create')->name('leads.store');
    Route::get('/leads/{lead}',               [LeadController::class, 'show'])->middleware('permission:leads.view')->name('leads.show');
    Route::put('/leads/{lead}',               [LeadController::class, 'update'])->middleware('permission:leads.edit')->name('leads.update');
    Route::patch('/leads/{lead}/status',      [LeadController::class, 'updateStatus'])->middleware('permission:leads.edit')->name('leads.status');
    Route::delete('/leads/{lead}',            [LeadController::class, 'destroy'])->middleware('permission:leads.delete')->name('leads.destroy');
    Route::post('/leads/{lead}/call',         [LeadController::class, 'call'])->middleware('permission:calls.initiate')->name('leads.call');
    Route::post('/leads/{lead}/phone-consent/revoke', [\App\Http\Controllers\PhoneCallComplianceController::class, 'revokeConsent'])->middleware('permission:leads.edit')->name('leads.phone-consent.revoke');
    Route::post('/leads/{lead}/phone-suppression', [\App\Http\Controllers\PhoneCallComplianceController::class, 'addSuppression'])->middleware('permission:leads.edit')->name('leads.phone-suppression.store');
    Route::patch('/leads/{lead}/phone-suppressions/{suppression}/release', [\App\Http\Controllers\PhoneCallComplianceController::class, 'releaseSuppression'])
        ->whereNumber('lead')->whereNumber('suppression')
        ->middleware('role:owner,admin')->name('phone-suppressions.release');

    // Pipeline
    Route::get('/pipeline',                   [PipelineController::class, 'index'])->middleware('permission:pipeline.view')->name('pipeline');
    Route::patch('/pipeline/{lead}',          [PipelineController::class, 'move'])->middleware('permission:leads.edit')->name('pipeline.move');

    // Calls
    Route::get('/calls',                      [CallController::class, 'index'])->middleware('permission:calls.view')->name('calls.index');
    Route::get('/calls/{call}',               [CallController::class, 'show'])->middleware('permission:calls.view')->name('calls.show');

    // Campaigns
    Route::resource('campaigns', CampaignController::class)->only(['index', 'create', 'store', 'show'])->middleware('permission:campaigns.manage');
    Route::post('/campaigns/{campaign}/launch', [CampaignController::class, 'launch'])->middleware('permission:campaigns.manage')->name('campaigns.launch');
    Route::post('/campaigns/{campaign}/pause',  [CampaignController::class, 'pause'])->middleware('permission:campaigns.manage')->name('campaigns.pause');

    // Call mode
    Route::get('/call-mode',           [CallModeController::class, 'show'])->name('call-mode');
    Route::patch('/call-mode/org',     [CallModeController::class, 'updateOrg'])->name('call-mode.org');
    Route::patch('/call-mode/user',    [CallModeController::class, 'updateUser'])->name('call-mode.user');

    // Settings
    Route::get('/settings',              [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings/dograh',      [SettingsController::class, 'updateDograh'])->name('settings.dograh');
    Route::post('/settings/missed-visit-whatsapp', [SettingsController::class, 'updateMissedVisitWhatsapp'])
        ->name('settings.missed-visit-whatsapp');
    Route::post('/settings/appointment-reminder-whatsapp', [SettingsController::class, 'updateAppointmentReminderWhatsapp'])
        ->name('settings.appointment-reminder-whatsapp');
    Route::post('/settings/gemini',      [SettingsController::class, 'updateGemini'])->name('settings.gemini');

    // Meta OAuth
    Route::post('/integrations/meta/sync', [\App\Http\Controllers\MetaLeadSyncController::class, 'sync'])->middleware('throttle:3,1')->name('meta.sync');
Route::get('/integrations/meta/connect',   [MetaOAuthController::class, 'redirectToMeta'])->name('meta.connect');
    Route::get('/integrations/meta/callback',  [MetaOAuthController::class, 'callback'])->name('meta.callback');
    Route::post('/integrations/meta/page',     [MetaOAuthController::class, 'selectPage'])->name('meta.page');
    Route::post('/integrations/meta/form',     [MetaOAuthController::class, 'selectForm'])->name('meta.form');
    Route::delete('/integrations/meta',        [MetaOAuthController::class, 'disconnect'])->name('meta.disconnect');

});

// Global Platform Admin routes (separate from tenant CRM routes)
Route::middleware(['auth', 'superadmin'])->group(function () {
    Route::get('/admin', function () {
        return redirect()->route('admin.analytics');
    })->name('admin.dashboard');

    Route::get('/admin/analytics', [\App\Http\Controllers\PlatformAnalyticsController::class, 'index'])
        ->name('admin.analytics');

    Route::get('/admin/integrations', [\App\Http\Controllers\IntegrationReadinessController::class, 'index'])
        ->name('admin.integrations');

    Route::get('/admin/no-show-recoveries', [\App\Http\Controllers\ManualNoShowRecoveryReviewController::class, 'index'])
        ->name('admin.no-show-recoveries');

    Route::get('/admin/organizations', [\App\Http\Controllers\OrganizationController::class, 'index'])
        ->name('admin.organizations');

    Route::post('/admin/organizations', [\App\Http\Controllers\OrganizationController::class, 'store'])
        ->name('admin.organizations.store');

    Route::patch('/admin/organizations/{organization}', [\App\Http\Controllers\OrganizationController::class, 'update'])
        ->name('admin.organizations.update');

    Route::delete('/admin/organizations/{organization}', [\App\Http\Controllers\OrganizationController::class, 'destroy'])
        ->name('admin.organizations.destroy');

    Route::get('/admin/packages', [\App\Http\Controllers\PackageManagementController::class, 'index'])
        ->name('admin.packages');

    Route::patch('/admin/packages/{package}', [\App\Http\Controllers\PackageManagementController::class, 'updatePackage'])
        ->name('admin.packages.update');

    Route::put('/admin/organizations/{organization}/subscription', [\App\Http\Controllers\PackageManagementController::class, 'saveSubscription'])
        ->name('admin.organizations.subscription');

    Route::post('/admin/organizations/{organization}/payments', [\App\Http\Controllers\PackageManagementController::class, 'recordPayment'])
        ->name('admin.organizations.payments');

    Route::put('/admin/organizations/{organization}/service-controls', [\App\Http\Controllers\PackageManagementController::class, 'updateServiceControls'])
        ->name('admin.organizations.service-controls');
});
