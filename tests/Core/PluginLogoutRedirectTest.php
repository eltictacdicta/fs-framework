<?php

declare(strict_types=1);

namespace Tests\Core;

use FSFramework\Core\Plugins;
use PHPUnit\Framework\TestCase;

final class PluginLogoutRedirectTest extends TestCase
{
    private mixed $plugins = null;

    protected function setUp(): void
    {
        $this->plugins = $GLOBALS['plugins'] ?? null;
        $GLOBALS['plugins'] = ['sso_plugin'];
        Plugins::resetRuntimeState();
    }

    protected function tearDown(): void
    {
        $GLOBALS['plugins'] = $this->plugins;
        Plugins::resetRuntimeState();
    }

    public function testNoPluginKeepsTheLocalLogout(): void
    {
        self::assertNull(Plugins::pluginLogoutUrl());
    }

    public function testOnlyEnabledPluginsAndLocalPathsAreHonoured(): void
    {
        Plugins::registerLogoutRedirect('no_such_plugin', '/x/logout');
        self::assertNull(Plugins::getLogoutRedirect(), 'disabled plugin');

        Plugins::registerLogoutRedirect('sso_plugin', 'https://evil.test/logout');
        self::assertNull(Plugins::getLogoutRedirect(), 'absolute URL rejected');

        Plugins::registerLogoutRedirect('sso_plugin', '/x/logout');
        self::assertSame('/x/logout', Plugins::getLogoutRedirect());
        self::assertMatchesRegularExpression('#/x/logout\?token=[^&]+$#', (string) Plugins::pluginLogoutUrl());
    }
}
