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
 * Define que un usuario tiene acceso a una página concreta
 * y si tiene permisos de eliminación en esa página.
 *
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class fs_access extends fs_model
{

    /**
     * Nick del usuario.
     * @var string 
     */
    public $fs_user;

    /**
     * Nombre de la página (nombre del controlador).
     * @var string
     */
    public $fs_page;

    /**
     * Otorga permisos al usuario a eliminar elementos en la página.
     * @var boolean 
     */
    public $allow_delete;

    public function __construct($data = FALSE)
    {
        parent::__construct('fs_access');
        if ($data) {
            $this->fs_user = $data['fs_user'];
            $this->fs_page = $data['fs_page'];
            $this->allow_delete = $this->str2bool($data['allow_delete']);
        } else {
            $this->fs_user = NULL;
            $this->fs_page = NULL;
            $this->allow_delete = FALSE;
        }
    }

    protected function install()
    {
        return "INSERT INTO fs_access (fs_user, fs_page, allow_delete) VALUES ('admin', 'admin_home', TRUE);";
    }

    /**
     * @return string
     */
    public function xml_table()
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<table>
    <columna>
        <nombre>fs_user</nombre>
        <tipo>character varying(32)</tipo>
        <nulo>NO</nulo>
    </columna>
    <columna>
        <nombre>fs_page</nombre>
        <tipo>character varying(50)</tipo>
        <nulo>NO</nulo>
    </columna>
    <columna>
        <nombre>allow_delete</nombre>
        <tipo>boolean</tipo>
        <nulo>NO</nulo>
        <defecto>FALSE</defecto>
    </columna>
    <restriccion>
        <nombre>fs_access_pkey</nombre>
        <consulta>PRIMARY KEY (fs_user, fs_page)</consulta>
    </restriccion>
</table>
XML;
    }

    public function exists()
    {
        if (is_null($this->fs_page)) {
            return FALSE;
        }

        return $this->db->select("SELECT * FROM " . $this->table_name
            . " WHERE fs_user = ?"
            . " AND fs_page = ?;", [$this->bind_value($this->fs_user), $this->bind_value($this->fs_page)]);
    }

    public function save()
    {
        if ($this->exists()) {
            $sql = "UPDATE " . $this->table_name . " SET allow_delete = ?"
                . " WHERE fs_user = ?"
                . " AND fs_page = ?;";
            $params = [$this->bind_value($this->allow_delete), $this->bind_value($this->fs_user), $this->bind_value($this->fs_page)];
        } else {
            $sql = "INSERT INTO " . $this->table_name . " (fs_user,fs_page,allow_delete) VALUES (?, ?, ?);";
            $params = [$this->bind_value($this->fs_user), $this->bind_value($this->fs_page), $this->bind_value($this->allow_delete)];
        }

        return $this->db->exec($sql, NULL, $params);
    }

    public function delete()
    {
        return $this->db->exec("DELETE FROM " . $this->table_name
            . " WHERE fs_user = ?"
            . " AND fs_page = ?;", NULL, [$this->bind_value($this->fs_user), $this->bind_value($this->fs_page)]);
    }

    /**
     * Devuelve todos los permisos de acceso del usuario.
     * @param string $nick
     * @return array
     */
    public function all_from_nick($nick)
    {
        $accesslist = [];

        $access = $this->db->select("SELECT * FROM " . $this->table_name . " WHERE fs_user = ?;", [$this->bind_value($nick)]);
        if ($access) {
            foreach ($access as $a) {
                $accesslist[] = new fs_access($a);
            }
        }

        return $accesslist;
    }
}
