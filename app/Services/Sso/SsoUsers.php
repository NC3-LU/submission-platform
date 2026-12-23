<?php

namespace App\Services\Sso;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nc3\AuthAdapter\Principal;

class SsoUsers
{
    /**
     * Only organisations the operator listed may log in. An empty list lets
     * nobody in, so a forgotten setting cannot open the door to every
     * organisation on the identity provider.
     */
    public function tenantAllowed(Principal $principal): bool
    {
        return in_array($principal->tenant, (array) config('sso.allowed_tenants', []), true);
    }

    /**
     * Find, link or create the local account for a single sign-on identity.
     * Returns null when the identity cannot be tied to an account safely.
     */
    public function forPrincipal(Principal $principal): ?User
    {
        if ($principal->userId === '') {
            return null;
        }

        $user = User::where('oidc_sub', $principal->userId)->first();
        if ($user !== null) {
            if ($user->tenant !== $principal->tenant) {
                $user->forceFill(['tenant' => $principal->tenant])->save();
            }

            return $user;
        }

        // An account is only matched or created on an address the identity provider has verified.
        $email = Str::lower(trim($principal->email));
        if ($email === '' || ! $principal->emailVerified) {
            return null;
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user === null) {
            return $this->create($principal, $email);
        }
        if ($user->oidc_sub !== null) {
            // The address already belongs to a different single sign-on identity.
            return null;
        }

        if (! $user->hasVerifiedEmail()) {
            // Nobody proved ownership of this local account, so it may have been
            // prepared by someone else: its password, API tokens, webhooks, open
            // sessions and two-factor secrets would all still be theirs. The
            // owner has to confirm the address on the account first.
            return null;
        }

        // From here on the identity provider decides who gets in, so that
        // disabling the user there is enough. Everything that would still open
        // the account without it goes: the password, the remember-me cookie
        // and sessions already logged in with the password.
        $user->forceFill([
            'oidc_sub' => $principal->userId,
            'tenant' => $principal->tenant,
            'password' => Str::random(64),
            'remember_token' => Str::random(60),
        ])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        return $user;
    }

    private function create(Principal $principal, string $email): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $principal->username !== '' ? $principal->username : Str::before($email, '@'),
            'email' => $email,
            'email_verified_at' => now(),
            // Unusable until the user sets one through "Forgot your password?".
            'password' => Str::random(64),
            'role' => 'user',
            'oidc_sub' => $principal->userId,
            'tenant' => $principal->tenant,
        ])->save();

        return $user;
    }
}
