<?php

namespace App\Services\Sso;

use Illuminate\Support\Facades\Cache;
use Nc3\AuthAdapter\Session\LoginTransaction;
use Nc3\AuthAdapter\Session\TransactionStoreInterface;

class CacheTransactionStore implements TransactionStoreInterface
{
    public function put(LoginTransaction $transaction): void
    {
        Cache::put($this->key($transaction->state), get_object_vars($transaction), max(1, $transaction->expiresAt - time()));
    }

    public function take(string $state): ?LoginTransaction
    {
        $stored = Cache::pull($this->key($state));
        if (! is_array($stored)) {
            return null;
        }

        return new LoginTransaction(
            state: $stored['state'],
            nonce: $stored['nonce'],
            codeVerifier: $stored['codeVerifier'],
            returnTo: $stored['returnTo'],
            expiresAt: $stored['expiresAt'],
        );
    }

    private function key(string $state): string
    {
        return 'sso:login:'.hash('sha256', $state);
    }
}
