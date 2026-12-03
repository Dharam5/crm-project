<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Digilytixs CRM — AUTOLEADS PRO Scheduler (Phase 3)
|--------------------------------------------------------------------------
| Namecheap cPanel cron entry (every minute):
|   * * * * * /usr/local/bin/php /home/rrinwpti/crm.digilytixs.com/artisan schedule:run >> /dev/null 2>&1
*/

// 1. AI initial call dispatch (every minute; one attempt per eligible lead)
Schedule::command('crm:auto-calls --limit=20')
    ->everyMinute()
    ->withoutOverlapping(20)
    ->runInBackground();

// 2. Auto-score new leads (every 15 minutes)
Schedule::command('crm:score-leads --limit=50')
    ->everyFifteenMinutes()
    ->withoutOverlapping(14)
    ->runInBackground();

// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION: // 3. WhatsApp journey step executions (every 5 minutes)
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION: Schedule::command('crm:whatsapp-journeys --limit=30')
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION:     ->everyFiveMinutes()
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION:     ->withoutOverlapping(4)
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION:     ->runInBackground();

// 4. Meta CAPI event sender (every 5 minutes)
Schedule::command('crm:capi-send --limit=20')
    ->everyFiveMinutes()
    ->withoutOverlapping(4)
    ->runInBackground();

// APPOINTMENT REMINDERS: intentionally paused; 5-minute processing window; no automatic no-show detection.
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION: Schedule::command('crm:appointment-automation')
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION:     ->everyFifteenMinutes()
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION:     ->withoutOverlapping(14)
// TEMPORARILY PAUSED FOR SAFE WHATSAPP AUTOMATION IMPLEMENTATION:     ->runInBackground();

// 6. Day-21 / Day-45 re-engagement (daily at 10:00 IST)
Schedule::command('crm:reengagement --limit=50')
    ->dailyAt('10:00')
    ->withoutOverlapping(55)
    ->runInBackground();

// 7. Follow-up reminders (every 15 minutes)
Schedule::command('crm:send-reminders')
    ->everyFifteenMinutes()
    ->withoutOverlapping(14)
    ->runInBackground();

// 8. Prune failed jobs older than 30 days (nightly)
Schedule::command('queue:prune-failed --hours=720')
    ->dailyAt('02:30')
    ->runInBackground();
