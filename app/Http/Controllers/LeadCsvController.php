<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeadCsvController extends Controller
{
    public function export(Request $r)
    {
        $org = $r->user()->org_id;
        $name = 'digilytixs-leads-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($org) {
            $out = fopen('php://output', 'w');

            fputcsv($out, [
                'name',
                'email',
                'phone',
                'location_city',
                'location_state',
                'source',
                'stage',
                'score',
                'next_follow_up_at',
            ]);

            Lead::where('org_id', $org)
                ->orderBy('id')
                ->chunk(500, function ($rows) use ($out) {
                    foreach ($rows as $l) {
                        fputcsv($out, [
                            $l->name,
                            $l->email,
                            $l->phone,
                            $l->location_city,
                            $l->location_state,
                            $l->source,
                            $l->stage,
                            $l->score,
                            $l->next_follow_up_at,
                        ]);
                    }
                });

            fclose($out);
        }, $name, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function import(Request $r)
    {
        $r->validate([
            'file' => 'required|file|mimes:csv,txt|max:10240',
        ]);

        $h = fopen($r->file('file')->getRealPath(), 'r');

        if ($h === false) {
            return back()->withErrors([
                'file' => 'Unable to read the uploaded CSV file.',
            ]);
        }

        $headers = fgetcsv($h);

        if (!$headers) {
            fclose($h);

            return back()->withErrors([
                'file' => 'CSV is empty.',
            ]);
        }

        $headers = array_map(
            fn ($v) => Str::snake(trim((string) $v)),
            $headers
        );

        $allowed = [
            'name',
            'email',
            'phone',
            'location_city',
            'location_state',
            'source',
            'stage',
            'score',
            'next_follow_up_at',
        ];

        $count = 0;
        $errors = 0;
        $user = $r->user();
        $org = $user->org_id;

        while (($row = fgetcsv($h)) !== false) {
            $values = array_pad(
                array_slice($row, 0, count($headers)),
                count($headers),
                null
            );

            $d = array_combine($headers, $values);

            if (!$d || empty(trim((string) ($d['name'] ?? '')))) {
                $errors++;
                continue;
            }

            $d = array_intersect_key($d, array_flip($allowed));

            $d['org_id'] = $org;

            $d['name'] = trim((string) $d['name']);

            $d['source'] = in_array(
                $d['source'] ?? '',
                ['manual', 'meta_lead', 'pixel', 'inbound', 'form'],
                true
            ) ? $d['source'] : 'manual';

            $d['stage'] = in_array(
                $d['stage'] ?? '',
                ['new', 'contacted', 'qualified', 'appointment', 'proposal', 'won', 'lost'],
                true
            ) ? $d['stage'] : 'new';

            $d['score'] = is_numeric($d['score'] ?? null)
                ? max(0, min(100, (int) $d['score']))
                : 0;

            if (empty($d['next_follow_up_at'])) {
                $d['next_follow_up_at'] = null;
            }

            // Historical CSV imports must never enter the AI call queue.
            $d['lead_status'] = 'new_lead';
            $d['ai_initial_call_status'] = 'not_applicable';
            $d['ai_initial_call_count'] = 0;

            try {
                DB::transaction(function () use ($d, $org, $user) {
                    $lead = Lead::create($d);

                    LeadStatusHistory::create([
                        'lead_id' => $lead->id,
                        'org_id' => $org,
                        'changed_by' => $user->id,
                        'from_status' => null,
                        'to_status' => 'new_lead',
                        'changed_at' => now(),
                        'change_source' => 'csv_import',
                        'change_reason' => 'Historical lead imported from CSV.',
                    ]);
                });

                $count++;
            } catch (\Throwable $e) {
                report($e);
                $errors++;
            }
        }

        fclose($h);

        return back()->with(
            'success',
            "Imported {$count} leads. {$errors} rows skipped."
        );
    }
}
