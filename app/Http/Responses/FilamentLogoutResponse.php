<?php

namespace App\Http\Responses;

use App\Services\Sso\SsoSession;
use Filament\Http\Responses\Auth\LogoutResponse as BaseLogoutResponse;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class FilamentLogoutResponse extends BaseLogoutResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $url = $request->attributes->get(SsoSession::LOGOUT_URL_ATTRIBUTE);

        return is_string($url) ? redirect()->away($url) : parent::toResponse($request);
    }
}
