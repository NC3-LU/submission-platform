<?php

namespace Tests\Feature;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use App\Services\Sso\SsoSession;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Nc3\AuthAdapter\AuthAdapterInterface;
use Nc3\AuthAdapter\AuthFailed;
use Nc3\AuthAdapter\AuthFailureReason;
use Nc3\AuthAdapter\LoginSucceeded;
use Nc3\AuthAdapter\Principal;
use Nc3\AuthAdapter\Session\NewSession;
use Nc3\AuthAdapter\Session\SessionStoreInterface;
use RuntimeException;
use Tests\TestCase;

class SsoLoginTest extends TestCase
{
    use RefreshDatabase;

    private FakeAuthAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        config(['sso.enabled' => true, 'sso.allowed_tenants' => ['tenant-a']]);
        $this->adapter = new FakeAuthAdapter($this->app->make(SessionStoreInterface::class));
        $this->app->instance(AuthAdapterInterface::class, $this->adapter);
    }

    public function test_routes_do_not_exist_while_sso_is_disabled(): void
    {
        config(['sso.enabled' => false]);

        $this->get('/auth/sso/login')->assertNotFound();
        $this->get('/auth/sso/callback?state=s&code=c')->assertNotFound();
        $this->post('/auth/sso/back-channel-logout', ['logout_token' => 't'])->assertNotFound();
        $this->get('/login')->assertOk()->assertDontSee('single sign-on');
    }

    public function test_login_page_offers_sso_and_the_button_leads_to_the_identity_provider(): void
    {
        $this->get('/login')->assertOk()->assertSee(route('sso.login'));

        $this->get('/auth/sso/login')->assertRedirect('https://id.example.com/authorize?state=abc');
    }

    public function test_an_unreachable_identity_provider_sends_the_user_back_to_the_login_page(): void
    {
        $this->adapter->beginLoginFails = true;

        $this->get('/auth/sso/login')->assertRedirect(route('login'))->assertSessionHasErrors('sso');
    }

    public function test_first_login_creates_a_verified_account_with_the_default_role(): void
    {
        $this->adapter->principal = $this->principal(email: 'New.User@Example.com', username: 'newuser');

        $this->returnFromIdp()->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'new.user@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('newuser', $user->name);
        $this->assertSame('user', $user->role);
        $this->assertSame('sub-1', $user->oidc_sub);
        $this->assertSame('tenant-a', $user->tenant);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertSame(1, DB::table('sso_sessions')->count());
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_returning_user_is_matched_by_subject_even_after_an_email_change(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com']);
        $user->forceFill(['oidc_sub' => 'sub-1'])->save();
        $this->adapter->principal = $this->principal(email: 'changed@example.com');

        $this->returnFromIdp();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::count());
    }

    public function test_an_existing_verified_account_is_linked_and_keeps_its_role(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com', 'role' => 'internal_evaluator']);
        $this->adapter->principal = $this->principal(email: 'alice@example.com');

        $this->returnFromIdp();

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame('sub-1', $user->oidc_sub);
        $this->assertSame('internal_evaluator', $user->role);
    }

    public function test_linking_an_account_removes_every_local_way_into_it(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['remember_token' => 'old-remember-token'])->save();
        DB::table('sessions')->insert([
            'id' => 'an-older-password-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time(),
        ]);
        $this->adapter->principal = $this->principal(email: 'alice@example.com');

        $this->returnFromIdp();

        $user->refresh();
        $this->assertFalse(Hash::check('password', $user->password));
        $this->assertNotSame('old-remember-token', $user->remember_token);
        $this->assertSame(0, DB::table('sessions')->where('id', 'an-older-password-session')->count());
    }

    public function test_a_linked_account_cannot_get_a_local_password_back(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['oidc_sub' => 'sub-1'])->save();

        $this->post('/forgot-password', ['email' => 'alice@example.com'])->assertSessionHasNoErrors();
        Notification::assertNothingSent();

        $this->post('/reset-password', [
            'token' => Password::broker()->createToken($user),
            'email' => 'alice@example.com',
            'password' => 'A-new-long-passphrase-42!',
            'password_confirmation' => 'A-new-long-passphrase-42!',
        ])->assertSessionHasErrors('email');
        $this->assertFalse(Hash::check('A-new-long-passphrase-42!', $user->refresh()->password));
    }

    public function test_password_reset_works_again_for_linked_accounts_once_sso_is_off(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['oidc_sub' => 'sub-1'])->save();
        config(['sso.enabled' => false]);

        $this->post('/forgot-password', ['email' => 'alice@example.com']);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_password_reset_is_unchanged_for_accounts_without_sso(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'bob@example.com']);

        $this->post('/forgot-password', ['email' => 'bob@example.com']);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_an_organisation_outside_the_allow_list_is_refused(): void
    {
        config(['sso.allowed_tenants' => ['some-other-tenant']]);
        $this->adapter->principal = $this->principal();

        $this->returnFromIdp()->assertRedirect(route('login'))->assertSessionHasErrors('sso');

        $this->assertLoggedOut();
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_an_empty_allow_list_refuses_everyone(): void
    {
        config(['sso.allowed_tenants' => []]);
        $this->adapter->principal = $this->principal();

        $this->returnFromIdp()->assertRedirect(route('login'));

        $this->assertLoggedOut();
        $this->assertSame(0, User::count());
    }

    public function test_a_linked_user_is_refused_once_their_organisation_leaves_the_allow_list(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['oidc_sub' => 'sub-1', 'tenant' => 'tenant-a'])->save();
        config(['sso.allowed_tenants' => ['some-other-tenant']]);
        $this->adapter->principal = $this->principal();

        $this->returnFromIdp()->assertRedirect(route('login'));

        $this->assertLoggedOut();
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_the_allow_list_setting_accepts_commas_and_spaces(): void
    {
        putenv('OIDC_ALLOWED_TENANTS=111, 222 333');
        try {
            $this->assertSame(['111', '222', '333'], (require config_path('sso.php'))['allowed_tenants']);
        } finally {
            putenv('OIDC_ALLOWED_TENANTS');
        }
    }

    public function test_an_unverified_local_account_is_never_linked(): void
    {
        // Whoever put this address on the account never proved they own it,
        // and may still hold its password, API tokens and open sessions.
        $user = User::factory()->unverified()->create(['email' => 'alice@example.com']);
        $this->adapter->principal = $this->principal(email: 'alice@example.com');

        $this->returnFromIdp()->assertRedirect(route('login'))->assertSessionHasErrors('sso');

        $this->assertLoggedOut();
        $user->refresh();
        $this->assertNull($user->oidc_sub);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check('password', $user->password));
        $this->assertSame(1, User::count());
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_an_account_whose_email_was_changed_to_someone_elses_is_not_linked(): void
    {
        $attacker = User::factory()->create(['email' => 'mallory@example.com']);
        app(UpdateUserProfileInformation::class)
            ->update($attacker, ['name' => $attacker->name, 'email' => 'alice@example.com']);
        $this->adapter->principal = $this->principal(email: 'alice@example.com');

        $this->returnFromIdp()->assertRedirect(route('login'));

        $this->assertLoggedOut();
        $this->assertNull($attacker->refresh()->oidc_sub);
    }

    public function test_an_unverified_identity_provider_email_is_never_linked_or_created(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $this->adapter->principal = $this->principal(email: 'alice@example.com', emailVerified: false);

        $this->returnFromIdp()->assertRedirect(route('login'))->assertSessionHasErrors('sso');

        $this->assertGuest();
        $this->assertNull($user->refresh()->oidc_sub);
        $this->assertSame(1, User::count());
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_an_account_linked_to_another_identity_is_not_taken_over(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['oidc_sub' => 'someone-else'])->save();
        $this->adapter->principal = $this->principal(email: 'alice@example.com');

        $this->returnFromIdp()->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame('someone-else', $user->refresh()->oidc_sub);
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_starting_a_login_remembers_its_state_in_the_browser_session(): void
    {
        $this->get('/auth/sso/login')->assertSessionHas('sso.login_state', 'abc');
    }

    public function test_a_callback_is_refused_in_a_browser_that_did_not_start_the_login(): void
    {
        $this->adapter->principal = $this->principal();

        $this->get('/auth/sso/callback?state=s&code=c')->assertRedirect(route('login'))->assertSessionHasErrors('sso');

        $this->assertSame(0, $this->adapter->completions);
        $this->assertLoggedOut();
        $this->assertSame(0, User::count());
    }

    public function test_a_callback_is_refused_when_its_state_belongs_to_another_login(): void
    {
        $this->adapter->principal = $this->principal();

        $this->withSession(['sso.login_state' => 'mine'])
            ->get('/auth/sso/callback?state=attacker&code=c')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('sso');

        $this->assertSame(0, $this->adapter->completions);
        $this->assertLoggedOut();
    }

    public function test_a_login_state_can_be_used_only_once(): void
    {
        $this->adapter->failure = AuthFailureReason::Signature;

        $this->returnFromIdp()->assertSessionMissing('sso.login_state');
    }

    public function test_a_failed_login_creates_no_session(): void
    {
        $this->adapter->failure = AuthFailureReason::Signature;

        $this->returnFromIdp()->assertRedirect(route('login'))->assertSessionHasErrors('sso');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_back_channel_logout_ends_the_browser_session_on_its_next_request(): void
    {
        $this->adapter->principal = $this->principal();
        $this->returnFromIdp();
        $this->get('/dashboard')->assertOk();

        $this->post('/auth/sso/back-channel-logout', ['logout_token' => 'valid:sub-1'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertLoggedOut();
    }

    public function test_back_channel_logout_rejects_an_invalid_token_and_needs_no_csrf_token(): void
    {
        $this->adapter->principal = $this->principal();
        $this->returnFromIdp();

        $this->post('/auth/sso/back-channel-logout', ['logout_token' => 'forged'])->assertStatus(400);

        $this->get('/dashboard')->assertOk();
    }

    public function test_an_open_session_ends_when_its_organisation_leaves_the_allow_list(): void
    {
        $this->adapter->principal = $this->principal();
        $this->returnFromIdp();
        $this->get('/dashboard')->assertOk();

        config(['sso.allowed_tenants' => ['some-other-tenant']]);

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertLoggedOut();
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_an_expired_sso_session_logs_the_user_out(): void
    {
        $this->adapter->principal = $this->principal();
        $this->returnFromIdp();

        DB::table('sso_sessions')->update(['expires_at' => time() - 1]);

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertLoggedOut();
    }

    public function test_turning_sso_off_ends_existing_sso_sessions(): void
    {
        $this->adapter->principal = $this->principal();
        $this->returnFromIdp();

        config(['sso.enabled' => false]);

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertLoggedOut();
    }

    public function test_logout_of_an_sso_session_goes_through_the_identity_provider(): void
    {
        $this->adapter->principal = $this->principal();
        $this->returnFromIdp();

        $this->post('/logout')->assertRedirect('https://id.example.com/end_session');

        $this->assertGuest();
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_admin_panel_logout_of_an_sso_session_goes_through_the_identity_provider(): void
    {
        User::factory()->admin()->create(['email' => 'admin@nc3.lu']);
        $this->adapter->principal = $this->principal(email: 'admin@nc3.lu');
        $this->returnFromIdp();

        $this->post(route('filament.admin.auth.logout'))->assertRedirect('https://id.example.com/end_session');

        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    public function test_logout_of_a_password_session_stays_on_the_site(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/logout')->assertRedirect('/');

        $this->assertSame(0, $this->adapter->logouts);
    }

    public function test_a_linked_account_cannot_log_in_with_a_password_even_if_it_has_one(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com', 'password' => 'a-known-password']);
        $user->forceFill(['oidc_sub' => 'sub-1'])->save();

        $this->post('/login', ['email' => 'alice@example.com', 'password' => 'a-known-password'])
            ->assertSessionHasErrors('email');
        $this->assertFalse(Auth::guard('web')->check());

        $this->assertFalse(Auth::guard('web')->attempt(['email' => 'alice@example.com', 'password' => 'a-known-password']));
    }

    public function test_the_same_password_works_again_once_sso_is_off(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com', 'password' => 'a-known-password']);
        $user->forceFill(['oidc_sub' => 'sub-1'])->save();
        config(['sso.enabled' => false]);

        $this->assertTrue(Auth::guard('web')->attempt(['email' => 'alice@example.com', 'password' => 'a-known-password']));
    }

    public function test_a_linked_account_cannot_come_back_through_a_remember_me_cookie(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['oidc_sub' => 'sub-1', 'remember_token' => 'remember-me'])->save();

        $this->assertNull(Auth::guard('web')->getProvider()->retrieveByToken($user->id, 'remember-me'));
    }

    public function test_a_linked_account_in_a_session_without_sso_is_logged_out(): void
    {
        $user = User::factory()->create(['email' => 'alice@example.com']);
        $user->forceFill(['oidc_sub' => 'sub-1'])->save();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_password_sessions_are_not_checked_against_sso(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard')->assertOk();
        $this->assertFalse(session()->has(SsoSession::SESSION_KEY));
    }

    /**
     * The identity provider's redirect back, in the browser that started the login.
     */
    private function returnFromIdp(): TestResponse
    {
        return $this->withSession(['sso.login_state' => 's'])->get('/auth/sso/callback?state=s&code=c');
    }

    private function assertLoggedOut(): void
    {
        // The sanctum guard keeps the user it resolved earlier in the same
        // test process, so the session guard is the one that tells the truth.
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertFalse(session()->has(SsoSession::SESSION_KEY));
    }

    private function principal(string $email = 'alice@example.com', bool $emailVerified = true, string $username = 'alice'): Principal
    {
        return new Principal('sub-1', $email, $emailVerified, $username, 'tenant-a', []);
    }
}

/**
 * Stands in for the identity provider. Sessions go through the real store.
 */
class FakeAuthAdapter implements AuthAdapterInterface
{
    public ?Principal $principal = null;

    public ?AuthFailureReason $failure = null;

    public bool $beginLoginFails = false;

    public int $logouts = 0;

    public int $completions = 0;

    public function __construct(private readonly SessionStoreInterface $sessions) {}

    public function beginLogin(?string $returnTo = null): string
    {
        if ($this->beginLoginFails) {
            throw new RuntimeException('Discovery returned HTTP 503');
        }

        return 'https://id.example.com/authorize?state=abc';
    }

    public function completeLogin(array $callbackParams): LoginSucceeded|AuthFailed
    {
        $this->completions++;
        if ($this->failure !== null || $this->principal === null) {
            return new AuthFailed($this->failure ?? AuthFailureReason::Signature);
        }
        $session = $this->sessions->create(new NewSession($this->principal, $this->principal->userId, 'sid-1', 'id-token'), 1200);

        return new LoginSucceeded($this->principal, $session->sessionId, '/');
    }

    public function beginLogout(?string $sessionId = null): string
    {
        $this->logouts++;
        if ($sessionId !== null) {
            $this->sessions->delete($sessionId);
        }

        return 'https://id.example.com/end_session';
    }

    public function backChannelLogout(string $logoutToken): void
    {
        if (! str_starts_with($logoutToken, 'valid:')) {
            throw new RuntimeException('Logout token rejected');
        }
        $this->sessions->deleteBySubject(substr($logoutToken, 6));
    }

    public function getPrincipal(?string $sessionId = null): ?Principal
    {
        $session = $sessionId === null ? null : $this->sessions->get($sessionId);
        if ($session === null || $session->expiresAt <= time()) {
            return null;
        }
        $this->sessions->touch($session->sessionId, 1200);

        return $session->principal;
    }

    public function hasRole(Principal $principal, string $role): bool
    {
        return in_array($role, $principal->roles, true);
    }
}
