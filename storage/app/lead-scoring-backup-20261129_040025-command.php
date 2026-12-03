<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Services\LeadScoringService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AutoScoreLeads extends Command
{
    protected $signature = 'crm:score-leads {--limit=50}';
    protected $description = 'Refresh automatic lead scores using verified CRM signals';

    public function handle(LeadScoringService $scorer): int
    {
        if (
            !Schema::hasTable('lead_score_signals') ||
            !Schema::hasColumn('leads', 'score_source') ||
            !Schema::hasColumn('leads', 'score_scored_at')
        ) {
            $this->warn('Lead scoring schema is not ready. No leads were changed.');
            return self::SUCCESS;
        }

        $limit = max(1, min(200, (int) $this->option('limit')));
        $scored = 0;

        $candidates = Lead::query()
            ->where('score_source', 'automatic')
            ->orderByRaw('score_scored_at IS NULL DESC')
            ->orderBy('score_scored_at')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'org_id']);

        foreach ($candidates as $candidate) {
            try {
                DB::transaction(function () use ($candidate, $scorer, &$scored) {
                    $lead = Lead::query()
                        ->where('org_id', $candidate->org_id)
                        ->lockForUpdate()
                        ->find($candidate->id);

                    if (!$lead || $lead->score_source !== 'automatic') {
                        return;
                    }

                    $result = $scorer->calculate($lead);
                    $now = now();

                    $lead->update([
                        'score' => $result['score'],
                        'score_scored_at' => $now,
                    ]);

                    DB::table('lead_score_signals')
                        ->where('org_id', $lead->org_id)
                        ->where('lead_id', $lead->id)
                        ->where('source', 'auto')
                        ->delete();

                    foreach ($result['signals'] as $signal) {
                        DB::table('lead_score_signals')->insert([
                            'org_id' => $lead->org_id,
                            'lead_id' => $lead->id,
                            'signal' => $signal['signal'],
                            'points' => $signal['points'],
                            'source' => 'auto',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    $scored++;
                }, 3);
            } catch (\Throwable $e) {
                report($e);
                $this->warn("Could not score lead #{$candidate->id}; it will remain eligible for a later run.");
            }
        }

        $this->info("Leads scored: {$scored}");
        return self::SUCCESS;
    }
}
