<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\URL; // 1. Tambahkan import ini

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
        // 2. Paksa semua URL (aset, route, dsb) menggunakan HTTPS jika di production
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Per account first: a whole campus can share one IP address
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(Str::lower((string) $request->input('email')) . '|' . $request->ip()),
            Limit::perMinute(60)->by($request->ip()),
        ]);

        // Every check runs OCR, so an open form needs a limit
        RateLimiter::for('internal-check', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->id ?: $request->ip()));
    }
}
