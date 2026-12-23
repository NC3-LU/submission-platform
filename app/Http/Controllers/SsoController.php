<?php

namespace App\Http\Controllers;

use App\Services\Sso\SsoSession;
use App\Services\Sso\SsoUsers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Nc3\AuthAdapter\AuthAdapterInterface;
use Nc3\AuthAdapter\AuthFailed;
use Nc3\AuthAdapter\Session\SessionStoreInterface;
use Throwable;

class SsoController extends Controller
{
    private const LOGIN_STATE_KEY = 'sso.login_state';

    public function login(Request $request): RedirectResponse
    {
        try {
            $url = app(AuthAdapterInterface::class)->beginLogin();
        } catch (Throwable $e) {
            return $this->failed('could not start', $e->getMessage());
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $state = $query['state'] ?? null;
        if (! is_string($state) || $state === '') {
            return $this->failed('could not start', 'The login URL carries no state.');
        }
        $request->session()->put(self::LOGIN_STATE_KEY, $state);

        return redirect()->away($url);
    }

    public function callback(Request $request, SsoUsers $users, SessionStoreInterface $sessions): RedirectResponse
    {
        // Only the browser that started a login may finish it. Without this, an
        // attacker could sign in themselves and hand the victim their callback
        // link, leaving the victim in the attacker's account.
        $expected = $request->session()->pull(self::LOGIN_STATE_KEY);
        $state = $request->query('state');
        if (! is_string($expected) || ! is_string($state) || ! hash_equals($expected, $state)) {
            return $this->failed('state');
        }

        try {
            $result = app(AuthAdapterInterface::class)->completeLogin(array_filter($request->query(), 'is_string'));
        } catch (Throwable $e) {
            return $this->failed('could not complete', $e->getMessage());
        }
        if ($result instanceof AuthFailed) {
            return $this->failed($result->reason->value);
        }

        if (! $users->tenantAllowed($result->principal)) {
            $sessions->delete($result->sessionId);

            return $this->failed('tenant not allowed', $result->principal->tenant, __('Your organisation is not allowed to log in here with single sign-on.'));
        }

        $user = $users->forPrincipal($result->principal);
        if ($user === null) {
            $sessions->delete($result->sessionId);

            return $this->failed('no account', null, __('Your single sign-on account could not be matched to an account here. Its email address must be verified, and an existing account with that address must have confirmed it and not be linked to another single sign-on account.'));
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(SsoSession::SESSION_KEY, $result->sessionId);

        return redirect()->intended(config('fortify.home'));
    }

    public function backChannelLogout(Request $request): Response
    {
        try {
            app(AuthAdapterInterface::class)->backChannelLogout((string) $request->input('logout_token'));
        } catch (Throwable $e) {
            Log::warning('SSO back-channel logout rejected', ['error' => $e->getMessage()]);

            return response('', 400)->header('Cache-Control', 'no-store');
        }

        return response('', 200)->header('Cache-Control', 'no-store');
    }

    private function failed(string $reason, ?string $detail = null, ?string $message = null): RedirectResponse
    {
        Log::warning('SSO login failed', array_filter(['reason' => $reason, 'error' => $detail]));

        return redirect()->route('login')->withErrors([
            'sso' => $message ?? __('Single sign-on failed. Please try again.'),
        ]);
    }
}
