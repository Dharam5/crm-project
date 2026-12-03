<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

class PasswordResetController extends Controller
{
    public function showForgotForm()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
        ]);

        // Never generate reset tokens while the mailer writes to application logs.
        if (config('mail.default') === 'log') {
            return back()->with(
                'status',
                'Password reset email is currently unavailable. Please contact your administrator.'
            );
        }

        try {
            Password::sendResetLink([
                'email' => strtolower(trim($validated['email'])),
            ]);
        } catch (Throwable $e) {
            report($e);

            return back()->with(
                'status',
                'If an eligible account exists, reset instructions will be sent when email delivery is available.'
            );
        }

        // Same response regardless of whether the email is registered.
        return back()->with(
            'status',
            'If an eligible account exists, password reset instructions have been sent.'
        );
    }

    public function showResetForm(Request $request, string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email'),
        ]);
    }

    public function reset(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        $status = Password::reset(
            [
                'email' => strtolower(trim($validated['email'])),
                'password' => $validated['password'],
                'password_confirmation' => $validated['password_confirmation'],
                'token' => $validated['token'],
            ],
            function ($user, string $password) {
                $user->forceFill([
                    'password' => $password,
                    'password_changed_at' => now(),
                    'failed_login_count' => 0,
                    'locked_until' => null,
                    'remember_token' => Str::random(60),
                ])->save();
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()
                ->route('login')
                ->with('status', 'Your password has been reset. You can now sign in.');
        }

        return back()->withErrors([
            'email' => 'The password reset link is invalid or has expired. Please request a new one.',
        ]);
    }
}
