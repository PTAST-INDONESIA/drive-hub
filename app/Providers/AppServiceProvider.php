<?php

namespace App\Providers;

use App\AdminPermissions;
use App\InstallationConfig;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
        $this->app->singleton(InstallationConfig::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production') && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        $this->app->make(InstallationConfig::class)->applyRuntimeDatabaseConfig();

        foreach (AdminPermissions::abilities() as $ability) {
            Gate::define($ability, fn (User $user): bool => $user->is_active && (
                $user->role === 'it' || ($user->role === 'ga' && DB::table('role_permissions')
                    ->where('role', 'ga')->where('ability', $ability)->exists()
                    && DB::table('role_permissions')->where('role', 'ga')
                        ->where('ability', substr($ability, 0, strrpos($ability, '.')).'.view')->exists())
            ));
        }
        RateLimiter::for('drivehub-login', function (Request $request): array {
            $nik = $request->input('nik');
            $identity = is_string($nik) ? mb_strtolower(trim($nik)) : 'invalid';

            return [
                Limit::perMinute(5)->by('login:'.hash('sha256', $identity.'|'.$request->ip())),
                Limit::perMinute(60)->by('login-ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('drivehub-password', fn (Request $request): Limit => Limit::perMinute(5)->by('password:'.$request->user()?->getAuthIdentifier().'|'.$request->ip())
        );
        RateLimiter::for('drivehub-setup', fn (Request $request): Limit => Limit::perMinute(30)->by('setup:'.$request->ip()));
    }
}
