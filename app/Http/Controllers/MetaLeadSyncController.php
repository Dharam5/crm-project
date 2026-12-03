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
        abort_unless($organization->is_active, 403, 'Meta sync is disabled for inactive organizations.');

        try {
            $result = $syncService->sync($organization);
        } catch (Throwable $e) {
            report($e);
            return back()->withErrors([
                'meta_sync' => 'Meta Lead Sync could not be completed. Check the Meta Page connection and permissions, then try again. If it continues, review the application log.',
            ]);
        }

        $message = sprintf(
            'Meta sync batch complete: %d imported, %d already existed, %d failed (of %d checked).',
            $result['imported'],
            $result['duplicates'],
            $result['failed'],
            $result['seen']
        );
        if ($result['has_more']) {
            $message .= ' More historical leads remain. Select Sync again to continue from the saved cursor.';
        } else {
            $message .= ' The selected form has been fully checked.';
        }

        return back()->with('success', $message)->with('meta_sync_result', $result);
    }
}
