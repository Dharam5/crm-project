# Changelog

## Shared-hosting development pass 2
- Added campaign listing, creation, detail, pause and bounded launch actions.
- Added campaign-to-lead tracking and per-campaign Dograh agent override.
- Added organization-scoped call history and call detail pages.
- Added CSV lead import/export and next-follow-up date support.
- Added lead city/state and next-follow-up editing to the lead detail screen.
- Expanded Dograh event mapping and added configurable HMAC-SHA256 verification gate for production.
- Added indexed `meta_page_id` storage so Meta webhook tenant routing does not query encrypted JSON.
- Added call and campaign navigation links and updated Namecheap installation notes.

## Validation
- PHP syntax check passed for all 63 PHP files.
- ZIP archive integrity check passed.
- Composer was not installed in the build environment; dependency installation, Laravel boot, migrations against MySQL, browser tests and provider API tests remain outstanding.


## 2026-11-16 — Team management, reminders, auto-call and analytics
- Added tenant team invitations, owner-managed roles and granular member permissions.
- Added super-admin organization creation and enable/disable controls; subscription plans and billing have been removed.
- Added due follow-up email reminders and reminders dashboard.
- Added scheduled auto-call processing with mode inheritance/overrides, local calling windows, cooldown, concurrency locks, organization-configured concurrency guards.
- Added date-filtered conversion analytics and daily call reports.
- Added scheduler and cPanel deployment documentation.


## 2026-11-16 — Subscription plans removed
- Removed subscription plan screens, routes, models, pricing, trial/subscription status, seat caps and monthly call quotas.
- Super-admin organization management remains for creating organizations and enabling/disabling access.
- Team invitations are no longer capped by a plan; auto-call concurrency is controlled by organization settings.
- Added a forward migration to remove the old billing fields and subscription plan table from existing installations.
