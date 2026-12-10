<?php

declare(strict_types=1);

namespace Tests\Core;

use FSFramework\Core\Plugin\PluginIntegrityReviewer;
use PHPUnit\Framework\TestCase;

final class PluginIntegrityReviewerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/fs_integrity_' . uniqid('', true);
        mkdir($this->root . '/model/table', 0777, true);
        mkdir($this->root . '/plugins/rev_ok/model/table', 0777, true);
        if (!class_exists('FSFramework\\Plugins\\rev_ok\\Init', false)) {
            class_alias(ReviewerInitWithWarnings::class, 'FSFramework\\Plugins\\rev_ok\\Init');
            class_alias(ReviewerInitThatThrows::class, 'FSFramework\\Plugins\\rev_boom\\Init');
        }
    }

    protected function tearDown(): void
    {
        foreach (['/plugins/rev_ok/model/table', '/plugins/rev_ok/model', '/plugins/rev_ok', '/plugins', '/model/table', '/model', ''] as $d) {
            @rmdir($this->root . $d);
        }
    }

    public function testCollectsSchemaFromCoreAndActivePluginsAndDataFromInitRevisar(): void
    {
        $seen = [];
        $pending = function (string $dir) use (&$seen): array {
            $seen[] = substr($dir, strlen($this->root));

            return [['tabla' => 't', 'mensaje' => 'Falta la tabla', 'sql' => '']];
        };

        // rev_sin_dir no tiene model/table: no se revisa su esquema.
        $items = PluginIntegrityReviewer::review(['rev_ok'], $this->root, $pending);

        $this->assertSame(['/model/table', '/plugins/rev_ok/model/table'], $seen);
        $this->assertSame(
            [['núcleo', 'esquema'], ['rev_ok', 'esquema'], ['rev_ok', 'datos']],
            array_map(static fn (array $i): array => [$i['origen'], $i['tipo']], $items)
        );
        $this->assertSame('3 piezas huérfanas', $items[2]['mensaje']);
    }

    public function testInitRevisarFailureIsReportedNotThrown(): void
    {
        $items = PluginIntegrityReviewer::review(['rev_boom'], $this->root, static fn (): array => []);

        $this->assertCount(1, $items);
        $this->assertSame('rev_boom', $items[0]['origen']);
        $this->assertStringStartsWith('No se pudo revisar: ', $items[0]['mensaje']);
    }
}

final class ReviewerInitWithWarnings
{
    /** @return list<string> */
    public static function revisar(): array
    {
        return ['3 piezas huérfanas'];
    }
}

final class ReviewerInitThatThrows
{
    /** @return list<string> */
    public static function revisar(): array
    {
        throw new \RuntimeException('sin BD');
    }
}
