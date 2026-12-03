<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        if ($user && $user->locked_until) {
            if (now()->lt($user->locked_until)) {
                $this->recordLoginAttempt($request, $email, false);

                return back()
                    ->withErrors(['email' => 'Invalid email or password, or account temporarily unavailable.'])
                    ->onlyInput('email');
            }

            $user->update([
                'failed_login_count' => 0,
                'locked_until' => null,
            ]);
        }

        $credentials = [
            'email' => $email,
            'password' => $validated['password'],
        ];

        if (!Auth::attempt($credentials, $request->boolean('remember'))) {
            $this->recordLoginAttempt($request, $email, false);

            if ($user) {
                $user->increment('failed_login_count');
                $user->refresh();

                if ((int) $user->failed_login_count >= self::MAX_FAILED_ATTEMPTS) {
                    $user->update([
                        'locked_until' => now()->addMinutes(self::LOCK_MINUTES),
                    ]);
                }
            }

            return back()
                ->withErrors(['email' => 'Invalid email or password, or account temporarily unavailable.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        $authenticatedUser = $request->user();

        $authenticatedUser->update([
            'failed_login_count' => 0,
            'locked_until' => null,
        ]);

        $this->recordLoginAttempt($request, $email, true);

        if ($authenticatedUser->invited_at && !$authenticatedUser->joined_at) {
            $authenticatedUser->update(['joined_at' => now()]);
        }

        if ($authenticatedUser->is_super_admin) {
            return redirect()->route('admin.organizations');
        }

        return redirect()->intended(route('dashboard'));
    }

    private function recordLoginAttempt(
        Request $request,
        string $email,
        bool $success
    ): void {
        DB::table('login_attempts')->insert([
            'email' => $email,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'success' => $success,
            'attempted_at' => now(),
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
