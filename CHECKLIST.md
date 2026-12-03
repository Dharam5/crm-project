# Digilytixs CRM build checklist

## Existing shared-hosting foundation
- [x] Laravel 12 project metadata and PHP 8.2+ environment template
- [x] MySQL tenant, user, lead, call, campaign, form and pipeline schema
- [x] Authentication and tenant middleware
- [x] Dashboard, leads CRUD, lead details and pipeline views
- [x] Dograh call service and webhook receiver with configurable HMAC verification
- [x] Meta lead webhook receiver and deduplication by Meta lead ID
- [x] Public lead form
- [x] Meta, Dograh and call-mode settings
- [x] Call history, call details and recording/transcript/summary display
- [x] Campaign creation, batch launch and campaign lead tracking
- [x] CSV lead import/export

## New modules in this release
- [x] Team management: owner invitations, Admin/Member roles, granular permissions, edit and remove
- [x] Super-admin organization management: create organizations and enable/disable access
- [x] Follow-up reminder dashboard and scheduled email delivery
- [x] Auto-call scheduler: Manual/Auto inheritance and user overrides
- [x] Auto-call safety guards: calling hours/timezone, cooldown and active-call concurrency
- [x] Campaign launch constrained by organization-configured concurrency
- [x] Date-filtered analytics: lead/call KPIs, win conversion, source mix, daily call activity and campaign outcomes
- [x] cPanel cron, SMTP and operations documentation

## Checks and remaining deployment work
- [x] PHP syntax check across application, migration, routes, bootstrap, config and public PHP files
- [x] composer.json parses as valid JSON
- [ ] Composer dependencies installed and Laravel boot test (Composer/vendor unavailable in build environment)
- [ ] Run migrations against the actual Namecheap MySQL database
- [ ] SMTP invitation and reminder delivery test
- [ ] Dograh API payload and webhook signature convention verified against the user's Dograh account documentation
- [ ] Test auto-calling with test organization and test phone numbers before enabling Auto
- [ ] Browser acceptance, security review, backup/restore and load testing before production

## Deployment
Follow `INSTALLATION.md`. Keep application source and `.env` outside `public_html`; expose only the contents of `public/`.

## Important
This is an actively extended implementation, not a security-audited production SaaS. Provider integration, tenant isolation, permissions, webhook signatures, backup/restore and real-device/browser behavior must be tested before real customer data or outbound calling. This shared-hosting edition uses MySQL and explicit `org_id` scoping rather than PostgreSQL RLS, and Laravel's database queue/cache rather than Redis/BullMQ.

## License
Apache-2.0. See `LICENSE`.
