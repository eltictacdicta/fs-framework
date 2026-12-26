<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 * Copyright (C) 2013-2020 Carlos Garcia Gomez <neorazorx@gmail.com> (lead developer of Facturascript)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Lesser General Public License for more details.
 * 
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * Permite que un plugin añada elementos a una vista existente,
 * sin necesidad de un reemplazo completo.
 * Los tipos soportados depende de cada página, pero suelen ser:
 * head, css, button y tab.
 *
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class fs_extension extends fs_model
{

    /**
     * Identificador de la extensión para poder buscarlo fácilemnte.
     * No es la clave primaria. La clave primaria es name+from.
     * @var string 
     */
    public $name;

    /**
     * Nombre de la página (controlador) que ofrece la extensión.
     * @var string 
     */
    public $from;

    /**
     * Nombre de la página (controlador) que recibe la extensión.
     * @var string 
     */
    public $to;

    /**
     * Tipo de extensión: head, css, button, tab...
     * @var string 
     */
    public $type;

    /**
     * Texto del botón, del tab...
     * @var string 
     */
    public $text;

    /**
     * Parámetros extra para la URL. Debes añadir el &
     * @var string 
     */
    public $params;

    public function __construct($data = FALSE)
    {
        parent::__construct('fs_extensions2');
        if ($data) {
            $this->name = $data['name'];
            $this->from = $data['page_from'];
            $this->to = $data['page_to'];
            $this->type = $data['type'];
            $this->text = $data['text'];
            $this->params = $data['params'];
        } else {
            $this->name = NULL;
            $this->from = NULL;
            $this->to = NULL;
            $this->type = NULL;
            $this->text = NULL;
            $this->params = NULL;
        }
    }

    public function get($name, $from)
    {
        $sql = "SELECT * FROM " . $this->table_name . " WHERE name = ?"
            . " AND page_from = ?;";
        $params = [$this->bind_value($name), $this->bind_value($from)];

        $data = $this->db->select($sql, $params);
        if ($data) {
            return new fs_extension($data[0]);
        }

        return FALSE;
    }

    public function exists()
    {
        if (is_null($this->name)) {
            return FALSE;
        }

        return $this->db->select("SELECT * FROM " . $this->table_name . " WHERE name = ?"
                . " AND page_from = ?;", [$this->bind_value($this->name), $this->bind_value($this->from)]);
    }

    public function save()
    {
        // Validar que la página de origen (page_from) existe en fs_pages
        if (!is_null($this->from)) {
            $page_exists = $this->db->select("SELECT name FROM fs_pages WHERE name = ?;", [$this->bind_value($this->from)]);
            if (!$page_exists) {
                error_log("ERROR: No se puede guardar la extensión '{$this->name}' porque la página de origen '{$this->from}' no existe en fs_pages.");
                return FALSE;
            }
        }

        if ($this->exists()) {
            $sql = "UPDATE " . $this->table_name . " SET page_to = ?"
                . ", type = ?"
                . ", text = ?"
                . ", params = ?"
                . "  WHERE name = ? AND page_from = ?;";
            $params = [$this->bind_value($this->to), $this->bind_value($this->type), $this->bind_value($this->text), $this->bind_value($this->params), $this->bind_value($this->name), $this->bind_value($this->from)];
        } else {
            $sql = "INSERT INTO " . $this->table_name . " (name,page_from,page_to,type,text,params) VALUES
                   (?, ?, ?, ?, ?, ?);";
            $params = [$this->bind_value($this->name), $this->bind_value($this->from), $this->bind_value($this->to), $this->bind_value($this->type), $this->bind_value($this->text), $this->bind_value($this->params)];
        }

        return $this->db->exec($sql, NULL, $params);
    }

    public function delete()
    {
        return $this->db->exec("DELETE FROM " . $this->table_name . " WHERE name = ?"
                . " AND page_from = ?;", NULL, [$this->bind_value($this->name), $this->bind_value($this->from)]);
    }

    public function all_from($from)
    {
        return $this->all_from_sql("SELECT * FROM " . $this->table_name . " WHERE page_from = ? ORDER BY name ASC;", [$this->bind_value($from)]);
    }

    public function all_to($to)
    {
        return $this->all_from_sql("SELECT * FROM " . $this->table_name . " WHERE page_to = ? ORDER BY name ASC;", [$this->bind_value($to)]);
    }

    public function all_4_type($tipo)
    {
        return $this->all_from_sql("SELECT * FROM " . $this->table_name . " WHERE type = ? ORDER BY name ASC;", [$this->bind_value($tipo)]);
    }

    public function all()
    {
        return $this->all_from_sql("SELECT * FROM " . $this->table_name . " ORDER BY name ASC;");
    }

    private function all_from_sql($sql, array $params = [])
    {
        $elist = [];

        $data = $this->db->select($sql, $params);
        if ($data) {
            foreach ($data as $d) {
                $elist[] = new fs_extension($d);
            }
        }

        return $elist;
    }
}
