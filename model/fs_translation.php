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

use FSFramework\Cache\CacheManager;

/**
 * Texto de la interfaz personalizado desde admin_translations.
 *
 * Los ficheros de traducciones del core, del tema y de los plugins no se tocan:
 * una actualización los reemplazaría. FSTranslator aplica estos textos encima
 * de los de su origen (`core`, `theme:AdminLTE`, `plugin:tarifario`).
 */
class fs_translation extends fs_model
{
    private const CACHE_KEY = 'fs_translation_overrides';

    /** Cada guardado la invalida; caduca por si se toca la tabla a mano. */
    private const CACHE_TTL = 3600;

    public $id;
    public $source;
    public $domain;
    public $locale;
    public $translation_key;
    public $content;

    public function __construct($data = FALSE)
    {
        parent::__construct('fs_translations');
        foreach (['id', 'source', 'domain', 'locale', 'translation_key', 'content'] as $campo) {
            $this->{$campo} = $data ? (string) $data[$campo] : NULL;
        }
    }

    protected function install()
    {
        return '';
    }

    /**
     * Todos los textos personalizados. Lo llama el traductor en cada petición:
     * sale de la caché y, sin base de datos conectada o sin la tabla, vacío.
     *
     * @return array<string, array<string, array<string, array<string, string>>>> origen => idioma => dominio => clave => texto
     */
    public static function overrides(): array
    {
        $cache = CacheManager::getInstance();
        $textos = $cache->getItem(self::CACHE_KEY);
        if (is_array($textos)) {
            return $textos;
        }

        $db = new fs_db2();
        if (!$db->connected()) {
            return [];
        }

        $textos = [];
        $filas = $db->table_exists('fs_translations') ? $db->select('SELECT * FROM fs_translations;') : [];
        if (!is_array($filas)) {
            // Consulta fallida: no se guarda el vacío en caché.
            return [];
        }
        foreach ($filas as $f) {
            $textos[$f['source']][$f['locale']][$f['domain']][$f['translation_key']] = (string) $f['content'];
        }
        $cache->set(self::CACHE_KEY, $textos, self::CACHE_TTL);

        return $textos;
    }

    public static function forget_overrides(): void
    {
        CacheManager::getInstance()->delete(self::CACHE_KEY);
    }

    public function exists()
    {
        $this->id = sha1($this->source . '|' . $this->domain . '|' . $this->locale . '|' . $this->translation_key); // NOSONAR: primary key of stored rows, not a secret; changing it orphans them

        return (bool) $this->db->select('SELECT id FROM ' . $this->table_name . ' WHERE id = ?;', [$this->bind_value($this->id)]);
    }

    /** Guarda el texto; vacío = volver al del fichero. */
    public function save()
    {
        if ((string) $this->content === '') {
            return $this->exists() ? $this->delete() : TRUE;
        }

        // Textos enlazados tal cual: var2str() reescribiría uno con forma de fecha.
        $guardado = (bool) ($this->exists()
            ? $this->db->exec('UPDATE ' . $this->table_name . ' SET content = ? WHERE id = ?;', NULL, [(string) $this->content, $this->id])
            : $this->db->exec(
                'INSERT INTO ' . $this->table_name . ' (id, source, domain, locale, translation_key, content) VALUES (?, ?, ?, ?, ?, ?);',
                NULL,
                array_map('strval', [$this->id, $this->source, $this->domain, $this->locale, $this->translation_key, $this->content])
            ));
        self::forget_overrides();

        return $guardado;
    }

    public function delete()
    {
        $borrado = (bool) $this->db->exec('DELETE FROM ' . $this->table_name . ' WHERE id = ?;', NULL, [$this->bind_value($this->id)]);
        self::forget_overrides();

        return $borrado;
    }
}
