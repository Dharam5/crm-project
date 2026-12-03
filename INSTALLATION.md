# Digilytixs CRM — Namecheap Shared Hosting Installation

## Requirements
- Namecheap cPanel hosting with PHP 8.2+ (PHP 8.3 recommended), MySQL 8, HTTPS and Composer 2.
- PHP extensions: Ctype, cURL, DOM, Fileinfo, Mbstring, OpenSSL, PDO, PDO MySQL, Tokenizer, XML, Filter, Hash, Session.
- The package is a Laravel 12 application. Install dependencies on a machine with Composer if Composer is unavailable in cPanel.

## 1. Create database
In cPanel → MySQL Databases, create a database and database user, assign ALL PRIVILEGES, and note the full cPanel-prefixed names.

## 2. Upload application safely
Recommended: upload the project folder outside `public_html`, for example `/home/CPANELUSER/digilytixs-crm`. Upload the contents of the `public` directory into `public_html`. Edit `public_html/index.php` so its autoload and bootstrap paths point to `../digilytixs-crm/vendor/autoload.php` and `../digilytixs-crm/bootstrap/app.php` (adjust the relative path if your folder differs). Copy `public/.htaccess` to `public_html/.htaccess`.

Do NOT place `.env`, `vendor`, `storage`, or application source folders inside the web document root.

## 3. Install dependencies
Run `composer install --no-dev --optimize-autoloader` in the project root using cPanel Terminal/SSH, or upload a `vendor` directory generated locally with the same PHP platform requirements. Do not use `composer update` on production.

## 4. Configure environment
Copy `.env.example` to `.env`; set APP_ENV=production, APP_DEBUG=false, APP_URL, DB_DATABASE, DB_USERNAME and DB_PASSWORD. Set a strong CRM_SUPER_ADMIN_PASSWORD. Set APP_KEY by running `php artisan key:generate` once. Keep `.env` outside public_html.

## 5. Permissions
Make `storage` and `bootstrap/cache` writable by the PHP process (normally directories 775; follow your host's ownership guidance). Never use 777.

## 6. Migrate and seed
From project root run:
```
php artisan migrate --force
php artisan db:seed --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
```
The seeder creates the configured super-admin plus a demo tenant. Change the initial passwords immediately and delete demo records if not needed.

## 7. Cron
In cPanel → Cron Jobs, add:
```
* * * * * /usr/local/bin/php /home/CPANELUSER/digilytixs-crm/artisan schedule:run >/dev/null 2>&1
```
Use the PHP binary and absolute paths shown by your host. Queue work is configured to use the database driver. The current schedule drains database-queued jobs for up to 50 seconds per minute; keep jobs bounded and monitor `storage/logs/laravel.log`. Campaign launch is request-batched (maximum 25 leads per click) to avoid long-running shared-hosting requests.

## 8. Meta webhook
Callback URL: `https://YOURDOMAIN/api/webhooks/meta`. Configure the verify token from `META_WEBHOOK_VERIFY_TOKEN`, subscribe to leadgen, and set the app secret. Save each tenant's Page ID and Page access token under Settings → Meta. The Page ID is indexed separately for webhook routing; the access token remains encrypted in the organization settings. Test using a dedicated test page before production.

## 9. Dograh
Set the Dograh API key, API base URL and default agent ID in Settings. The call endpoint in `DograhService` uses `POST {base_url}/calls`; confirm the exact endpoint and payload against the API version enabled in your Dograh account before enabling calling. Configure the callback URL `https://YOURDOMAIN/api/webhooks/dograh` in Dograh and save the matching signing secret in Settings → Dograh. The current receiver expects an HMAC-SHA256 signature in `X-Dograh-Signature` or `X-Webhook-Signature`; confirm the provider uses this exact header and raw-body signing convention before enabling production callbacks.

## Security / production checklist
- Enforce HTTPS; keep APP_DEBUG=false.
- Use unique strong secrets and rotate any credentials exposed during development.
- Restrict cPanel backups and protect database exports.
- Verify webhook signatures against provider documentation. The Meta webhook validates X-Hub-Signature-256 when META_APP_SECRET is configured; Dograh webhook signature validation must be completed to match the exact Dograh signing scheme before public production use.
- Tenant scoping is applied in application controllers; MySQL does not support PostgreSQL-style row-level security. Review every new query and background job for org_id scoping.
- The current build includes core CRM, lead CRUD, pipeline view, public forms, settings, Meta and Dograh webhook receivers, call-mode preferences, Dograh call initiation, CSV import/export, campaign creation and bounded batch launch, campaign lead tracking, call history/detail pages, recording playback, transcript and AI summary display, and lead follow-up dates. OAuth-based Meta connection, true live transcript streaming, and scheduled campaign orchestration remain extension work. Verify provider webhook signatures and payload schemas against the exact Dograh API version before production.

## Troubleshooting
- 500 error: inspect `storage/logs/laravel.log`; verify APP_KEY, PHP version and permissions.
- Database connection: check the cPanel-prefixed DB name/user and host (often `localhost`).
- Blank CSS: the UI currently uses Tailwind CDN for a no-build shared-hosting setup; replace with compiled assets for stricter CSP/offline production.
- Scheduler: run `php artisan schedule:list` and verify cron path and PHP binary.


## Enable scheduled features

1. Run the new migration after uploading the updated release: `php artisan migrate --force`.
2. Add the one-minute cPanel cron entry shown in README.md.
3. Configure SMTP in `.env` (`MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME=tls`, `MAIL_FROM_ADDRESS`) if team invitations and follow-up reminder emails should be delivered. The sample defaults to the log mailer and will not send email.
4. Configure Dograh API key, agent, caller ID, webhook signing secret, calling hours, timezone (for India use `Asia/Kolkata`), cooldown and max concurrency.
5. Keep call mode on Manual until you have tested a lead end-to-end. Then enable Auto for the organization or selected users.

Auto-call runs on the scheduler, not on a continuously running Redis/BullMQ worker. The current shared-hosting engine starts up to five eligible calls per scheduler pass, while enforcing the organization-configured concurrency.
