<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    public function showForgot()
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        return view('auth.forgot-password');
    }

    public function sendLink(Request $request)
    {
        $request->validate(['email' => 'required|email:rfc,strict']);

        $status = Password::sendResetLink($request->only('email'));

        // Always show a generic success message to avoid email enumeration.
        return back()->with('status', __($status) === __(Password::RESET_LINK_SENT)
            ? 'If that email is registered, a reset link is on its way.'
            : 'If that email is registered, a reset link is on its way.');
    }

    public function showReset(Request $request, string $token)
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function reset(Request $request)
    {
        $request->validate([
            'token'    => 'required',
            'email'    => 'required|email:rfc,strict',
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password'       => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect('/login')->with('status', 'Your password has been reset. Please sign in.');
        }

        throw ValidationException::withMessages(['email' => [__($status)]]);
    }
}
