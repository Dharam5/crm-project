<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;
use RuntimeException;

class TeamController extends Controller
{
    private const MEMBER_PERMISSIONS = [
        'leads.view',
        'leads.create',
        'leads.edit',
        'leads.delete',
        'calls.view',
        'calls.initiate',
        'campaigns.manage',
        'pipeline.view',
        'reminders.view',
        'reminders.manage',
        'analytics.view',
    ];

    public function index()
    {
        abort_unless(
            in_array(auth()->user()->role, ['owner', 'admin'], true),
            403
        );

        $users = User::where('org_id', auth()->user()->org_id)
            ->orderBy('name')
            ->get();

        return view('team.index', compact('users'));
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->role === 'owner', 403);

        $org = $request->user()->organization;

        abort_unless($org && $request->user()->org_id, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', 'in:admin,member'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['in:' . implode(',', self::MEMBER_PERMISSIONS)],
        ]);

        $email = strtolower(trim($data['email']));

        if (User::where('email', $email)->exists()) {
            return back()->withErrors([
                'email' => 'This email is already registered.',
            ])->withInput();
        }

        if (
            config('mail.default') === 'log' ||
            (
                config('mail.default') === 'smtp' &&
                empty(config('mail.mailers.smtp.host'))
            )
        ) {
            return back()->withErrors([
                'email' => 'Invitations are temporarily unavailable because email delivery is not configured. No account was created.',
            ])->withInput();
        }

        try {
            DB::transaction(function () use ($data, $email, $org) {
                $user = User::create([
                    'org_id' => $org->id,
                    'name' => $data['name'],
                    'email' => $email,
                    'password' => Str::random(64),
                    'role' => $data['role'],
                    'permissions' => $data['role'] === 'admin'
                        ? null
                        : ($data['permissions'] ?? [
                            'leads.view',
                            'leads.create',
                            'leads.edit',
                            'calls.view',
                        ]),
                    'invited_at' => now(),
                    'joined_at' => null,
                ]);

                $status = Password::sendResetLink([
                    'email' => $user->email,
                ]);

                if ($status !== Password::RESET_LINK_SENT) {
                    throw new RuntimeException(
                        'Invitation email delivery was not confirmed.'
                    );
                }
            });

            return back()->with(
                'success',
                'Invitation email accepted for delivery. The member must use the one-time link to set their password.'
            );
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors([
                'email' => 'The invitation could not be completed. No new account was retained. Please check email configuration and try again.',
            ])->withInput();
        }
    }

    public function update(Request $request, User $member)
    {
        abort_unless($request->user()->role === 'owner', 403);

        abort_unless(
            $member->org_id === $request->user()->org_id &&
            $member->id !== $request->user()->id,
            404
        );

        $data = $request->validate([
            'role' => ['required', 'in:admin,member'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['in:' . implode(',', self::MEMBER_PERMISSIONS)],
        ]);

        $member->update([
            'role' => $data['role'],
            'permissions' => $data['role'] === 'admin'
                ? null
                : ($data['permissions'] ?? []),
        ]);

        return back()->with('success', 'Team permissions updated.');
    }

    public function destroy(Request $request, User $member)
    {
        abort_unless($request->user()->role === 'owner', 403);

        abort_unless(
            $member->org_id === $request->user()->org_id &&
            $member->id !== $request->user()->id &&
            $member->role !== 'owner',
            404
        );

        $member->delete();

        return back()->with('success', 'Team member removed.');
    }
}
