<?php

namespace App\Providers;

use App\Support\SessionTokens;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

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
        // Idle timeout: a token unused for longer than
        // acvr.session.idle_minutes stops authenticating (→ 401).
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid) => $isValid && SessionTokens::isFresh($token)
        );
    }
}
