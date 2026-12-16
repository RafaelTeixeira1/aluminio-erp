<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LoginController extends Controller
{
    private const MAX_ATTEMPTS_PER_IP = 5;

    // Teto por e-mail, para quem troca de IP a cada tentativa.
    private const MAX_ATTEMPTS_PER_EMAIL = 20;

    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $emailKey = 'web-login:'.Str::lower($credentials['email']);
        $ipKey = $emailKey.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_ATTEMPTS_PER_IP)
            || RateLimiter::tooManyAttempts($emailKey, self::MAX_ATTEMPTS_PER_EMAIL)) {
            $seconds = max(RateLimiter::availableIn($ipKey), RateLimiter::availableIn($emailKey));

            return back()
                ->withErrors(['email' => "Muitas tentativas. Tente novamente em {$seconds} segundos."])
                ->onlyInput('email');
        }

        if (Auth::attempt([...$credentials, 'active' => true])) {
            RateLimiter::clear($ipKey);
            RateLimiter::clear($emailKey);
            $request->session()->regenerate();
            return redirect()->intended('/dashboard')->with('success', 'Bem-vindo!');
        }

        RateLimiter::hit($ipKey);
        RateLimiter::hit($emailKey);

        return back()->withErrors(['email' => 'Credenciais inválidas.'])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/login');
    }
}
