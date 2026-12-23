<?php

namespace App\Providers;

use App\Http\Responses\FilamentLogoutResponse;
use App\Http\Responses\LogoutResponse;
use App\Services\Sso\CacheTransactionStore;
use App\Services\Sso\DatabaseSessionStore;
use App\Services\Sso\SsoAwareUserProvider;
use App\Services\Sso\SsoSession;
use Filament\Http\Responses\Auth\Contracts\LogoutResponse as FilamentLogoutResponseContract;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Nc3\AuthAdapter\AdapterConfig;
use Nc3\AuthAdapter\AuthAdapter;
use Nc3\AuthAdapter\AuthAdapterInterface;
use Nc3\AuthAdapter\Oidc\Discovery;
use Nc3\AuthAdapter\Session\SessionStoreInterface;
use Nc3\AuthAdapter\Session\TransactionStoreInterface;

class SsoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SessionStoreInterface::class, DatabaseSessionStore::class);
        $this->app->singleton(TransactionStoreInterface::class, CacheTransactionStore::class);
        $this->app->singleton(AuthAdapterInterface::class, function ($app) {
            $config = AdapterConfig::fromEnv(array_map(fn ($value) => (string) $value, [
                'OIDC_ISSUER' => config('sso.issuer'),
                'OIDC_CLIENT_ID' => config('sso.client_id'),
                'OIDC_CLIENT_SECRET' => config('sso.client_secret'),
                'OIDC_REDIRECT_URI' => config('sso.redirect_uri'),
                'OIDC_POST_LOGOUT_REDIRECT_URI' => config('sso.post_logout_redirect_uri'),
                'SESSION_TTL_SECONDS' => config('sso.session_ttl_seconds'),
            ]), config('sso.extra_scopes', []));

            $timeout = config('sso.http_timeout', 5);
            $http = new Client(['timeout' => $timeout, 'connect_timeout' => $timeout]);
            $factory = new HttpFactory;

            return new AuthAdapter(
                $config,
                new Discovery($http, $factory, $factory, $config),
                $app->make(TransactionStoreInterface::class),
                $app->make(SessionStoreInterface::class),
            );
        });
    }

    public function boot(): void
    {
        Auth::provider('eloquent-sso', fn ($app, array $config) => new SsoAwareUserProvider($app['hash'], $config['model']));

        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->bind(FilamentLogoutResponseContract::class, FilamentLogoutResponse::class);

        Event::listen(Logout::class, function () {
            $request = request();
            $url = $this->app->make(SsoSession::class)->end($request);
            if ($url !== null) {
                $request->attributes->set(SsoSession::LOGOUT_URL_ATTRIBUTE, $url);
            }
        });
    }
}
