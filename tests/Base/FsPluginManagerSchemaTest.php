<?php

declare(strict_types=1);

namespace Tests\Base;

use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_plugin_manager.php';

final class FsPluginManagerSchemaTest extends TestCase
{
    public function testApplyPluginSchemaUpdatesReturnsSuccessWhenPluginHasNoTableDefinitions(): void
    {
        $manager = new \fs_plugin_manager();
        $result = $manager->applyPluginSchemaUpdates('plugin_inexistente_schema_test_xyz');

        $this->assertTrue($result['success']);
        $this->assertSame([], $result['changes']);
        $this->assertSame([], $result['errors']);
    }

    public function testDescriptionHtmlBecomesPlainTextWithLineBreaks(): void
    {
        $toText = new \ReflectionMethod(\fs_plugin_manager::class, 'descriptionToText');

        $this->assertSame(
            "Genera datos de prueba y más.\nLicencia LGPL 3\nAccesible desde: Admin > FSDK",
            $toText->invoke(null, "Genera datos\nde prueba y más.<br/>\nLicencia LGPL 3<br/>\n<b>Accesible desde</b>: Admin &gt; FSDK")
        );
        $this->assertSame('Texto normal', $toText->invoke(null, "Texto normal\n"));
    }

    /** Nombres inexistentes a propósito: si la validación fallara no habría nada que borrar. */
    public function testRemoveRejectsNamesOutsideThePluginsFolder(): void
    {
        $manager = new \fs_plugin_manager();
        $log = new \fs_core_log();

        foreach (['../no-existe-' . uniqid(), 'no-existe\\x', "no-existe\0x"] as $name) {
            $log->clean_errors();
            $this->assertFalse($manager->remove($name));
            $this->assertSame(['Nombre de plugin no válido.'], $log->get_errors());
        }
    }
}
