<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Max failed login attempts per email+IP before lockout. */
    private const MAX_LOGIN_ATTEMPTS = 5;
    private const LOGIN_DECAY_SECONDS = 60;

    public function showLogin()
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email:rfc,strict',
            'password' => 'required',
        ]);

        $throttleKey = Str::lower($credentials['email']) . '|' . $request->ip();

        // Brute-force protection: lock out after repeated failures per email+IP.
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            throw ValidationException::withMessages([
                'email' => "Too many login attempts. Please try again in {$seconds} seconds.",
            ]);
        }

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::clear($throttleKey);
            $request->session()->regenerate();
            return redirect()->intended('/dashboard');
        }

        RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);

        return back()->withErrors([
            'email' => 'These credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/login');
    }

    public function showRegister()
    {
        // Operator-run agency model: no public self-serve signup unless enabled.
        abort_unless((bool) config('platform.self_serve_signup'), 404);

        if (Auth::check()) {
            return redirect('/dashboard');
        }
        return view('auth.register');
    }

    public function register(Request $request)
    {
        // Operator-run agency model: no public self-serve signup unless enabled.
        abort_unless((bool) config('platform.self_serve_signup'), 404);

        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'name'          => 'required|string|max:255',
            'email'         => 'required|email:rfc,strict|unique:users,email',
            'password'      => 'required|min:8|confirmed',
        ]);

        $trialDays = (int) config('billing.trial_days', 0);

        $business = Business::create([
            'name'          => $validated['business_name'],
            'slug'          => Str::slug($validated['business_name']) . '-' . Str::random(6),
            'is_active'     => true,
            'trial_ends_at' => $trialDays > 0 ? now()->addDays($trialDays) : null,
        ]);

        $user = User::create([
            'name'        => $validated['name'],
            'email'       => $validated['email'],
            'password'    => $validated['password'],
            'business_id' => $business->id,
            'role'        => 'admin',
        ]);

        // Fire the verification email. Guarded so a misconfigured mailer never
        // blocks signup — verification enforcement is a separate, opt-in gate.
        if (config('auth.require_email_verification', false)) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                Log::warning('Verification email failed to send on register', ['error' => $e->getMessage()]);
            }
        }

        Auth::login($user);
        $request->session()->regenerate();

        // New tenants land on the onboarding wizard.
        return redirect('/onboarding');
    }
}
