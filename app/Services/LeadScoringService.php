<?php

namespace App\Services;

use App\Models\Lead;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeadScoringService
{
    public function calculate(Lead $lead): array
    {
        $signals = [];
        $score = 0;

        $add = function (string $name, int $points) use (&$signals, &$score): void {
            if ($points > 0) {
                $points = min($points, 100 - $score);
            } elseif ($points < 0) {
                $points = max($points, -$score);
            }

            if ($points === 0) {
                return;
            }

            $signals[] = ['signal' => $name, 'points' => $points];
            $score += $points;
        };

        if (!empty($lead->phone)) {
            $add('phone_present', 15);
        }

        if (!empty($lead->email)) {
            $add('email_present', 5);
        }

        $sourcePoints = match ($lead->source ?? 'manual') {
            'meta_lead' => 20,
            'form' => 15,
            'inbound' => 20,
            'manual' => 10,
            'pixel' => 12,
            'referral' => 12,
            default => 5,
        };
        $add('source_quality', $sourcePoints);

        if (!empty($lead->property_requirement)) {
            $add('property_requirement', 15);
        }

        if (!empty($lead->buying_timeframe)) {
            $timeframe = strtolower($lead->buying_timeframe);
            $points = 10;

            if (
                str_contains($timeframe, 'immediate') ||
                str_contains($timeframe, 'asap') ||
                str_contains($timeframe, '1 month') ||
                str_contains($timeframe, 'week')
            ) {
                $points = 20;
            } elseif (
                str_contains($timeframe, '3 month') ||
                str_contains($timeframe, 'quarter')
            ) {
                $points = 15;
            }

            $add('buying_timeframe', $points);
        }

        if (!empty($lead->location_city)) {
            $add('location_present', 5);
        }

        $customFields = is_array($lead->custom_fields) ? $lead->custom_fields : [];
        if (
            !empty($lead->meta_campaign_id) ||
            !empty($customFields['meta']['campaign_id'])
        ) {
            $add('campaign_attribution', 10);
        }

        $appointmentCompleted = false;
        $appointmentScheduled = false;

        if (Schema::hasTable('appointments')) {
            $appointments = DB::table('appointments')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->whereIn('status', ['scheduled', 'confirmed', 'completed']);

            $appointmentCompleted = (clone $appointments)
                ->where(function ($q) {
                    $q->where('status', 'completed')
                      ->orWhereNotNull('completed_at');
                })
                ->exists();

            $appointmentScheduled = !$appointmentCompleted &&
                (clone $appointments)
                    ->whereIn('status', ['scheduled', 'confirmed'])
                    ->exists();
        }

        $status = $lead->lead_status ?? 'new_lead';

        if ($status === 'booked') {
            $add('booking_status', 35);
        } elseif ($status === 'site_visit_completed' || $appointmentCompleted) {
            $add('site_visit_completed', 25);
        } elseif ($status === 'site_visit_scheduled' || $appointmentScheduled) {
            $add('site_visit_scheduled', 15);
        } elseif ($status === 'qualified') {
            $add('qualified_status', 10);
        } elseif ($status === 'not_qualified') {
            $add('not_qualified_status', -20);
        }

        if (Schema::hasTable('calls')) {
            $meaningfulCall = DB::table('calls')
                ->where('org_id', $lead->org_id)
                ->where('lead_id', $lead->id)
                ->where('status', 'completed')
                ->where(function ($q) {
                    $q->whereNull('outcome')
                      ->orWhereNotIn('outcome', [
                          '', 'failed', 'no-answer', 'busy', 'voicemail',
                          'manual_call_result_unknown',
                      ]);
                })
                ->where(function ($q) {
                    $q->where(function ($transcript) {
                        $transcript->whereNotNull('transcript')
                            ->where('transcript', '<>', '');
                    })->orWhere(function ($summary) {
                        $summary->whereNotNull('ai_summary')
                            ->where('ai_summary', '<>', '');
                    });
                })
                ->exists();

            if ($meaningfulCall) {
                $add('meaningful_call_engagement', 10);
            }
        }

        if (
            Schema::hasTable('whatsapp_messages') &&
            Schema::hasTable('whatsapp_conversations')
        ) {
            $inboundReply = DB::table('whatsapp_messages as wm')
                ->join('whatsapp_conversations as wc', function ($join) {
                    $join->on('wc.id', '=', 'wm.conversation_id')
                         ->on('wc.org_id', '=', 'wm.org_id');
                })
                ->where('wm.org_id', $lead->org_id)
                ->where('wc.org_id', $lead->org_id)
                ->where('wc.lead_id', $lead->id)
                ->where('wm.direction', 'inbound')
                ->whereRaw(
                    "REGEXP_REPLACE(UPPER(TRIM(COALESCE(wm.body, ''))), '[[:space:]]+', ' ') NOT IN (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        'STOP', 'STOP ALL', 'UNSUBSCRIBE', 'CANCEL',
                        'END', 'QUIT', 'REMOVE', 'OPT OUT', 'OPT-OUT',
                    ]
                )
                ->exists();

            if ($inboundReply) {
                $add('customer_whatsapp_reply', 10);
            }
        }

        $score = max(0, min(100, $score));

        $tier = match (true) {
            $score >= 75 => 'HOT',
            $score >= 50 => 'WARM',
            $score >= 25 => 'COLD',
            default => 'JUNK',
        };

        return [
            'score' => $score,
            'tier' => $tier,
            'signals' => $signals,
        ];
    }
}
