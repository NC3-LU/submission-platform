<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Sso\SsoSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifySsoSession
{
    public function __construct(private readonly SsoSession $sso) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();
        if ($user === null) {
            return $next($request);
        }

        $id = $this->sso->id($request);
        // A session without a single sign-on id is a password session. That is
        // fine for a local account, but an account linked to single sign-on
        // may only be in through the identity provider, however it got here.
        $trusted = $id === null
            ? ! ($user instanceof User && $user->usesSingleSignOnOnly())
            : $this->sso->isAlive($id);
        if ($trusted) {
            return $next($request);
        }

        $request->session()->forget(SsoSession::SESSION_KEY);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            abort(401);
        }

        return redirect()->guest(route('login'))
            ->with('status', __('Your single sign-on session has ended. Please log in again.'));
    }
}
