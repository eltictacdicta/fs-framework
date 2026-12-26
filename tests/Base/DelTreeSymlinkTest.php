<?php
declare(strict_types=1);

namespace Tests\Base;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

require_once dirname(__DIR__, 2) . '/base/fs_file_manager.php';

/**
 * Deleting a tree removes the symlinks it contains, never what they point to:
 * a linked folder used to be emptied.
 */
final class DelTreeSymlinkTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fs_del_tree_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/tree/sub', 0777, true);
        mkdir($this->dir . '/external/sub', 0777, true);
        file_put_contents($this->dir . '/tree/sub/own.txt', 'own');
        file_put_contents($this->dir . '/external/f.txt', 'original');
        file_put_contents($this->dir . '/external/sub/g.txt', 'original');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function targets(): array
    {
        $cases = [];
        foreach (['del_tree', 'del_tree_safe'] as $method) {
            $cases["$method, file"] = [$method, 'external/f.txt'];
            $cases["$method, folder"] = [$method, 'external'];
            $cases["$method, broken"] = [$method, 'missing'];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('targets')]
    public function aLinkInsideTheTreeIsRemovedWithoutTouchingItsTarget(string $method, string $target): void
    {
        symlink($this->dir . '/' . $target, $this->dir . '/tree/sub/link');

        $this->assertTrue(\fs_file_manager::$method($this->dir . '/tree'));
        $this->assertFileDoesNotExist($this->dir . '/tree');
        $this->assertExternalIntact();
    }

    #[Test]
    #[DataProvider('targets')]
    public function aLinkGivenAsTheTreeIsRemovedWithoutTouchingItsTarget(string $method, string $target): void
    {
        $link = $this->dir . '/link';
        symlink($this->dir . '/' . $target, $link);

        $this->assertTrue(\fs_file_manager::$method($link . '/'));
        $this->assertFalse(is_link($link));
        $this->assertExternalIntact();
    }

    #[Test]
    public function aBackslashInAFileNameDoesNotLeaveTheTree(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('The backslash is a separator here.');
        }
        file_put_contents($this->dir . '/tree/..\\external\\f.txt', 'own');

        $this->assertTrue(\fs_file_manager::del_tree($this->dir . '/tree'));
        $this->assertFileDoesNotExist($this->dir . '/tree');
        $this->assertExternalIntact();
    }

    private function assertExternalIntact(): void
    {
        $this->assertStringEqualsFile($this->dir . '/external/f.txt', 'original');
        $this->assertStringEqualsFile($this->dir . '/external/sub/g.txt', 'original');
    }
}
