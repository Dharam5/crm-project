# AUTOLEADS PRO – CRM one-time AI call and conversation status patch

## Scope
This patch updates the existing Laravel CRM; it is not a full application replacement.

- Adds one-time initial AI call tracking to leads.
- Historical leads are marked `not_applicable` so deployment does not dial the old database.
- New leads created after migration receive `pending` state from the database default.
- The scheduler claims each lead atomically and increments the attempt count before contacting Dograh.
- No automatic retries. If the provider request times out or returns an ambiguous error, state becomes `unknown` and requires manual reconciliation.
- Calls are limited by organization calling hours and configured concurrency.
- Leads without a phone number become `ineligible`.
- Missing Dograh credentials leave new leads pending; no attempt is counted.
- Bulk AI campaign launch is disabled to prevent additional AI calls. Manual human calls from a lead record remain available.
- AI lead status changes only when a completed initial AI call webhook contains both conversation evidence (transcript or summary) and an explicit valid `lead_status`.
- Call outcome is stored separately from the CRM lead status.
- Status history stores source, reason and conversation reference.

## Important timing limitation
The shared-hosting scheduler is configured to run once per minute. This is best-effort and cannot guarantee a hard two-minute SLA because shared-hosting cron start times and external provider response times are not fully controlled. A dedicated always-on worker or webhook-triggered dispatcher is recommended if a strict SLA is contractual.

## Deploy
1. Take a full cPanel/database backup.
2. Upload the files in this patch into the Laravel project root, preserving the folder structure. Do not overwrite `.env`.
3. From SSH, run each command separately:

```bash
cd /home/rrinwpti/crm.digilytixs.com
```

Use the same project path already confirmed in your SSH session.

```bash
php artisan migrate --force
```

```bash
php artisan optimize:clear
```

```bash
php artisan config:cache
```

4. In cPanel Cron Jobs, ensure this command runs every minute:\n\n```bash\ncd /home/rrinwpti/crm.digilytixs.com && php artisan schedule:run >> /dev/null 2>&1\n```\n\nThe existing scheduler includes `crm:auto-calls --limit=100`.
5. Configure Dograh credentials in the CRM settings after you are ready. Do not paste secrets into chat.
6. Test with a newly created test lead during configured calling hours.

## Dograh webhook contract for AI-driven status updates
The existing webhook endpoint remains:

`https://crm.digilytixs.com/api/webhooks/dograh`

For a completed initial AI call, send the provider call ID and a real transcript or summary. To update the CRM sales status, also send one of:

- `lead_status`: `qualified`, `not_qualified`, `site_visit_scheduled`, `site_visit_completed`, `booked`, or `new_lead`
- Or `data.lead_status` with the same value.

Example body (illustrative; map the actual Dograh webhook event to these fields):

```json
{
  "event": "call.completed",
  "call_id": "DOGRAH_PROVIDER_CALL_ID",
  "transcript": [{"speaker": "customer", "text": "I am interested and want to visit the site."}],
  "ai_summary": "Customer expressed interest and requested a site visit.",
  "lead_status": "site_visit_scheduled",
  "outcome": "interested"
}
```

A completed call with no transcript/summary does not change lead status. No answer, busy, failed, or unknown call outcomes never change lead status.

## One-call invariant
`ai_initial_call_count` must never exceed 1. Do not manually reset it to zero to force another AI call. Human/manual calls are recorded separately with `initiated_by=human`.

## Current implementation boundary\nThis patch wires the initial AI voice-call webhook to conversation-based status updates. WhatsApp message ingestion, AI reply handling and WhatsApp-driven status updates are not included in this first patch and must be implemented in the next integration phase.\n\n## Before production activation
Confirm that the organization has permission/consent to place the initial AI call to each lead and that configured calling hours comply with applicable rules. This patch does not make a legal determination or create consent from a lead.

## WhatsApp Business Cloud API + CRM Inbox (November 17, 2026)

This update adds the organization-scoped WhatsApp inbox foundation:
- Encrypted per-organization WhatsApp Cloud API and AI provider configuration.
- Organization-specific webhook URL: `https://crm.digilytixs.com/api/webhooks/whatsapp/{organization-slug}`.
- Meta webhook verification and `X-Hub-Signature-256` validation.
- Inbound message and delivery/read/failure status ingestion with duplicate-message protection.
- Conversation inbox, lead matching by phone, teammate assignment, internal notes, status controls and five-second message polling.
- Outbound text and approved-template sending through the official Graph API.
- Free-form messages are restricted to the 24-hour customer service window. Template messages require the customer opt-in flag to be recorded.
- Optional AI replies use an OpenAI-compatible chat-completions endpoint configured per organization. AI replies are queued and only run when enabled on a conversation and provider credentials are configured. They do not initiate voice calls.
- WhatsApp performance counters are added to Analytics.

### Deployment
1. Back up the current application files and database.
2. Upload and extract this patch ZIP in `/home/rrinwpti/crm.digilytixs.com` (the Laravel project root), preserving the directory structure.
3. Run each command separately:

```bash
cd /home/rrinwpti/crm.digilytixs.com
```

```bash
php artisan migrate --force
```

```bash
php artisan optimize:clear
```

```bash
php artisan config:cache
```

4. Confirm the existing cPanel cron runs `php artisan schedule:run` every minute. The existing `queue:work --stop-when-empty` schedule is needed for queued AI replies.
5. Open Settings → WhatsApp Business Cloud API & AI Chat. Add credentials privately when ready. Blank secret fields preserve existing saved secrets.
6. In Meta App Dashboard, configure the organization-specific webhook URL shown on the Settings page, use the same Verify Token, and subscribe to the WhatsApp Business Account `messages` webhook field.
7. Test inbound webhook delivery before enabling AI replies. Then test a user-initiated 24-hour conversation and an approved template with a test number.

### Important limitations of this first integration package
- No live Meta credentials were available, so real API calls and Meta webhook delivery have not been end-to-end tested.
- The first inbox release stores inbound media IDs and metadata; media download/preview and outbound attachment uploads are a subsequent integration task.
- Template names can be sent when approved in Meta, but automatic template catalog synchronization and template-variable builder are subsequent tasks.
- AI replies require a configured OpenAI-compatible provider endpoint/key/model and organization-approved business knowledge. Do not enable AI replies until those are configured and tested.
- Customer opt-in must be verified by the organization before setting the opt-in flag; this release does not fabricate or infer consent.
- Shared hosting queue polling runs on the existing minute scheduler and is not instant. For high-volume messaging, use a continuously running queue worker or webhook-triggered worker on suitable hosting.
