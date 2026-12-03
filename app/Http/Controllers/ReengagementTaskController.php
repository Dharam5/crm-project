<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReengagementTaskController extends Controller
{
    public function complete(Request $request, int $id)
    {
        $data = $request->validate([
            'task_notes' => 'nullable|string|max:2000',
        ]);

        $user = $request->user();
        $orgId = (int) $user->org_id;
        abort_unless($orgId > 0, 403);

        DB::transaction(function () use ($id, $orgId, $user, $data) {
            $task = DB::table('reengagement_executions')
                ->where('id', $id)
                ->where('org_id', $orgId)
                ->where('task_status', 'pending')
                ->lockForUpdate()
                ->first();

            abort_unless($task, 404, 'Pending task not found.');

            $isManager = in_array($user->role, ['owner', 'admin'], true);

            abort_unless(
                $isManager || (int) $task->assigned_to === (int) $user->id,
                403,
                'You can only complete tasks assigned to you.'
            );

            DB::table('reengagement_executions')
                ->where('id', $task->id)
                ->where('org_id', $orgId)
                ->where('task_status', 'pending')
                ->update([
                    'task_status' => 'completed',
                    'task_completed_at' => now(),
                    'task_completed_by' => $user->id,
                    'task_notes' => $data['task_notes'] ?? null,
                    'updated_at' => now(),
                ]);
        });

        return back()->with('success', 'Re-engagement task marked as completed.');
    }
}
