<?php

namespace PanelAlpha\ApiKeys;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use PanelAlpha\ApiKeys\Gate\ApiKeyGate;
use PanelAlpha\ApiKeys\Gate\KeyPolicies;

/**
 * Makes the application's Sanctum tokens API keys ({@see ApiKey}) and puts
 * {@see ApiKeyGate} in the `api` middleware group, so every API route passes it.
 * The application registers a {@see Gate\KeyPolicy} per owner model on {@see KeyPolicies}.
 */
final class ApiKeysServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/api-keys.php', 'api-keys');
        $this->app->singleton(KeyPolicies::class);
        $this->app->singleton(ApiKeys::class);
    }

    public function boot(Router $router): void
    {
        // The keys are read through ApiKeys, never Sanctum's guard; a route
        // that uses that guard still refuses a revoked key.
        Sanctum::authenticateAccessTokensUsing(static fn (PersonalAccessToken $key, bool $isValid): bool => $isValid && $key->getAttribute('revoked_at') === null);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $router->pushMiddlewareToGroup('api', ApiKeyGate::class);
    }
}
