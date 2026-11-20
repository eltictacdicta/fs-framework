<?php
/**
 * Tests para LegacyAuthBridge.
 */

namespace Tests\Security;

use FSFramework\Security\CookieSigner;
use FSFramework\Security\LegacyAuthBridge;
use FSFramework\Security\RememberMeTokens;
use Tests\Support\InMemoryRememberMeTokenStore;
use PHPUnit\Framework\TestCase;

use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class LegacyAuthBridgeTest extends TestCase
{
    private InMemoryRememberMeTokenStore $tokens;

    protected function setUp(): void
    {
        $this->tokens = new InMemoryRememberMeTokenStore();
        RememberMeTokens::setStore($this->tokens);
    }

    protected function tearDown(): void
    {
        RememberMeTokens::setStore(new \Tests\Support\InMemoryRememberMeTokenStore());
        unset($_SERVER['REQUEST_URI']);
        $_COOKIE = [];
    }

    public function testRememberMeSignatureRequiresNonEmptySignature(): void
    {
        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));

        $this->assertFalse($this->invokeIsRememberMeSignatureValid($bridge, 'demo', 'logkey', ''));
    }

    public function testRememberMeSignatureAcceptsValidSignature(): void
    {
        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));
        $signature = CookieSigner::signRememberMe('demo', 'logkey');

        $this->assertTrue($this->invokeIsRememberMeSignatureValid($bridge, 'demo', 'logkey', $signature));
    }

    public function testLegacyCookieRestoreRejectedWhenSessionNickDoesNotMatchCookieUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('user_nick', 'portal_cliente');
        $bridge = new LegacyAuthBridge($session);

        $user = $this->fakeFsUser('admin', true, 'logkeyval');

        $this->assertFalse($this->invokeIsLegacyUserEligibleForCookieRestore($bridge, $user, 'logkeyval'));
    }

    public function testLegacyCookieRestoreAllowedWhenSessionNickMatchesCookieUser(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('user_nick', 'sameuser');
        $bridge = new LegacyAuthBridge($session);

        $user = $this->fakeFsUser('sameuser', true, 'lk');
        $token = RememberMeTokens::issue($user);

        $this->assertTrue($this->invokeIsLegacyUserEligibleForCookieRestore($bridge, $user, $token));
    }

    public function testLegacyCookieRestoreAllowedWhenSessionNickEmpty(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $bridge = new LegacyAuthBridge($session);

        $user = $this->fakeFsUser('admin', true, 'lk2');
        $token = RememberMeTokens::issue($user);

        $this->assertTrue($this->invokeIsLegacyUserEligibleForCookieRestore($bridge, $user, $token));
    }

    /** The account's own log_key is no longer a remember-me credential. */
    public function testLegacyCookieRestoreRejectsTheAccountLogKey(): void
    {
        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));
        $user = $this->fakeFsUser('admin', true, 'lk3');

        $this->assertFalse($this->invokeIsLegacyUserEligibleForCookieRestore($bridge, $user, 'lk3'));
    }

    public function testResolveLegacyCookiePathUsesCurrentInstallationPath(): void
    {
        $_SERVER['REQUEST_URI'] = '/fs-framework/index.php?page=admin_home';
        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));

        $this->assertSame('/fs-framework/', $this->invokeResolveLegacyCookiePath($bridge));
    }

    public function testResolveLegacyCookiePathFallsBackToRoot(): void
    {
        $_SERVER['REQUEST_URI'] = '/index.php?page=admin_home';
        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));

        $this->assertSame('/', $this->invokeResolveLegacyCookiePath($bridge));
    }

    /**
     * A token revoked elsewhere (e.g. OIDC back-channel) ends the open session
     * on its next request, without waiting for SESSION_RECHECK.
     */
    public function testRevokedTokenEndsTheSessionBeforeTheRecheckInterval(): void
    {
        $token = 'tok-' . bin2hex(random_bytes(8));
        $session = new Session(new MockArraySessionStorage());
        $session->set('user_nick', 'ana');
        $session->set('user_logkey', $token);
        $session->set('_rm_checked_at', time());
        $bridge = new LegacyAuthBridge($session);

        $this->assertFalse($bridge->isSessionRevoked());

        RememberMeTokens::revoke('ana', $token);

        $this->assertTrue($bridge->isSessionRevoked());
    }

    /**
     * RMR-01: the account whose remember-me token is revoked is named by the
     * authenticated session, never by the unsigned `user` cookie. A different
     * cookie value must not override the session identity.
     */
    public function testResolveLegacyLogoutNickPrefersTheSessionNicknameOverTheCookie(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('user_nick', 'session-user');
        $_COOKIE['user'] = 'cookie-user';

        $bridge = new LegacyAuthBridge($session);

        $this->assertSame('session-user', $this->invokeResolveLegacyLogoutNick($bridge));
    }

    /**
     * RMR-01: with no session nickname the resolver must not fall back to the
     * unsigned cookie, otherwise an anonymous request names the account it
     * rotates (`fs_users.log_key`) and writes an audit row for.
     */
    public function testResolveLegacyLogoutNickReturnsNullWhenOnlyTheCookieIsPresent(): void
    {
        $_COOKIE['user'] = 'named-account';

        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));

        $this->assertNull(
            $this->invokeResolveLegacyLogoutNick($bridge),
            'La cookie `user` sin firmar no puede nombrar la cuenta a revocar'
        );
    }

    public function testResolveLegacyLogoutNickReturnsNullWithoutSessionOrCookie(): void
    {
        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));

        $this->assertNull($this->invokeResolveLegacyLogoutNick($bridge));
    }

    public function testClearLegacyCookiesUnsetsCookieGlobalsIncludingFsNick(): void
    {
        $_COOKIE['user'] = 'demo';
        $_COOKIE['logkey'] = 'lk';
        $_COOKIE['auth_sig'] = 'sig';
        $_COOKIE['fsNick'] = 'demo';

        $bridge = new LegacyAuthBridge(new Session(new MockArraySessionStorage()));
        $bridge->clearLegacyCookies();

        $this->assertArrayNotHasKey('user', $_COOKIE);
        $this->assertArrayNotHasKey('logkey', $_COOKIE);
        $this->assertArrayNotHasKey('auth_sig', $_COOKIE);
        $this->assertArrayNotHasKey('fsNick', $_COOKIE);
    }

    /**
     * @return object{nick: string, enabled: bool, log_key: string}
     */
    private function fakeFsUser(string $nick, bool $enabled, string $logKey): object
    {
        return (object) [
            'nick' => $nick,
            'enabled' => $enabled,
            'log_key' => $logKey,
        ];
    }

    private function invokeIsLegacyUserEligibleForCookieRestore(LegacyAuthBridge $bridge, object $user, string $logkey): bool
    {
        $method = new \ReflectionMethod(LegacyAuthBridge::class, 'isLegacyUserEligibleForCookieRestore');
        $method->setAccessible(true);

        return (bool) $method->invoke($bridge, $user, $logkey);
    }

    private function invokeIsRememberMeSignatureValid(
        LegacyAuthBridge $bridge,
        string $nick,
        string $logkey,
        string $cookieSig
    ): bool {
        $method = new \ReflectionMethod($bridge, 'isRememberMeSignatureValid');
        $method->setAccessible(true);

        return $method->invoke($bridge, $nick, $logkey, $cookieSig);
    }

    private function invokeResolveLegacyCookiePath(LegacyAuthBridge $bridge): string
    {
        $method = new \ReflectionMethod($bridge, 'resolveLegacyCookiePath');
        $method->setAccessible(true);

        return (string) $method->invoke($bridge);
    }

    private function invokeResolveLegacyLogoutNick(LegacyAuthBridge $bridge): ?string
    {
        $method = new \ReflectionMethod(LegacyAuthBridge::class, 'resolveLegacyLogoutNick');
        $method->setAccessible(true);

        return $method->invoke($bridge);
    }
}