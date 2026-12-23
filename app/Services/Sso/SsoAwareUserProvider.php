<?php

namespace App\Services\Sso;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Refuses every local credential of an account that logs in through single
 * sign-on only. Every password form (the site's login, the admin panel's
 * login and password confirmation) and the remember-me cookie end up here,
 * so the rule holds even if such an account is later given a password.
 */
class SsoAwareUserProvider extends EloquentUserProvider
{
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        // The password is still checked first, so a refusal takes as long as
        // any other and does not reveal which accounts are linked.
        $valid = parent::validateCredentials($user, $credentials);

        return $valid && ! $this->ssoOnly($user);
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?Authenticatable
    {
        $user = parent::retrieveByToken($identifier, $token);

        return $user !== null && $this->ssoOnly($user) ? null : $user;
    }

    private function ssoOnly(Authenticatable $user): bool
    {
        return $user instanceof User && $user->usesSingleSignOnOnly();
    }
}
