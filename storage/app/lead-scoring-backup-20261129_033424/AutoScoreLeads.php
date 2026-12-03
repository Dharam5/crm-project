<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\Organization;
use App\Services\GeminiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AutoScoreLeads extends Command
{
    protected $signature   = 'crm:score-leads {--limit=50}';
    protected $description = 'Auto-calculate 7-signal scores for leads that have score = 0 and were created recently';

    public function handle(GeminiService $gemini): int
    {
        if (!Schema::hasTable('lead_score_signals')) {
            $this->warn('lead_score_signals table missing. Run php artisan migrate.');
            return self::SUCCESS;
        }

        $limit   = max(1, min(200, (int) $this->option('limit')));
        $scored  = 0;

        // Score leads created in last 24 hrs that still have score = 0
        $leads = Lead::where('score', 0)
            ->where('created_at', '>=', now()->subDay())
            ->whereNotExists(function ($q) {
                $q->from('lead_score_signals')
                  ->whereColumn('lead_id', 'leads.id');
            })
            ->limit($limit)
            ->get();

        foreach ($leads as $lead) {
            try {
                $org = Organization::find($lead->org_id);
                if (!$org) continue;

                $result = $gemini->scoreLead($org, $lead);

                // Save score to lead
                $lead->update(['score' => $result['score']]);

                // Save individual signals
                foreach ($result['signals'] as $sig) {
                    DB::table('lead_score_signals')->insert([
                        'org_id'     => $lead->org_id,
                        'lead_id'    => $lead->id,
                        'signal'     => $sig['signal'],
                        'points'     => $sig['points'],
                        'source'     => 'auto',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $scored++;

            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->info("Leads scored: {$scored}");
        return self::SUCCESS;
    }
}
