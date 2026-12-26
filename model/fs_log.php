<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2013         Salvador Merino      <salvaweb.co@gmail.com>
 * Copyright (C) 2013-2020    Carlos García Gómez  <neorazorx@gmail.com>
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

/**
 * Clase para almacenar el historial de acciones de los usuarios y eventos del sistema.
 * Accesible desde admin -> información del sistema.
 *
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class fs_log extends fs_model
{

    /**
     * TRUE -> resaltar en el listado.
     * @var boolean
     */
    public $alerta;

    /**
     *
     * @var string
     */
    public $controlador;

    /**
     * Texto del log. Sin longitud máxima.
     * @var string 
     */
    public $detalle;

    /**
     *
     * @var string
     */
    public $fecha;

    /**
     * Clave primaria.
     * @var integer 
     */
    public $id;

    /**
     *
     * @var string
     */
    public $ip;

    /**
     *
     * @var string
     */
    public $tipo;

    /**
     * Nick del usuario.
     * @var string
     */
    public $usuario;

    public function __construct($data = FALSE)
    {
        parent::__construct('fs_logs');
        if ($data) {
            $this->alerta = $this->str2bool($data['alerta']);
            $this->controlador = $data['controlador'];
            $this->detalle = $data['detalle'];
            $this->fecha = date('d-m-Y H:i:s', strtotime($data['fecha']));
            $this->id = intval($data['id']);
            $this->ip = $data['ip'];
            $this->tipo = $data['tipo'];
            $this->usuario = $data['usuario'];
        } else {
            $this->alerta = FALSE;
            $this->controlador = NULL;
            $this->detalle = NULL;
            $this->fecha = date('d-m-Y H:i:s');
            $this->id = NULL;
            $this->ip = NULL;
            $this->tipo = NULL;
            $this->usuario = NULL;
        }
    }

    /**
     * 
     * @param string $id
     * @return \fs_log|boolean
     */
    public function get($id)
    {
        $data = $this->db->select("SELECT * FROM fs_logs WHERE id = ?;", [$this->bind_value($id)]);
        if ($data) {
            return new fs_log($data[0]);
        }

        return FALSE;
    }

    /**
     * 
     * @return boolean
     */
    public function exists()
    {
        if (is_null($this->id)) {
            return FALSE;
        }

        return (bool) $this->db->select("SELECT * FROM fs_logs WHERE id = ?;", [$this->bind_value($this->id)]);
    }

    /**
     * 
     * @return boolean
     */
    public function test()
    {
        $this->controlador = $this->no_html($this->controlador);
        $this->detalle = $this->no_html($this->detalle);
        return true;
    }

    /**
     * 
     * @return boolean
     */
    public function save()
    {
        if (!$this->test()) {
            return false;
        }

        if ($this->exists()) {
            $sql = "UPDATE fs_logs SET fecha = ?"
                . ", tipo = ?"
                . ", detalle = ?"
                . ", usuario = ?"
                . ", ip = ?"
                . ", alerta = ?"
                . ", controlador = ?"
                . "  WHERE id=?;";
            $params = [$this->bind_value($this->fecha), $this->bind_value($this->tipo), $this->bind_value($this->detalle), $this->bind_value($this->usuario), $this->bind_value($this->ip), $this->bind_value($this->alerta), $this->bind_value($this->controlador), $this->bind_value($this->id)];

            return $this->db->exec($sql, NULL, $params);
        }

        $sql = "INSERT INTO fs_logs (fecha,tipo,detalle,usuario,ip,alerta,controlador) "
            . "VALUES (?,?,?,?,?,?,?);";
        $params = [$this->bind_value($this->fecha), $this->bind_value($this->tipo), $this->bind_value($this->detalle), $this->bind_value($this->usuario), $this->bind_value($this->ip), $this->bind_value($this->alerta), $this->bind_value($this->controlador)];

        if ($this->db->exec($sql, NULL, $params)) {
            $this->id = $this->db->lastval();
            return TRUE;
        }

        return FALSE;
    }

    /**
     * 
     * @return bool
     */
    public function delete()
    {
        return $this->db->exec("DELETE FROM fs_logs WHERE id = ?;", NULL, [$this->bind_value($this->id)]);
    }

    /**
     * 
     * @param int $offset
     * @param int $limit
     * @return \fs_log[]
     */
    public function all($offset = 0, $limit = FS_ITEM_LIMIT)
    {
        return $this->all_by_sql("SELECT * FROM fs_logs ORDER BY fecha DESC", $offset, $limit);
    }

    /**
     * 
     * @param string $usuario
     * @return \fs_log[]
     */
    public function all_from($usuario)
    {
        return $this->all_by_sql("SELECT * FROM fs_logs WHERE usuario = ? ORDER BY fecha DESC", 0, FS_ITEM_LIMIT, [$this->bind_value($usuario)]);
    }

    /**
     * 
     * @param string $tipo
     * @return \fs_log[]
     */
    public function all_by($tipo)
    {
        return $this->all_by_sql("SELECT * FROM fs_logs WHERE tipo = ? ORDER BY fecha DESC", 0, FS_ITEM_LIMIT, [$this->bind_value($tipo)]);
    }

    /**
     * 
     * @param string $sql
     * @param int $offset
     * @param int $limit
     * @param array $params
     * @return \fs_log[]
     */
    private function all_by_sql($sql, $offset = 0, $limit = FS_ITEM_LIMIT, array $params = [])
    {
        $lista = [];
        $data = $this->db->select_limit($sql, $limit, $offset, $params);
        if ($data) {
            foreach ($data as $d) {
                $lista[] = new fs_log($d);
            }
        }

        return $lista;
    }
}
