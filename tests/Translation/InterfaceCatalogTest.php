<?php

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace Tests\Translation;

use FSFramework\Cache\CacheManager;
use FSFramework\Translation\FSTranslator;
use FSFramework\Translation\InterfaceCatalog;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/model/fs_translation.php';

class InterfaceCatalogTest extends TestCase
{
    private string $dir;

    /** @var mixed */
    private $plugins;

    protected function setUp(): void
    {
        $this->plugins = $GLOBALS['plugins'] ?? null;
        $this->dir = sys_get_temp_dir() . '/fs_i18n_' . uniqid();
        $this->write('translations/messages.es.yaml', "hola: Hola\nadios: 'Adiós %nombre%'\nvacia: Algo\n");
        $this->write('translations/messages.en.yaml', "hola: Hello\nvacia: ''\nsolo-en: Only\n");
        $this->write('plugins/demo/translations/messages.es_ES.yaml', "hola: Hola demo\n");
        $this->write('plugins/demo/Translation/fr_FR.json', '{"hola": "Salut"}');
    }

    protected function tearDown(): void
    {
        $GLOBALS['plugins'] = $this->plugins;
        CacheManager::getInstance()->delete('fs_translation_overrides');
        FSTranslator::reset();
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    private function write(string $path, string $content): void
    {
        $file = $this->dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
    }

    /** @param array<string, mixed> $overrides */
    private function catalog(array $overrides = []): InterfaceCatalog
    {
        return new InterfaceCatalog($this->dir, $overrides, ['demo'], 'none');
    }

    public function testAbsentAndEmptyKeysAreMissing(): void
    {
        $catalog = $this->catalog();

        $this->assertSame(['total' => 4, 'missing' => 1], $catalog->stats('core', 'es'));
        $this->assertSame(['total' => 4, 'missing' => 2], $catalog->stats('core', 'en'));
        $this->assertSame(['total' => 4, 'missing' => 4], $catalog->stats('core', 'fr'));
        $this->assertSame(['total' => 0, 'missing' => 0], $catalog->stats('theme:none', 'es'));
    }

    public function testRegionalFilesCountAsTheirLanguage(): void
    {
        $this->assertSame(['total' => 1, 'missing' => 0], $this->catalog()->stats('plugin:demo', 'es'));
        $this->assertSame(['total' => 1, 'missing' => 0], $this->catalog()->stats('plugin:demo', 'fr'));
        $this->assertSame(['es', 'en', 'fr'], array_keys($this->catalog()->languages()['used']));
    }

    public function testOverridesFillTheGapsAndReachTheExport(): void
    {
        $catalog = $this->catalog(['core' => ['en' => ['messages' => ['adios' => 'Bye %nombre%']]]]);

        $this->assertSame(1, $catalog->stats('core', 'en')['missing']);
        $row = array_column($catalog->rows('core', 'en'), null, 'etiqueta')['adios'];
        $this->assertSame('Adiós %nombre%', $row['origen']);
        $this->assertTrue($row['personalizada']);
        $this->assertSame('', $row['fichero']);
        $this->assertSame(
            ['adios' => 'Bye %nombre%', 'hola' => 'Hello', 'solo-en' => 'Only'],
            \Symfony\Component\Yaml\Yaml::parse($catalog->yaml('core', 'en', 'messages'))
        );
    }

    public function testPlaceholdersMustSurviveTheTranslation(): void
    {
        $this->assertSame([], InterfaceCatalog::placeholder_errors('Hola %n%, 50%', '50%: hello %n%'));
        $this->assertSame(['%n%', '%m%'], InterfaceCatalog::placeholder_errors('Hola %n%', 'Hello %m%'));
        $this->assertSame([], InterfaceCatalog::placeholder_errors('Total {count}', 'Suma {count}'));
        $this->assertNotSame([], InterfaceCatalog::placeholder_errors('Total {count}', 'Total {count'));
    }

    public function testTranslatorAppliesOverridesInsideTheirSource(): void
    {
        $GLOBALS['plugins'] = ['demo'];
        CacheManager::getInstance()->set('fs_translation_overrides', [
            'core' => ['es' => ['messages' => ['hola' => 'Core', 'adios' => 'Hasta luego']]],
            'plugin:demo' => ['es' => ['messages' => ['hola' => 'Plugin']]],
        ]);
        FSTranslator::reset();
        FSTranslator::initialize($this->dir);

        $this->assertSame('Hasta luego', FSTranslator::trans('adios', [], null, 'es'));
        // El plugin sigue ganando al core, también en su fichero regional.
        $this->assertSame('Plugin', FSTranslator::trans('hola', [], null, 'es'));
        $this->assertSame('Plugin', FSTranslator::trans('hola', [], null, 'es_ES'));
        $this->assertSame('Salut', FSTranslator::trans('hola', [], null, 'fr_FR'));
    }
}
