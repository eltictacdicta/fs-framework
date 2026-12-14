<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * Los puntos de entrada públicos del SSO web (auth/*.php) son shims
 * genéricos: hacen el bootstrap y delegan en el `sso/` del primer plugin
 * activo que lo traiga. No contienen lógica de cliente ni nombran plugins.
 */
final class SsoEntrypointDelegationTest extends TestCase
{
    public function testShimsDelegateToThePluginEntrypointWithoutNamingPlugins(): void
    {
        foreach (['init-sso.php', 'callback.php'] as $file) {
            $source = (string) file_get_contents(FS_FOLDER . '/auth/' . $file);

            self::assertStringContainsString("foreach (\$GLOBALS['plugins'] as \$plugin)", $source, $file);
            self::assertStringContainsString("'/sso/" . $file . "'", $source, $file);
            self::assertStringContainsString("(require \$entry) !== false", $source, $file . ': un plugin puede ceder la petición');
            self::assertStringContainsString("define('FS_SSO_ENTRY', true)", $source, $file);
            // Ni nombres de plugin ni lógica de cliente en el núcleo público.
            self::assertDoesNotMatchRegularExpression("#plugins/[a-z_]+/(model|sso)/#", $source, $file);
            foreach (['completeWebLogin', 'startAuthorizeUrl', 'buildAuthorizeUrl', 'providerErrorMessage'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $source, $file . ': ' . $forbidden);
            }
        }
    }
}
