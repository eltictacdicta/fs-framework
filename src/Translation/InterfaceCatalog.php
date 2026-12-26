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
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FSFramework\Translation;

use FSFramework\Core\ThemeManager;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Yaml\Yaml;

/**
 * Qué textos de la interfaz hay en cada origen (core, tema activo y plugins
 * activos), en qué idiomas están y cuáles faltan. Es el modelo de la página
 * admin_translations.
 *
 * Las variantes regionales (es_ES, en_EN) cuentan como su idioma: el traductor
 * las resuelve igual.
 */
final class InterfaceCatalog
{
    /** Idioma de partida: los textos se escriben primero en español. */
    public const REFERENCE = 'es';

    /** Idiomas que se ofrecen aunque aún no tengan ningún texto. */
    private const NAMES = [
        'es' => 'Español', 'en' => 'English', 'fr' => 'Français', 'ca' => 'Català', 'de' => 'Deutsch',
        'eu' => 'Euskara', 'gl' => 'Galego', 'it' => 'Italiano', 'nl' => 'Nederlands', 'pl' => 'Polski',
        'pt' => 'Português',
    ];

    /** @var array<string, array<string, array<string, array<string, string>>>> origen => idioma => dominio => clave => texto */
    private array $files = [];

    /** @var array<string, array<string, array<string, array<string, string>>>> misma forma, textos personalizados */
    private array $overrides;

    /** @var list<string> */
    private array $plugins;

    /**
     * @param array<string, array<string, array<string, array<string, string>>>>|null $overrides
     * @param list<string>|null $plugins plugins activos
     */
    public function __construct(
        private readonly string $basePath,
        ?array $overrides = null,
        ?array $plugins = null,
        private readonly ?string $theme = null
    ) {
        $this->overrides = $overrides ?? \fs_translation::overrides();
        $this->plugins = array_values($plugins ?? (array) ($GLOBALS['plugins'] ?? []));
    }

    /**
     * @return array<string, array{type: string, name: string, path: string}> por id de origen
     */
    public function sources(): array
    {
        $theme = $this->theme ?? ThemeManager::getInstance()->getActiveTheme();
        $sources = [
            'core' => ['type' => 'core', 'name' => 'FSFramework', 'path' => $this->basePath],
            'theme:' . $theme => ['type' => 'theme', 'name' => $theme, 'path' => $this->basePath . '/themes/' . $theme],
        ];
        $plugins = $this->plugins;
        natcasesort($plugins);
        foreach ($plugins as $plugin) {
            $sources['plugin:' . $plugin] = ['type' => 'plugin', 'name' => $plugin, 'path' => $this->basePath . '/plugins/' . $plugin];
        }

        return $sources;
    }

    /**
     * Idiomas con algún texto y los demás que se pueden empezar a traducir.
     *
     * @return array{used: array<string, string>, available: array<string, string>} código => nombre
     */
    public function languages(): array
    {
        $used = [self::REFERENCE => true];
        foreach (array_keys($this->sources()) as $source) {
            $used += $this->files($source) + ($this->overrides[$source] ?? []);
        }
        $name = static fn (string $code): string => self::NAMES[$code] ?? $code;
        $codes = array_map('strval', array_keys($used));
        // Español, inglés y el resto, en el orden de NAMES.
        $order = array_flip(array_keys(self::NAMES));
        usort($codes, static fn (string $a, string $b): int => [$order[$a] ?? 99, $a] <=> [$order[$b] ?? 99, $b]);

        return [
            'used' => array_combine($codes, array_map($name, $codes)),
            'available' => array_diff_key(self::NAMES, $used),
        ];
    }

    /**
     * Textos de un origen para traducirlos a un idioma.
     *
     * @return array<string, array{clave: string, etiqueta: string, dominio: string, origen: string, texto: string, fichero: string, falta: bool, personalizada: bool}> por clave (hash)
     */
    public function rows(string $source, string $locale): array
    {
        $files = $this->files($source);
        $overrides = $this->overrides[$source] ?? [];
        $keys = [];
        foreach ([$files, $overrides] as $set) {
            foreach ($set as $domains) {
                foreach ($domains as $domain => $messages) {
                    foreach (array_keys($messages) as $key) {
                        $keys[$domain][$key] = true;
                    }
                }
            }
        }

        // Se traduce desde el español; el español, desde el inglés.
        $references = array_unique(array_merge(
            $locale === self::REFERENCE ? ['en'] : [self::REFERENCE, 'en'],
            array_map('strval', array_keys($files))
        ));

        $rows = [];
        foreach ($keys as $domain => $domainKeys) {
            ksort($domainKeys);
            foreach (array_keys($domainKeys) as $key) {
                $original = '';
                foreach ($references as $reference) {
                    $original = $reference === $locale ? '' : ($overrides[$reference][$domain][$key] ?? $files[$reference][$domain][$key] ?? '');
                    if ($original !== '') {
                        break;
                    }
                }
                $file = $files[$locale][$domain][$key] ?? '';
                $override = $overrides[$locale][$domain][$key] ?? '';
                $text = $override !== '' ? $override : $file;
                $id = hash('sha256', $domain . '|' . $key);
                $rows[$id] = [
                    'clave' => $id,
                    'etiqueta' => (string) $key,
                    'dominio' => (string) $domain,
                    'origen' => $original,
                    'texto' => $text,
                    'fichero' => $file,
                    'falta' => trim($text) === '',
                    'personalizada' => $override !== '',
                ];
            }
        }

        return $rows;
    }

    /** @return array{total: int, missing: int} */
    public function stats(string $source, string $locale): array
    {
        $rows = $this->rows($source, $locale);

        return ['total' => count($rows), 'missing' => count(array_filter(array_column($rows, 'falta')))];
    }

    /**
     * Fichero YAML de un dominio con los textos personalizados ya dentro, para
     * incorporarlo al core, al tema o al plugin.
     */
    public function yaml(string $source, string $locale, string $domain): string
    {
        $messages = [];
        foreach ($this->rows($source, $locale) as $row) {
            if ($row['dominio'] === $domain && !$row['falta']) {
                $messages[$row['etiqueta']] = $row['texto'];
            }
        }

        return Yaml::dump($messages, 1, 4, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
    }

    /**
     * Parámetros (%name%, {count}) del original que la traducción pierde o
     * inventa: con uno mal escrito se vería el código en pantalla.
     *
     * @return list<string>
     */
    public static function placeholder_errors(string $original, string $text): array
    {
        $find = static function (string $value): array {
            preg_match_all('/%[a-zA-Z_][\w.-]*%|\{\w+\}?/', $value, $matches);

            return array_unique($matches[0]);
        };
        $a = $find($original);
        $b = $find($text);

        return array_merge(array_values(array_diff($a, $b)), array_values(array_diff($b, $a)));
    }

    /** Código de idioma sin región: es_ES → es. */
    public static function language(string $locale): string
    {
        return strtolower(substr($locale, 0, 2));
    }

    /**
     * Sin glob(): GLOB_BRACE no existe en todos los sistemas (Alpine) y los
     * corchetes de la ruta de instalación contarían como comodines.
     *
     * @return list<string> rutas completas
     */
    private static function list_files(string $directory): array
    {
        $names = is_dir($directory) ? (scandir($directory) ?: []) : [];

        return array_map(static fn (string $name): string => $directory . '/' . $name, $names);
    }

    /** @return array<string, array<string, array<string, string>>> idioma => dominio => clave => texto */
    private function files(string $source): array
    {
        if (isset($this->files[$source])) {
            return $this->files[$source];
        }

        $path = $this->sources()[$source]['path'] ?? null;
        $messages = [];
        if ($path !== null) {
            foreach (self::list_files($path . '/translations') as $file) {
                if (preg_match('/^([a-zA-Z_]+)\.([a-z]{2}(?:_[A-Z]{2})?)\.ya?ml$/i', basename($file), $m)) {
                    $messages[] = [self::language($m[2]), $m[1], (new YamlFileLoader())->load($file, $m[2], $m[1])->all($m[1])];
                }
            }
            foreach (str_starts_with($source, 'plugin:') ? self::list_files($path . '/Translation') : [] as $file) {
                if (preg_match('/^([a-z]{2}(?:_[A-Z]{2})?)\.json$/i', basename($file), $m)) {
                    $messages[] = [self::language($m[1]), 'messages', (new FS2025JsonLoader())->load($file, $m[1], 'messages')->all('messages')];
                }
            }
        }

        $this->files[$source] = [];
        foreach ($messages as [$locale, $domain, $texts]) {
            $this->files[$source][$locale][$domain] = $texts + ($this->files[$source][$locale][$domain] ?? []);
        }

        return $this->files[$source];
    }
}
