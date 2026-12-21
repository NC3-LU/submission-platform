<?php

namespace App\Services\Sso;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Nc3\AuthAdapter\Principal;
use Nc3\AuthAdapter\Session\NewSession;
use Nc3\AuthAdapter\Session\SessionRecord;
use Nc3\AuthAdapter\Session\SessionStoreInterface;

class DatabaseSessionStore implements SessionStoreInterface
{
    // The sliding expiry is written at most once per this many seconds, so a
    // page that fires several requests does not write on every one of them.
    private const TOUCH_INTERVAL_SECONDS = 60;

    public function create(NewSession $session, int $ttlSeconds): SessionRecord
    {
        $record = new SessionRecord(
            sessionId: bin2hex(random_bytes(32)),
            principal: $session->principal,
            sub: $session->sub,
            sid: $session->sid,
            idToken: $session->idToken,
            expiresAt: time() + $ttlSeconds,
        );

        DB::table('sso_sessions')->insert([
            'id' => $record->sessionId,
            'sub' => $record->sub,
            'sid' => $record->sid,
            'principal' => json_encode(get_object_vars($record->principal), JSON_THROW_ON_ERROR),
            // Tokens stay on the server, and encrypted at rest.
            'id_token' => Crypt::encryptString($record->idToken),
            'expires_at' => $record->expiresAt,
        ]);

        return $record;
    }

    public function get(string $sessionId): ?SessionRecord
    {
        $row = DB::table('sso_sessions')->where('id', $sessionId)->first();
        if ($row === null) {
            return null;
        }
        $principal = json_decode($row->principal, true, 512, JSON_THROW_ON_ERROR);

        return new SessionRecord(
            sessionId: $row->id,
            principal: new Principal(
                userId: $principal['userId'],
                email: $principal['email'],
                emailVerified: $principal['emailVerified'],
                username: $principal['username'],
                tenant: $principal['tenant'],
                roles: $principal['roles'],
            ),
            sub: $row->sub,
            sid: $row->sid,
            idToken: Crypt::decryptString($row->id_token),
            expiresAt: (int) $row->expires_at,
        );
    }

    public function touch(string $sessionId, int $ttlSeconds): void
    {
        $expiresAt = time() + $ttlSeconds;

        DB::table('sso_sessions')
            ->where('id', $sessionId)
            ->where('expires_at', '<', $expiresAt - self::TOUCH_INTERVAL_SECONDS)
            ->update(['expires_at' => $expiresAt]);
    }

    public function delete(string $sessionId): void
    {
        DB::table('sso_sessions')->where('id', $sessionId)->delete();
    }

    public function deleteBySubject(string $sub, ?string $sid = null): int
    {
        return DB::table('sso_sessions')
            ->where('sub', $sub)
            ->when($sid !== null, fn ($query) => $query->where('sid', $sid))
            ->delete();
    }

    public function deleteExpired(): int
    {
        return DB::table('sso_sessions')->where('expires_at', '<=', time())->delete();
    }
}
