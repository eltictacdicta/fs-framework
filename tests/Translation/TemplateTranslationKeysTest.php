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

use FSFramework\Translation\FSTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every literal key used by the core and theme templates must have a text, or
 * the user sees the raw key on screen ("created_with").
 */
class TemplateTranslationKeysTest extends TestCase
{
    private const DIRS = ['/view', '/themes/AdminLTE/view'];

    /** @var mixed */
    private $plugins;

    protected function setUp(): void
    {
        // Core and theme must be complete without the help of any plugin.
        $this->plugins = $GLOBALS['plugins'] ?? null;
        $GLOBALS['plugins'] = [];
        FSTranslator::reset();
        FSTranslator::initialize(FS_FOLDER);
    }

    protected function tearDown(): void
    {
        $GLOBALS['plugins'] = $this->plugins;
        FSTranslator::reset();
    }

    public function testActiveThemeCatalogueIsLoaded(): void
    {
        $this->assertSame('Creado con', FSTranslator::trans('created_with'));
    }

    /** @return array<string, array{string}> */
    public static function locales(): array
    {
        return ['es' => ['es'], 'en' => ['en']];
    }

    #[DataProvider('locales')]
    public function testTemplateKeysAreTranslated(string $locale): void
    {
        $catalogue = FSTranslator::getInstance()->getCatalogue($locale);
        $keys = self::templateKeys();
        $this->assertNotEmpty($keys);

        $missing = [];
        foreach ($keys as $key => $file) {
            if (!$catalogue->defines($key) || trim($catalogue->get($key)) === '') {
                $missing[] = $key . ' (' . $file . ')';
            }
        }

        $this->assertSame([], $missing);
    }

    /** @return array<string, string> key => first template using it */
    private static function templateKeys(): array
    {
        $keys = [];
        foreach (self::DIRS as $dir) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(FS_FOLDER . $dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($files as $file) {
                if (!str_ends_with($file->getFilename(), '.twig')) {
                    continue;
                }

                $source = preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($file->getPathname()));
                preg_match_all('/\btrans\(\s*[\'"]([^\'"]+)[\'"]\s*[,)]|[\'"]([^\'"]+)[\'"]\s*\|\s*trans\b/', $source, $matches);
                foreach (array_filter(array_merge($matches[1], $matches[2])) as $key) {
                    $keys[$key] ??= substr($file->getPathname(), strlen(FS_FOLDER) + 1);
                }
            }
        }

        return $keys;
    }
}
