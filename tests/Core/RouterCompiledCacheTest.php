<?php

declare(strict_types=1);

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace Tests\Core;

use FSFramework\Core\Router;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;

/**
 * The route cache is compiled plain data (Symfony's compiled matcher and
 * generator arrays), never an executable unserialize() payload.
 */
final class RouterCompiledCacheTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/fsframework_router_cache_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0755, true);
        mkdir($this->root . '/tmp', 0755, true);
        file_put_contents($this->root . '/config/routes.php', <<<'PHP'
<?php

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return function (RoutingConfigurator $routes): void {
    $routes->add('demo_show', '/demo/{id}')
        ->controller('Demo\\Controller::show')
        ->requirements(['id' => '\d+'])
        ->methods(['GET']);
    $routes->add('demo_home', '/demo')
        ->controller('Demo\\Controller::home');
};
PHP);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    #[Test]
    public function firstRequestWritesACompiledPlainDataCache(): void
    {
        $router = new Router($this->root);
        self::assertNotNull($router->match(Request::create('/demo/1')));

        $file = $this->cacheFile();
        self::assertFileExists($file);

        $content = (string) file_get_contents($file);
        self::assertStringNotContainsString('<?php', $content, 'The cache must be data, never executable PHP');
        self::assertStringNotContainsString('unserialize', $content);

        $data = $this->readCache();
        self::assertArrayHasKey('matcher', $data);
        self::assertArrayHasKey('generator', $data);
        self::assertArrayHasKey('demo_show', $data['generator']);
    }

    #[Test]
    public function cachedRouterMatchesAndGeneratesLikeTheFreshOne(): void
    {
        $fresh = new Router($this->root);
        $cached = new Router($this->root);

        $compiled = (new \ReflectionProperty(Router::class, 'compiledMatcher'))->getValue($cached);
        self::assertIsArray($compiled, 'The second router must be served from the compiled cache');
        self::assertNull((new \ReflectionProperty(Router::class, 'routes'))->getValue($cached));

        foreach ([$fresh, $cached] as $router) {
            $params = $router->match(Request::create('/demo/42'));
            self::assertNotNull($params);
            self::assertSame('demo_show', $params['_route']);
            self::assertSame('42', $params['id']);
            self::assertSame('Demo\\Controller::show', $params['_controller']);

            self::assertNull($router->match(Request::create('/demo/abc')));
            self::assertSame('/demo/7', $router->generate('demo_show', ['id' => 7]));
        }

        $this->expectException(MethodNotAllowedException::class);
        $cached->match(Request::create('/demo/42', 'POST'));
    }

    #[Test]
    public function getRoutesStillReturnsTheFullCollectionWhenServedFromCache(): void
    {
        $this->warmCache();
        $cached = new Router($this->root);

        self::assertNotNull($cached->getRoutes()->get('demo_show'));
        self::assertNotNull($cached->getRoutes()->get('demo_home'));
    }

    #[Test]
    public function aStaleOrTamperedCacheIsDiscardedAndRebuilt(): void
    {
        file_put_contents(
            $this->cacheFile(),
            json_encode(['version' => 1, 'fingerprint' => 'bogus', 'matcher' => [], 'generator' => []])
        );

        $router = new Router($this->root);

        $params = $router->match(Request::create('/demo/1'));
        self::assertNotNull($params);
        self::assertSame('demo_show', $params['_route']);

        self::assertNotSame('bogus', $this->readCache()['fingerprint']);
    }

    #[Test]
    public function aCorruptedCacheIsDiscardedAndRebuilt(): void
    {
        file_put_contents($this->cacheFile(), '{not json');

        $router = new Router($this->root);

        self::assertNotNull($router->match(Request::create('/demo/1')));
        self::assertIsArray($this->readCache()['matcher']);
    }

    #[Test]
    public function legacySerializedCacheFilesAreRemoved(): void
    {
        file_put_contents($this->root . '/tmp/routes_cache.php', "<?php\nreturn unserialize(base64_decode(''));\n");
        file_put_contents($this->root . '/tmp/routes_cache.sig', 'x');

        $this->warmCache();

        self::assertFileDoesNotExist($this->root . '/tmp/routes_cache.php');
        self::assertFileDoesNotExist($this->root . '/tmp/routes_cache.sig');
    }

    private function cacheFile(): string
    {
        return $this->root . '/tmp/routes_compiled.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function readCache(): array
    {
        $data = json_decode((string) file_get_contents($this->cacheFile()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * Builds the routes once so the compiled cache exists on disk.
     */
    private function warmCache(): void
    {
        $router = new Router($this->root);
        self::assertNotNull($router->match(Request::create('/demo/1')), 'The warm-up router must resolve the demo route');
        self::assertFileExists($this->cacheFile());
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
