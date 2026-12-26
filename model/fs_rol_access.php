<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2016       Joe Nilson             <joenilson at gmail.com>
 * Copyright (C) 2017-2018  Carlos García Gómez    <neorazorx at gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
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
 * Define los permisos individuales para cada página dentro de un rol de usuarios.
 *
 * @author Joe Nilson            <joenilson at gmail.com>
 * @author Carlos García Gómez   <neorazorx at gmail.com>
 */
class fs_rol_access extends fs_model
{

    public $codrol;
    public $fs_page;
    public $allow_delete;

    public function __construct($data = FALSE)
    {
        parent::__construct('fs_roles_access');
        if ($data) {
            $this->codrol = $data['codrol'];
            $this->fs_page = $data['fs_page'];
            $this->allow_delete = $this->str2bool($data['allow_delete'] ?? false);
        } else {
            $this->codrol = NULL;
            $this->fs_page = NULL;
            $this->allow_delete = FALSE;
        }
    }

    protected function install()
    {
        $rol = new fs_rol();
        $page = new fs_page();
        // Las instancias se crean para asegurar la carga de las clases y sus tablas

        return '';
    }

    public function exists()
    {
        if (is_null($this->codrol)) {
            return FALSE;
        }

        return $this->db->select("SELECT * FROM " . $this->table_name
                . " WHERE codrol = ?"
                . " AND fs_page = ?;", [$this->bind_value($this->codrol), $this->bind_value($this->fs_page)]);
    }

    public function save()
    {
        /// Una página solo-administrador nunca es asignable a un rol. Se
        /// rechaza incondicionalmente, sin importar el actor, para cerrar
        /// también a los escritores directos (p. ej. factura_pdf1).
        if ($this->is_admin_only_page((string) $this->fs_page)) {
            return FALSE;
        }

        if ($this->exists()) {
            $sql = "UPDATE " . $this->table_name . " SET allow_delete = ?"
                . " WHERE codrol = ?"
                . " AND fs_page = ?;";
            $params = [$this->bind_value($this->allow_delete), $this->bind_value($this->codrol), $this->bind_value($this->fs_page)];
        } else {
            $sql = "INSERT INTO " . $this->table_name . " (codrol,fs_page,allow_delete) VALUES (?, ?, ?);";
            $params = [$this->bind_value($this->codrol), $this->bind_value($this->fs_page), $this->bind_value($this->allow_delete)];
        }

        return $this->db->exec($sql, NULL, $params);
    }

    public function delete()
    {
        return $this->db->exec("DELETE FROM " . $this->table_name
                . " WHERE codrol = ?"
                . " AND fs_page = ?;", NULL, [$this->bind_value($this->codrol), $this->bind_value($this->fs_page)]);
    }

    public function all_from_rol($codrol)
    {
        $accesslist = [];

        $data = $this->db->select("SELECT * FROM " . $this->table_name . " WHERE codrol = ?;", [$this->bind_value($codrol)]);
        if ($data) {
            foreach ($data as $a) {
                $accesslist[] = new fs_rol_access($a);
            }
        }

        return $accesslist;
    }

    /**
     * Resuelve una página por su nombre. Punto de sustitución para pruebas sin
     * base de datos; en producción usa la búsqueda indexada del modelo.
     *
     * @param string $name
     * @return \fs_page|false
     */
    protected function findPage(string $name): \fs_page|false
    {
        return (new \fs_page())->get($name);
    }

    /**
     * Devuelve TRUE si la página es solo-administrador.
     *
     * Una fila ausente se trata como NO solo-administrador (D5): solo las filas
     * existentes son alcanzables y rechazar añadiría un fallo de instalación
     * sin ganancia de seguridad.
     *
     * @param string $name
     * @return boolean
     */
    protected function is_admin_only_page(string $name): bool
    {
        if ($name === '') {
            return FALSE;
        }

        $page = $this->findPage($name);
        return $page !== FALSE && $page->admin_only === TRUE;
    }
}
