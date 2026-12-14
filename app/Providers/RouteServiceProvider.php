<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        // Signed-in users are limited per account, not per IP — whole offices
        // and universities share one NAT address, so an IP-only limit would
        // let a handful of staff lock out all their colleagues.
        RateLimiter::for('api', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(300)->by('user:' . $request->user()->id)
                : Limit::perMinute(120)->by('ip:' . $request->ip());
        });

        // Brute-force protection is keyed on the account being targeted, so a
        // shared office IP cannot be locked out by one person's typos.
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('login-account:' . $email),
                Limit::perMinute(30)->by('login-ip:' . $request->ip()),
            ];
        });

        // Verification is the product's core action; an HR team working through
        // a batch of candidates must not be throttled mid-task.
        RateLimiter::for('verify', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(120)->by('verify-user:' . $request->user()->id)
                : Limit::perMinute(60)->by('verify-ip:' . $request->ip());
        });

        // Signing up is a once-per-organisation action, so this stays tight.
        RateLimiter::for('registrations', function (Request $request) {
            return Limit::perHour(5)->by('register-ip:' . $request->ip());
        });

        // Top-up requests are per account. They used to share the
        // `registrations` bucket (5/hour per IP), so one office's verifiers
        // could only send five top-ups an hour between them — and each one
        // also used up a sign-up.
        RateLimiter::for('topups', function (Request $request) {
            return Limit::perHour(10)->by('topup-user:' . optional($request->user())->id);
        });

        // Each online payment opens a gateway invoice.
        RateLimiter::for('payments', function (Request $request) {
            return Limit::perHour(40)->by('pay-user:' . optional($request->user())->id);
        });

        // Gateway server-to-server results. Generous: a refusal here means a
        // paid invoice waits for the sweeper.
        RateLimiter::for('gateway-callback', function (Request $request) {
            return Limit::perMinute(120)->by('gw-ip:' . $request->ip());
        });

        RateLimiter::for('search', function (Request $request) {
            return Limit::perMinute(180)->by('search-ip:' . $request->ip());
        });

        // Password reset is unauthenticated, so it is the easiest way to flood
        // someone's inbox. Keyed on the target account *and* the caller, since
        // both abuse patterns matter (harass one person vs. spray many).
        RateLimiter::for('password', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('pw-account:' . $email),
                Limit::perHour(20)->by('pw-ip:' . $request->ip()),
            ];
        });

        // The contact form sends mail on someone else's behalf, so it gets the
        // tightest budget of any public endpoint: three messages an hour is
        // already more than a genuine enquirer needs.
        RateLimiter::for('contact', function (Request $request) {
            return [
                Limit::perHour(3)->by('contact-ip:' . $request->ip()),
                Limit::perHour(10)->by('contact-email:' . strtolower((string) $request->input('email'))),
            ];
        });
    }
}
