<?php

namespace App\Http\Middleware;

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
        $id = $this->sso->id($request);
        if ($id === null || ! Auth::guard('web')->check() || $this->sso->isAlive($id)) {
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
