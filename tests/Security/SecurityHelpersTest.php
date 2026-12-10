<?php

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 * Copyright (C) 2013-2020 Carlos Garcia Gomez <neorazorx@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace Tests\Security;

use FSFramework\Security\CookieSigner;
use FSFramework\Security\SafeRedirect;
use FSFramework\Security\SecurityHeaders;
use FSFramework\Security\UserAdapter;
use PHPUnit\Framework\TestCase;

class SecurityHelpersTest extends TestCase
{
    protected function tearDown(): void
    {
        SafeRedirect::clearAllowedHosts();
        unset($_REQUEST['redirect'], $_SERVER['HTTP_HOST']);
        parent::tearDown();
    }

    public function testCspFormActionDefaultsToSelf(): void
    {
        $policy = SecurityHeaders::contentSecurityPolicy();

        if ($policy === '') {
            $this->markTestSkipped('CSP disabled via FS_DISABLE_CSP.');
        }

        $this->assertStringContainsString("form-action 'self'", $policy);
        $this->assertStringNotContainsString('form-action *', $policy);
    }

    public function testCookieSignerSignsAndVerifiesRememberMePayloads(): void
    {
        $signature = CookieSigner::signRememberMe('demo', 'log-key');

        $this->assertSame('auth_sig', CookieSigner::SIGNATURE_COOKIE);
        $this->assertNotSame('', $signature);
        $this->assertTrue(CookieSigner::verifyRememberMe('demo', 'log-key', $signature));
        $this->assertFalse(CookieSigner::verifyRememberMe('demo', 'other', $signature));
        $this->assertFalse(CookieSigner::verifyRememberMe('demo', 'log-key', ''));
    }

    public function testSafeRedirectManagesAllowedHostsAndSanitizesUrls(): void
    {
        $baseUrl = defined('FS_BASE_URL') ? (string) FS_BASE_URL : 'https://app.local';
        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        $_SERVER['HTTP_HOST'] = $baseHost;

        SafeRedirect::addAllowedHosts(['trusted.example', 'trusted.example', 'cdn.example']);

        $this->assertSame(['trusted.example', 'cdn.example'], SafeRedirect::getAllowedHosts());
        $this->assertSame('ventas/lista?foo=1', SafeRedirect::validate('../ventas/lista?foo=1'));
        $this->assertSame('index.php', SafeRedirect::validate('javascript:alert(1)'));
        $this->assertSame('https://trusted.example/path', SafeRedirect::validate('https://trusted.example/path'));

        $_REQUEST['redirect'] = 'https://sub.' . $baseHost . '/dashboard';
        $this->assertSame('https://sub.' . $baseHost . '/dashboard', SafeRedirect::getFromRequest());

        SafeRedirect::clearAllowedHosts();
        $this->assertSame([], SafeRedirect::getAllowedHosts());
    }

    public function testSafeRedirectRejectsBackslashUserinfoAndProtocolRelativeTargets(): void
    {
        $baseUrl = defined('FS_BASE_URL') ? (string) FS_BASE_URL : 'https://app.local';
        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        $_SERVER['HTTP_HOST'] = $baseHost;

        $fallback = 'index.php';

        // Raw backslash: WHATWG browsers normalize "\" to "/" (visiting
        // evil.example) while PHP parse_url() reads it as userinfo (host looks
        // like the trusted one). The redirect must fall back.
        $this->assertSame($fallback, SafeRedirect::validate(
            'https://evil.example\\@app.example.test/dashboard/x',
            $fallback
        ));
        $this->assertSame($fallback, SafeRedirect::validate(
            'HTTPS://EVIL.EXAMPLE\\@app.example.test/dashboard/x',
            $fallback
        ));

        // Userinfo present: a redirect target has no legitimate need for it.
        $this->assertSame($fallback, SafeRedirect::validate(
            'https://user:pass@app.example.test/profile',
            $fallback
        ));

        // Protocol-relative targets and genuinely foreign hosts stay rejected.
        $this->assertSame($fallback, SafeRedirect::validate('//evil.example/dashboard/x', $fallback));
        $this->assertSame($fallback, SafeRedirect::validate('https://evil.example/dashboard/x', $fallback));

        // Accepted targets must keep working.
        $this->assertSame('/account', SafeRedirect::validate('/account', $fallback));
        $this->assertSame('index.php?page=home', SafeRedirect::validate('index.php?page=home', $fallback));

        $sameHostUrl = 'https://' . $baseHost . '/account';
        $this->assertSame($sameHostUrl, SafeRedirect::validate($sameHostUrl, $fallback));
    }

    /**
     * Locks the explicit-port branch of reconstructAbsoluteUrl().
     *
     * parse_url() keeps the port in its own component, so isAllowedHost() must
     * match on the host ALONE and the rebuilt Location must carry the port the
     * caller asked for. There was no port coverage at all before this test, and
     * the dead `is_int($parts['port'])` guard was removed from that branch.
     */
    public function testSafeRedirectPreservesExplicitPortWhenRebuildingAbsoluteUrls(): void
    {
        $baseUrl = defined('FS_BASE_URL') ? (string) FS_BASE_URL : 'https://app.local';
        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        $_SERVER['HTTP_HOST'] = $baseHost;

        $fallback = 'index.php';

        // An allow-listed host matches on the host alone: the entry does NOT
        // need to repeat the port, and the port survives the rebuild untouched.
        SafeRedirect::addAllowedHosts(['trusted.example']);

        $this->assertSame(
            'https://trusted.example:8443/dashboard?x=1',
            SafeRedirect::validate('https://trusted.example:8443/dashboard?x=1', $fallback)
        );

        // Same host, non-default port: the realistic dev/staging shape.
        $sameHostWithPort = 'https://' . $baseHost . ':8443/account';
        $this->assertSame($sameHostWithPort, SafeRedirect::validate($sameHostWithPort, $fallback));

        // A port with no path must not invent one.
        $this->assertSame(
            'https://trusted.example:8443',
            SafeRedirect::validate('https://trusted.example:8443', $fallback)
        );

        // Anti-regression: a port must never become a way past the allow-list.
        $this->assertSame($fallback, SafeRedirect::validate('https://evil.example:8443/dashboard', $fallback));
        $this->assertSame($fallback, SafeRedirect::validate('https://trusted.example.evil.example:8443/x', $fallback));
    }

    /**
     * Browsers put a non-default port in the Host header, so the host
     * comparison has to strip it while the redirect target keeps it.
     */
    public function testSafeRedirectTreatsHostHeaderWithPortAsTheSameHost(): void
    {
        $baseUrl = defined('FS_BASE_URL') ? (string) FS_BASE_URL : 'https://app.local';
        $baseHost = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        $_SERVER['HTTP_HOST'] = $baseHost . ':8443';

        $fallback = 'index.php';
        $target = 'https://' . $baseHost . ':8443/account';

        $this->assertSame($target, SafeRedirect::validate($target, $fallback));
        $this->assertSame($fallback, SafeRedirect::validate('https://evil.example:8443/account', $fallback));
    }

    public function testSafeRedirectFallsBackTo302ForInvalidHttpStatusCodes(): void
    {
        $this->assertSame(302, SafeRedirect::resolveRedirectHttpStatusCode(299));
        $this->assertSame(307, SafeRedirect::resolveRedirectHttpStatusCode(307));
        $this->assertSame(302, SafeRedirect::resolveRedirectHttpStatusCode(999));
    }

    public function testUserAdapterExposesLegacyUserCapabilities(): void
    {
        $legacyUser = new class() {
            public string $nick = 'admin';
            public bool $admin = false;
            public bool $enabled = true;
            public bool $logged_on = true;
            public string $password = 'hash';
            public string $email = 'admin@example.com';
            public string $codagente = 'AG01';
            public string $fs_page = 'admin_home';
            public string $last_ip = '127.0.0.1';

            public function get_accesses(): array
            {
                return [(object) ['fs_page' => 'ventas', 'allow_delete' => true]];
            }

            public function have_access_to(string $pageName): bool
            {
                return $pageName === 'ventas';
            }

            public function show_last_login(): string
            {
                return '2026-04-19 10:00:00';
            }

            public function greet(string $name): string
            {
                return 'Hola ' . $name;
            }
        };

        $adapter = new UserAdapter($legacyUser);

        $this->assertSame($legacyUser, $adapter->getLegacyUser());
        $this->assertSame('admin', $adapter->getUserIdentifier());
        $this->assertSame('hash', $adapter->getPassword());
        $this->assertTrue($adapter->isEnabled());
        $this->assertTrue($adapter->isLoggedIn());
        $this->assertTrue($adapter->hasAccessTo('ventas'));
        $this->assertTrue($adapter->canDeleteIn('ventas'));
        $this->assertSame('admin@example.com', $adapter->getEmail());
        $this->assertSame('AG01', $adapter->getCodAgente());
        $this->assertSame('admin_home', $adapter->getHomePage());
        $this->assertSame('127.0.0.1', $adapter->getLastIp());
        $this->assertSame('2026-04-19 10:00:00', $adapter->getLastLogin());
        $this->assertContains('ROLE_PAGE_VENTAS', $adapter->getRoles());
        $this->assertContains('ROLE_DELETE_VENTAS', $adapter->getRoles());
        $this->assertSame('admin@example.com', $adapter->__get('email'));
        $this->assertTrue($adapter->__isset('email'));
        $this->assertSame('Hola FS', $adapter->__call('greet', ['FS']));
        $this->assertTrue($adapter->isEqualTo(new UserAdapter($legacyUser)));
    }

    #[\PHPUnit\Framework\Attributes\Group('database')]
    public function testUserAdapterCanBeCreatedFromLegacyNickLookup(): void
    {
        \Tests\Support\DatabaseAvailability::requireOrSkip();
        $this->loadLegacyUserModel();

        $nick = 'adapter' . substr(bin2hex(random_bytes(4)), 0, 5);
        $user = new \fs_user();
        $user->nick = $nick;
        $user->email = $nick . '@example.test';
        $user->enabled = true;
        $user->admin = false;

        if (!$user->set_password('AdapterTest123')) {
            $this->markTestSkipped('Could not prepare legacy user fixture password.');
        }

        if (!$user->save()) {
            $this->markTestSkipped('Could not persist legacy user fixture.');
        }

        try {
            $adapter = UserAdapter::fromNick($nick);

            $this->assertInstanceOf(UserAdapter::class, $adapter);
            $this->assertSame($nick, $adapter->getUserIdentifier());
            $this->assertNull(UserAdapter::fromNick('missing'));
        } finally {
            $persistedUser = (new \fs_user())->get($nick);
            if ($persistedUser) {
                $persistedUser->delete();
            }
        }
    }

    private function loadLegacyUserModel(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/model/fs_user.php';
    }
}
