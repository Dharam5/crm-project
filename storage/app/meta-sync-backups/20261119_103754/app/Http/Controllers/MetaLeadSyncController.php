<?php

namespace App\Http\Controllers;

use App\Services\MetaLeadSyncService;
use Illuminate\Http\Request;
use Throwable;

class MetaLeadSyncController extends Controller
{
    public function sync(Request $request, MetaLeadSyncService $syncService)
    {
        abort_unless(in_array($request->user()->role, ['owner', 'admin'], true), 403);

        $organization = $request->user()->organization;
        abort_unless($organization, 403, 'Your user is not attached to an organization.');

        try {
            $result = $syncService->sync($organization);
        } catch (Throwable $e) {
            report($e);
            return back()->withErrors(['meta_sync' => 'Meta Lead Sync failed: ' . $e->getMessage()]);
        }

        $message = sprintf(
            'Meta sync complete. %d imported, %d already existed, %d failed (of %d checked).',
            $result['imported'],
            $result['duplicates'],
            $result['failed'],
            $result['seen']
        );
        if ($result['limit_reached']) {
            $message .= ' The 500-lead safety limit was reached; run Sync again to fetch the next batch.';
        }

        return back()->with('success', $message)->with('meta_sync_result', $result);
    }
}
