<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('api-auth', function (Request $request) {
            $userId = $request->user()?->id;
            $key = $userId !== null ? 'user:'.$userId : 'ip:'.$request->ip();

            return Limit::perMinute(180)->by($key);
        });

        // PDFs e exportações são pesados: limite por usuário.
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(20)->by('exports:'.($request->user()?->id ?: $request->ip())));

        // Envio de orçamento sai com o nome da empresa: evita uso como disparador de e-mails.
        RateLimiter::for('quote-emails', function (Request $request) {
            $key = 'quote-emails:'.($request->user()?->id ?: $request->ip());

            return [Limit::perMinute(5)->by($key), Limit::perDay(50)->by($key.':day')];
        });

        RateLimiter::for('api-login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return [
                Limit::perMinute(10)->by($email.'|'.$request->ip()),
                Limit::perMinute(20)->by('email:'.$email),
            ];
        });
    }
}
