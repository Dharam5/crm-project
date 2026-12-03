<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManualNoShowRecoveryReviewController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()?->is_super_admin, 403);

        $base = DB::table('no_show_recoveries as r')
            ->join('organizations as o', 'o.id', '=', 'r.org_id');

        $counts = (clone $base)
            ->select('r.status', DB::raw('COUNT(*) as total'))
            ->groupBy('r.status')->pluck('total', 'status');

        $rows = (clone $base)
            ->leftJoin('leads as l', function ($join) {
                $join->on('l.id', '=', 'r.lead_id')
                     ->on('l.org_id', '=', 'r.org_id');
            })
            ->leftJoin('appointments as a', function ($join) {
                $join->on('a.id', '=', 'r.appointment_id')
                     ->on('a.org_id', '=', 'r.org_id');
            })
            ->when($request->filled('status'), fn ($q) =>
                $q->where('r.status', $request->query('status')))
            ->select(
                'r.id', 'r.lead_id', 'r.status', 'r.channel', 'r.attempt_number',
                'r.template_name', 'r.template_language', 'r.last_error',
                'r.created_at', 'r.attempted_at',
                'o.name as organization',
                'l.name as lead_name',
                'a.starts_at', 'a.status as appointment_status', 'a.no_show_at'
            )
            ->orderByDesc('r.id')
            ->paginate(25)->withQueryString();

        return view('admin.no-show-recoveries', compact('rows', 'counts'));
    }
}
