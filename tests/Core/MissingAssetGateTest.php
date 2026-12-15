<?php

declare(strict_types=1);

namespace Tests\Core;

use FSFramework\Core\Http\MissingAssetGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A missing static file answers 404 instead of redirecting to the home page.
 */
#[CoversClass(MissingAssetGate::class)]
final class MissingAssetGateTest extends TestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function missingAssets(): iterable
    {
        yield 'image' => ['/view/img/favicon.ico'];
        yield 'source map' => ['/view/js/bootstrap-select.min.js.map'];
        yield 'cache-busted css' => ['/view/css/x.css?v=3'];
        yield 'theme' => ['/themes/AdminLTE/img/x.PNG'];
        yield 'plugin' => ['/plugins/tarifario/View/js/x.js'];
        yield 'uploaded image' => ['/images/articulos/x.jpg'];
    }

    #[DataProvider('missingAssets')]
    public function testMissingAssetGets404(string $uri): void
    {
        $response = (new MissingAssetGate())->intercept(Request::create($uri));

        $this->assertNotNull($response);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Location'));
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function applicationRequests(): iterable
    {
        yield 'home' => ['/'];
        yield 'legacy page' => ['/index.php?page=admin_home'];
        yield 'asset name only in the query' => ['/index.php?page=x&file=/view/img/a.png'];
        yield 'route with extension' => ['/openapi.json'];
        yield 'browser probe' => ['/favicon.ico'];
        yield 'route outside asset directories' => ['/oauth/logo.png'];
        yield 'asset directory without a file' => ['/plugins/tarifario/algo'];
        yield 'post' => ['/view/img/a.png', 'POST'];
    }

    #[DataProvider('applicationRequests')]
    public function testApplicationRequestsPassThrough(string $uri, string $method = 'GET'): void
    {
        $this->assertNull((new MissingAssetGate())->intercept(Request::create($uri, $method)));
    }

    public function testWorksWhenInstalledInASubdirectory(): void
    {
        $server = ['SCRIPT_NAME' => '/erp/index.php', 'SCRIPT_FILENAME' => '/var/www/erp/index.php'];
        $request = Request::create('/erp/view/img/x.png', 'GET', [], [], [], $server);

        $this->assertSame(404, (new MissingAssetGate())->intercept($request)?->getStatusCode());
    }

    public function testIndexRunsTheGateBeforeBootingTheKernel(): void
    {
        $index = (string) file_get_contents(FS_FOLDER . '/index.php');
        $gate = strpos($index, 'MissingAssetGate())->intercept(');

        $this->assertNotFalse($gate);
        $this->assertLessThan(strpos($index, 'CoreSchemaBootstrap::ensure('), $gate);
        $this->assertLessThan(strpos($index, 'Kernel::boot()'), $gate);
    }
}
