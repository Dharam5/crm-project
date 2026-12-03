<?php

namespace App\Console\Commands;

use App\Services\MetaCapiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class ProcessMetaCapi extends Command
{
    protected $signature   = 'crm:capi-send {--limit=20}';
    protected $description = 'Send pending Meta CAPI conversion events (runs every 5 minutes)';

    public function handle(MetaCapiService $capi): int
    {
        if (!Schema::hasTable('meta_capi_events')) {
            $this->warn('meta_capi_events table missing. Run php artisan migrate.');
            return self::SUCCESS;
        }

        $lock = Cache::lock('crm:capi-send', 280);
        if (!$lock->get()) {
            $this->info('Another CAPI process is running. Skipping.');
            return self::SUCCESS;
        }

        try {
            $limit   = max(1, min(100, (int) $this->option('limit')));
            $results = $capi->processPending($limit);
            $this->info("CAPI — sent:{$results['sent']} failed:{$results['failed']} unknown:{$results['unknown']} skipped:{$results['skipped']}");
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
