<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const DECAY_SECONDS = 900;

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
        $key = 'login:' . hash('sha256', $email . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILED_ATTEMPTS)) {
            $this->recordLoginAttempt($request, $email, false);

            return back()
                ->withErrors(['email' => 'Invalid email or password, or sign-in temporarily unavailable.'])
                ->onlyInput('email');
        }

        $credentials = [
            'email' => $email,
            'password' => $validated['password'],
        ];

        if (!Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($key, self::DECAY_SECONDS);

            $this->recordLoginAttempt($request, $email, false);

            return back()
                ->withErrors(['email' => 'Invalid email or password, or sign-in temporarily unavailable.'])
                ->onlyInput('email');
        }

        RateLimiter::clear($key);

        $request->session()->regenerate();

        $authenticatedUser = $request->user();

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
