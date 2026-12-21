<?php

namespace App\Http\Responses;

use App\Services\Sso\SsoSession;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;

class LogoutResponse extends FortifyLogoutResponse
{
    public function toResponse($request)
    {
        $url = $request->attributes->get(SsoSession::LOGOUT_URL_ATTRIBUTE);

        return is_string($url) && ! $request->wantsJson()
            ? redirect()->away($url)
            : parent::toResponse($request);
    }
}
