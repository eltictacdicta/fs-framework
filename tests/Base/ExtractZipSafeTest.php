<?php
declare(strict_types=1);

namespace Tests\Base;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/base/fs_file_manager.php';

final class ExtractZipSafeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }

        $this->dir = sys_get_temp_dir() . '/fs_zip_safe_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/out', 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            \fs_file_manager::del_tree($this->dir);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeNames(): array
    {
        return [
            'parent' => ['../evil.php'],
            'nested parent' => ['plugin/../../evil.php'],
            'trailing parent' => ['plugin/..'],
            'backslash parent' => ['plugin\\..\\evil.php'],
            'unix absolute' => ['/etc/evil'],
            'windows absolute' => ['C:\\evil.php'],
            'unc' => ['\\\\host\\evil.php'],
        ];
    }

    #[Test]
    #[DataProvider('unsafeNames')]
    public function rejectsUnsafeEntryAndExtractsNothing(string $name): void
    {
        $this->assertFalse($this->extract(['plugin/ok.php' => 'ok', $name => 'x']));
        $this->assertSame(['.', '..'], scandir($this->dir . '/out'));
    }

    #[Test]
    public function rejectsSymlinks(): void
    {
        $this->assertFalse($this->extract(['plugin/link' => '/etc/passwd'], 'plugin/link'));
    }

    #[Test]
    public function neverWritesThroughASymlinkOfTheDestination(): void
    {
        mkdir($this->dir . '/external');
        file_put_contents($this->dir . '/external/f.txt', 'original');
        mkdir($this->dir . '/out/plugin');
        symlink($this->dir . '/external', $this->dir . '/out/plugin/folder');
        symlink($this->dir . '/external/f.txt', $this->dir . '/out/plugin/f.txt');

        $this->assertFalse($this->extract(['plugin/folder/evil.php' => 'x']));
        $this->assertFalse($this->extract(['plugin/f.txt' => 'overwritten']));

        $this->assertFileDoesNotExist($this->dir . '/external/evil.php');
        $this->assertStringEqualsFile($this->dir . '/external/f.txt', 'original');
    }

    #[Test]
    public function theDestinationItselfMayBeASymlink(): void
    {
        symlink($this->dir . '/out', $this->dir . '/shared');

        $this->assertTrue($this->extract(['plugin/a.php' => 'ok'], null, 'shared'));
        $this->assertFileExists($this->dir . '/out/plugin/a.php');
    }

    #[Test]
    public function extractsRegularFilesWithDotsInTheName(): void
    {
        $this->assertTrue($this->extract(['plugin/v1..2/a.php' => 'ok']));
        $this->assertFileExists($this->dir . '/out/plugin/v1..2/a.php');
    }

    /**
     * @param array<string, string> $entries
     */
    private function extract(array $entries, ?string $symlink = null, string $destination = 'out'): bool
    {
        $path = $this->dir . '/t.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($symlink !== null) {
            $zip->setExternalAttributesName($symlink, \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $zip->close();

        return \fs_file_manager::extract_zip_safe($path, $this->dir . '/' . $destination);
    }
}
