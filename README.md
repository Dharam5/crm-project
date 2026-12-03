# Digilytixs CRM

Shared-hosting friendly CRM built on Laravel 12 + MySQL for Namecheap cPanel.

## Included
- Tenant organizations and user roles (owner/admin/member plus platform super-admin flag)
- Dashboard KPIs and recent lead list
- Lead CRUD, search, filters, lead score and follow-up fields
- Sales pipeline board
- Manual call initiation through Dograh API service
- Organization/user call-mode preferences
- Meta Lead Ads webhook receiver and lead deduplication
- Dograh call event webhook receiver
- Public lead capture forms and submissions
- Dograh and Meta integration settings
- cPanel cron/database queue setup guide

## Stack
PHP 8.2+, Laravel 12, MySQL 8, Blade, Tailwind CDN, Alpine.js, database queue, cPanel Cron.

## Quick start (local)
1. `composer install`
2. `cp .env.example .env && php artisan key:generate`
3. Configure MySQL, then `php artisan migrate --seed` and `php artisan serve`.

Default demo user: `owner@demo.local` / `ChangeMe-Immediately-123!`. Super-admin credentials come from `CRM_SUPER_ADMIN_EMAIL` and `CRM_SUPER_ADMIN_PASSWORD`. Change both immediately.

## Deployment
Follow [INSTALLATION.md](INSTALLATION.md). Keep application source and `.env` outside `public_html`; expose only the contents of `public/`.

## Important
This is an actively extended implementation, not a security-audited production SaaS. The Dograh request shape must be verified with the API version on your account. Tenant data scoping, webhook signature verification, permissions, rate limits, backups and restore procedures must be tested before handling real customer data. PostgreSQL RLS from the original specification is replaced by explicit `org_id` scoping because this edition uses MySQL.

## License
Apache-2.0. See [LICENSE](LICENSE).


## Extended modules (shared-hosting build)
- Campaign creation, filtered batch launch (25 leads per request), pause and campaign call outcomes.
- Call history and call detail pages with recording, transcript, AI summary and gathered context.
- CSV lead import/export. CSV import accepts name, email, phone, location_city, location_state, source, stage, score and next_follow_up_at columns.
- Campaign and call pages are tenant-filtered by organization.

## Important operational note
Campaign launch is intentionally request-batched for shared hosting; it does not keep a long-running worker alive. Configure a cron task for scheduled queue processing if you later enable queued jobs. Dograh API request and webhook field names must be confirmed against your Dograh workspace before production use.


## Team management, reminders and auto-calling (November 2026)

- **Team:** Organization owners can invite members, assign Admin/Member roles, grant granular permissions, edit access and remove users. Admins can view the team; only owners can invite or change access. Invitation email requires working SMTP settings.
- **Super-admin:** `/admin/organizations` creates organizations and enables or disables access. There is no billing, subscription tier, seat cap or monthly call quota.
- **Follow-up reminders:** Set a next follow-up date on a lead or use `/reminders`. A scheduled task emails the assigned user, or an organization owner/admin when unassigned. Configure `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` (or `MAIL_ENCRYPTION`) and `MAIL_FROM_ADDRESS`.
- **Auto-call engine:** Runs from Laravel Scheduler every minute. It checks organization/user Auto-vs-Manual mode, active organization, local calling hours/timezone, per-lead cooldown and configured concurrency before calling Dograh. Manual mode does not auto-dial; explicit manual calls remain user-triggered. Campaign launch is capped by the organization-configured concurrency and the shared-hosting batch ceiling.
- **Analytics:** `/analytics` provides date-filtered lead/call KPIs, lead-to-won and call connection rates, pipeline stages, source mix and daily call activity.

### Required cPanel cron

Set this cron entry to run every minute (replace the path with your actual cPanel home path):

```cron
* * * * * /usr/local/bin/php /home/CPANEL_USER/path/to/digilytixs-crm/artisan schedule:run >> /dev/null 2>&1
```

The scheduler runs automatic call checks each minute, follow-up reminder email checks every five minutes and the database queue worker. Configure the Dograh calling timezone and permitted start/end times in **Settings → Dograh**. For safe testing, leave organization call mode on **Manual** until credentials, webhook signature, calling hours and concurrency have been verified.


