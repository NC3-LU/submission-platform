<?php

namespace App\Services\Sso;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Nc3\AuthAdapter\AuthAdapterInterface;
use Nc3\AuthAdapter\Session\SessionStoreInterface;
use Throwable;

/**
 * Ties the adapter's server-side session to the Laravel session of the browser.
 */
class SsoSession
{
    public const SESSION_KEY = 'sso.session_id';

    public const LOGOUT_URL_ATTRIBUTE = 'sso.logout_url';

    public function __construct(
        private readonly SessionStoreInterface $sessions,
        private readonly SsoUsers $users,
    ) {}

    public function id(Request $request): ?string
    {
        $id = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function isAlive(string $id): bool
    {
        if (! config('sso.enabled')) {
            return false;
        }
        try {
            $principal = app(AuthAdapterInterface::class)->getPrincipal($id);
            if ($principal === null) {
                return false;
            }
            // Checked on every request, not only at login: the timeout slides,
            // so an active user of an organisation taken off the allow-list
            // would otherwise stay in for as long as they keep clicking.
            if (! $this->users->tenantAllowed($principal)) {
                $this->sessions->delete($id);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::warning('SSO session check failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * End the single sign-on session and return the identity provider's
     * logout URL, or null when the browser should stay on this site.
     */
    public function end(Request $request): ?string
    {
        $id = $this->id($request);
        if ($id === null) {
            return null;
        }
        $request->session()->forget(self::SESSION_KEY);

        try {
            if (config('sso.enabled')) {
                return app(AuthAdapterInterface::class)->beginLogout($id);
            }
        } catch (Throwable $e) {
            Log::warning('SSO logout could not reach the identity provider', ['error' => $e->getMessage()]);
        }
        $this->sessions->delete($id);

        return null;
    }
}
