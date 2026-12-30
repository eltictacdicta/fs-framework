<?php
/**
 * Tests para las funciones globales en base/fs_functions.php
 */

namespace Tests\Base;

use PHPUnit\Framework\TestCase;

class FsFunctionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once FS_FOLDER . '/base/fs_functions.php';
    }

    // =====================================================================
    // fs_normalize_plugin_version()
    // =====================================================================

    public function testFsNormalizePluginVersionPadsSegments(): void
    {
        $this->assertSame('1.0.0', fs_normalize_plugin_version('1'));
        $this->assertSame('1.1.0', fs_normalize_plugin_version('1.1'));
        $this->assertSame('1.1.1', fs_normalize_plugin_version('1.1.1'));
        $this->assertSame('0.14.0', fs_normalize_plugin_version('v0.14.0'));
        $this->assertSame('1.2.0', fs_normalize_plugin_version('release-1.2'));
    }

    // =====================================================================
    // bround() — Redondeo bancario
    // =====================================================================

    public function testBroundBasicRounding(): void
    {
        $this->assertSame(1.24, bround(1.235, 2));  // Se redondea hacia arriba
        $this->assertSame(1.24, bround(1.245, 2));  // .5 con dígito par -> abajo (banker's)
        $this->assertSame(1.26, bround(1.255, 2));  // .5 con dígito impar -> arriba
    }

    public function testBroundZero(): void
    {
        $this->assertSame(0.0, bround(0.0, 2));
    }

    public function testBroundNegativeValues(): void
    {
        $result = bround(-1.235, 2);
        $this->assertSame(-1.24, $result);
    }

    public function testBroundNoPrecision(): void
    {
        $this->assertSame(3.14, bround(3.14159, 2));
    }

    public function testBroundHighPrecision(): void
    {
        $this->assertSame(3.14159, bround(3.14159, 5));
    }

    // =====================================================================
    // fs_fix_html() — Inversa de no_html()
    // =====================================================================

    public function testFsFixHtmlRestoresAngleBrackets(): void
    {
        $this->assertSame('<b>bold</b>', fs_fix_html('&lt;b&gt;bold&lt;/b&gt;'));
    }

    public function testFsFixHtmlRestoresQuotes(): void
    {
        // &quot; se convierte a comilla doble, &#39; a comilla simple
        $this->assertSame('"hello"', fs_fix_html('&quot;hello&quot;'));
        $this->assertSame("'hello'", fs_fix_html('&#39;hello&#39;'));
    }

    public function testFsFixHtmlTrims(): void
    {
        $this->assertSame('hello', fs_fix_html('  hello  '));
    }

    // =====================================================================
    // fs_is_absolute_path()
    // =====================================================================

    public function testFsIsAbsolutePathUnix(): void
    {
        $this->assertTrue(fs_is_absolute_path('/var/www/controller/foo.php'));
        $this->assertFalse(fs_is_absolute_path('controller/foo.php'));
    }

    public function testFsIsAbsolutePathWindowsDrive(): void
    {
        $this->assertTrue(fs_is_absolute_path('C:\\apps\\controller\\foo.php'));
        $this->assertTrue(fs_is_absolute_path('D:/apps/controller/foo.php'));
        $this->assertFalse(fs_is_absolute_path(''));
        $this->assertFalse(fs_is_absolute_path('C:'));
        $this->assertFalse(fs_is_absolute_path('relative\\path'));
    }

    public function testNormalizeUrlTrimsTrailingWhitespace(): void
    {
        $url = "https://github.com/eltictacdicta/facturacion_base/archive/master.zip \n";

        $this->assertSame(
            'https://github.com/eltictacdicta/facturacion_base/archive/master.zip',
            fs_normalize_url($url)
        );
    }

    public function testNormalizeUrlDecodesHtmlEntitiesAndSpaces(): void
    {
        $url = 'https://example.com/download?foo=1&amp;bar=two words';

        $this->assertSame(
            'https://example.com/download?foo=1&bar=two%20words',
            fs_normalize_url($url)
        );
    }

    // =====================================================================
    // fs_parse_github_release_version()
    // =====================================================================

    public function testParseGithubReleaseVersionStripsVPrefix(): void
    {
        $json = json_encode(['tag_name' => 'v0.12.0'], JSON_THROW_ON_ERROR);

        $this->assertSame('0.12.0', fs_parse_github_release_version($json));
    }

    public function testParseGithubReleaseVersionWithoutPrefix(): void
    {
        $json = json_encode(['tag_name' => '0.11.3'], JSON_THROW_ON_ERROR);

        $this->assertSame('0.11.3', fs_parse_github_release_version($json));
    }

    public function testParseGithubReleaseVersionReturnsNullForInvalidJson(): void
    {
        $this->assertNull(fs_parse_github_release_version('not-json'));
        $this->assertNull(fs_parse_github_release_version('{"name":"Release"}'));
    }

    public function testFsGetIpReturnsFirstValidForwardedIp(): void
    {
        // X-Forwarded-For debe ser IGNORADO cuando no hay proxies confiables
        // (FS_TRUSTED_PROXIES no configurado). El bug que este test codificaba
        // (devolver 203.0.113.10) permitía a un atacante falsificar su IP en
        // los logs de auditoría. Ver tests/Security/LoginThrottleProxyTest.php
        // para el escenario completo N2.2/N3.1.
        $_SERVER['HTTP_X_FORWARDED_FOR'] = 'bad-ip, 203.0.113.10, 198.51.100.20';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $this->assertSame('127.0.0.1', fs_get_ip());

        unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR']);
    }

    public function testFsGetIpFallsBackWhenForwardedHeaderIsInvalid(): void
    {
        $_SERVER['HTTP_X_REAL_IP'] = 'definitely-not-an-ip';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $this->assertSame('127.0.0.1', fs_get_ip());

        unset($_SERVER['HTTP_X_REAL_IP'], $_SERVER['REMOTE_ADDR']);
    }

    // =====================================================================
    // fs_is_local_ip()
    // =====================================================================

    public function testLocalIpLoopback(): void
    {
        $this->assertTrue(fs_is_local_ip('127.0.0.1'));
        $this->assertTrue(fs_is_local_ip('::1'));
        $this->assertTrue(fs_is_local_ip('localhost'));
    }

    public function testLocalIpPrivateRanges(): void
    {
        $this->assertTrue(fs_is_local_ip('10.0.0.1'));
        $this->assertTrue(fs_is_local_ip('10.255.255.255'));
        $this->assertTrue(fs_is_local_ip('192.168.1.1'));
        $this->assertTrue(fs_is_local_ip('192.168.0.100'));
        $this->assertTrue(fs_is_local_ip('172.16.0.1'));
        $this->assertTrue(fs_is_local_ip('172.31.255.255'));
    }

    public function testLocalIpPublicAddresses(): void
    {
        $this->assertFalse(fs_is_local_ip('8.8.8.8'));
        $this->assertFalse(fs_is_local_ip('1.1.1.1'));
        $this->assertFalse(fs_is_local_ip('203.0.113.1'));
    }

    public function testLocalIpBorderCases172(): void
    {
        // 172.15.x.x no es privado
        $this->assertFalse(fs_is_local_ip('172.15.0.1'));
        // 172.32.x.x no es privado
        $this->assertFalse(fs_is_local_ip('172.32.0.1'));
    }

    // =====================================================================
    // fs_get_max_file_upload()
    // =====================================================================

    public function testGetMaxFileUploadReturnsPositiveInt(): void
    {
        $max = fs_get_max_file_upload();
        $this->assertGreaterThan(0, $max);
    }

    public function testRequirePhpModelsFromDirectoryLoadsEachPhpFileOnce(): void
    {
        $directory = sys_get_temp_dir() . '/fs-models-test-' . uniqid('', true);
        mkdir($directory);
        file_put_contents($directory . '/demo_model.php', '<?php /* test stub */');

        $previousModels = $GLOBALS['models'] ?? [];
        $GLOBALS['models'] = [];

        try {
            require_php_models_from_directory($directory);
            require_php_models_from_directory($directory);

            $this->assertSame(['demo_model.php'], $GLOBALS['models']);
        } finally {
            unlink($directory . '/demo_model.php');
            rmdir($directory);
            $GLOBALS['models'] = $previousModels;
        }
    }

    public function testFsCurlCaBundleLocalPathUsesFsFolder(): void
    {
        $path = fs_curl_ca_bundle_local_path();

        $this->assertStringEndsWith('/base/cacert.pem', $path);
        $this->assertStringStartsWith(FS_FOLDER, $path);
    }

    public function testFsCurlCaBundleIsFreshWhenFileIsRecent(): void
    {
        $tmpFile = sys_get_temp_dir() . '/cacert-test-' . uniqid('', true) . '.pem';
        file_put_contents($tmpFile, '-----BEGIN CERTIFICATE-----\ntest');

        try {
            $this->assertTrue(fs_curl_ca_bundle_is_fresh($tmpFile, 90));
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFsCurlIsValidPemBundleDetectsCertificateHeader(): void
    {
        $tmpFile = sys_get_temp_dir() . '/cacert-test-' . uniqid('', true) . '.pem';
        file_put_contents($tmpFile, "-----BEGIN CERTIFICATE-----\nMIIB");

        try {
            $this->assertTrue(fs_curl_is_valid_pem_bundle($tmpFile));
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFsCurlIsValidPemBundleRejectsInvalidContent(): void
    {
        $tmpFile = sys_get_temp_dir() . '/cacert-test-' . uniqid('', true) . '.pem';
        file_put_contents($tmpFile, 'not a pem bundle');

        try {
            $this->assertFalse(fs_curl_is_valid_pem_bundle($tmpFile));
        } finally {
            unlink($tmpFile);
        }
    }

    // =====================================================================
    // Redirecciones autenticadas (token de GitHub)
    // =====================================================================

    public function testAuthRedirectKeepsTokenOnlyOnTheSameHost(): void
    {
        $from = 'https://api.github.com/repos/a/b/zipball';

        $this->assertSame('tok', fs_auth_redirect_token($from, 'https://API.github.com:443/otra', 'tok'));
        $this->assertSame('', fs_auth_redirect_token($from, 'https://codeload.github.com/a/b', 'tok'));
        $this->assertSame('', fs_auth_redirect_token($from, 'https://api.github.com.evil.test/', 'tok'));
        $this->assertSame('', fs_auth_redirect_token($from, 'https://api.github.com:8443/', 'tok'));
        $this->assertStringNotContainsString('Authorization', implode("\n", fs_github_headers('')));
    }

    public function testAuthRedirectRefusesNonHttpsTargets(): void
    {
        foreach (['http://api.github.com/', 'file:///etc/passwd', '', '/relativa'] as $target) {
            $this->assertNull(fs_auth_redirect_token('https://api.github.com/', $target, 'tok'));
        }
    }

    public function testPluginListIgnoresNamesThatLeaveThePluginsFolder(): void
    {
        $root = sys_get_temp_dir() . '/fs_config2_' . bin2hex(random_bytes(4));
        mkdir($root . '/plugins/bueno', 0755, true);
        mkdir($root . '/tmp');
        file_put_contents($root . '/functions.php', '<?php echo "FUERA";');
        file_put_contents($root . '/tmp/enabled_plugins.list', 'bueno,..,,.,../plugins/bueno,bueno/../bueno');

        try {
            $code = 'chdir(' . var_export($root, true) . ');'
                . 'define("FS_FOLDER", ' . var_export($root, true) . '); define("FS_TMP_NAME", ""); define("FS_MYDOCS", "");'
                . 'include ' . var_export(FS_FOLDER . '/base/config2.php', true) . ';'
                . 'echo "|", json_encode($GLOBALS["plugins"]);';
            $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($code) . ' 2>/dev/null');

            $this->assertStringEndsWith('|["bueno"]', $output);
            $this->assertStringNotContainsString('FUERA', $output);
        } finally {
            unlink($root . '/tmp/enabled_plugins.list');
            unlink($root . '/functions.php');
            rmdir($root . '/plugins/bueno');
            rmdir($root . '/plugins');
            rmdir($root . '/tmp');
            rmdir($root);
        }
    }
}
