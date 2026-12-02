<?php

declare(strict_types=1);

namespace Tests\Base;

use FSFramework\Cache\CacheManager;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_cache.php';

/**
 * The legacy fs_cache bridge accepts free-form keys (search terms, etc.), but
 * PSR-6 forbids "{}()/\@:". Those keys must not blow up with a 500.
 */
final class FsCacheKeyTest extends TestCase
{
    protected function setUp(): void
    {
        CacheManager::reset();
    }

    public function testKeyWithReservedCharactersRoundTrips(): void
    {
        $cache = new \fs_cache();
        $key = 'articulos_search_olimpo mueble 1p/3cajones 80x58x81';

        $this->assertTrue($cache->set($key, ['a' => 1], 60));
        $this->assertSame(['a' => 1], $cache->get_array($key));
        $this->assertTrue($cache->delete($key));
        $this->assertSame([], $cache->get_array($key));
    }

    public function testDistinctReservedKeysDoNotCollide(): void
    {
        $cache = new \fs_cache();
        $cache->set('k_a/b', ['x'], 60);
        $cache->set('k_a:b', ['y'], 60);

        $this->assertSame(['x'], $cache->get_array('k_a/b'));
        $this->assertSame(['y'], $cache->get_array('k_a:b'));
        $cache->delete_multi(['k_a/b', 'k_a:b']);
        $this->assertSame([], $cache->get_array('k_a/b'));
    }

    public function testPlainKeysAreKeptUntouched(): void
    {
        $cache = new \fs_cache();
        $cache->set('plain_key-1.x', ['ok'], 60);

        $this->assertSame(['ok'], CacheManager::getInstance()->getItem('plain_key-1.x'));
        $cache->delete('plain_key-1.x');
    }
}
