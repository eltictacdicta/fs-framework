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
namespace FSFramework\model;

/**
 * El agente/empleado es el que se asocia a un albarán, factura o caja.
 * Cada usuario puede estar asociado a un agente, y un agente puede
 * estar asociado a varios usuarios o a ninguno.
 *
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class agente extends \fs_model
{

    /**
     * Clave primaria. Varchar (10).
     * @var string
     */
    public $codagente;

    /**
     * Identificador fiscal (CIF/NIF).
     * @var string
     */
    public $dnicif;
    public $nombre;
    public $apellidos;
    public $email;
    public $telefono;
    public $codpostal;
    public $provincia;
    public $ciudad;
    public $direccion;

    /**
     * Nº de la seguridad social.
     * @var string
     */
    public $seg_social;

    /**
     * cargo en la empresa.
     * @var string
     */
    public $cargo;

    /**
     * Cuenta bancaria
     * @var string
     */
    public $banco;

    /**
     * Fecha de nacimiento.
     * @var string
     */
    public $f_nacimiento;

    /**
     * Fecha de alta en la empresa.
     * @var string
     */
    public $f_alta;

    /**
     * Fecha de baja en la empresa.
     * @var string
     */
    public $f_baja;

    /**
     * Porcentaje de comisión del agente. Se utiliza en presupuestos, pedidos, albaranes y facturas.
     * @var float
     */
    public $porcomision;

    public function __construct($data = FALSE)
    {
        parent::__construct('agentes');
        if ($data) {
            $this->codagente = $data['codagente'];
            $this->nombre = $data['nombre'];
            $this->apellidos = $data['apellidos'];
            $this->dnicif = $data['dnicif'];
            $this->email = $data['email'];
            $this->telefono = $data['telefono'];
            $this->codpostal = $data['codpostal'];
            $this->provincia = $data['provincia'];
            $this->ciudad = $data['ciudad'];
            $this->direccion = $data['direccion'];
            $this->porcomision = floatval($data['porcomision']);
            $this->seg_social = $data['seg_social'];
            $this->banco = $data['banco'];
            $this->cargo = $data['cargo'];

            $this->f_alta = NULL;
            if ($data['f_alta'] != '') {
                $this->f_alta = Date('d-m-Y', strtotime($data['f_alta']));
            }

            $this->f_baja = NULL;
            if ($data['f_baja'] != '') {
                $this->f_baja = Date('d-m-Y', strtotime($data['f_baja']));
            }

            $this->f_nacimiento = NULL;
            if ($data['f_nacimiento'] != '') {
                $this->f_nacimiento = Date('d-m-Y', strtotime($data['f_nacimiento']));
            }
        } else {
            $this->codagente = NULL;
            $this->nombre = '';
            $this->apellidos = '';
            $this->dnicif = '';
            $this->email = NULL;
            $this->telefono = NULL;
            $this->codpostal = NULL;
            $this->provincia = NULL;
            $this->ciudad = NULL;
            $this->direccion = NULL;
            $this->porcomision = 0.00;
            $this->seg_social = NULL;
            $this->banco = NULL;
            $this->cargo = NULL;
            $this->f_alta = Date('d-m-Y');
            $this->f_baja = NULL;
            $this->f_nacimiento = Date('d-m-Y');
        }
    }

    protected function install()
    {
        $this->clean_cache();
        return "INSERT INTO " . $this->table_name . " (codagente,nombre,apellidos,dnicif)
         VALUES ('1','Paco','Pepe','00000014Z');";
    }

    /**
     * Devuelve nombre + apellidos del agente.
     * @return string
     */
    public function get_fullname()
    {
        return $this->nombre . " " . $this->apellidos;
    }

    /**
     * Genera un nuevo código de agente
     * @return string
     */
    public function get_new_codigo()
    {
        $sql = "SELECT MAX(" . $this->db->sql_to_int('codagente') . ") as cod FROM " . $this->table_name . ";";
        $data = $this->db->select($sql);
        if ($data) {
            return (string) (1 + (int) $data[0]['cod']);
        }

        return '1';
    }

    /**
     * Devuelve la url donde se pueden ver/modificar estos datos
     * @return string
     */
    public function url()
    {
        if (is_null($this->codagente)) {
            return "index.php?page=admin_agentes";
        }

        return "index.php?page=admin_agentes&cod=" . $this->codagente;
    }

    /**
     * Devuelve el empleado/agente con codagente = $cod
     * @param string $cod
     * @return \agente|boolean
     */
    public function get($cod)
    {
        $data = $this->db->select("SELECT * FROM " . $this->table_name . " WHERE codagente = ?;", [$this->bind_value($cod)]);
        if ($data) {
            return new \agente($data[0]);
        }

        return FALSE;
    }

    /**
     * Devuelve TRUE si el agente/empleado existe, false en caso contrario
     * @return boolean
     */
    public function exists()
    {
        if (is_null($this->codagente)) {
            return FALSE;
        }

        return $this->db->select("SELECT * FROM " . $this->table_name . " WHERE codagente = ?;", [$this->bind_value($this->codagente)]);
    }

    /**
     * Comprueba los datos del empleado/agente, devuelve TRUE si son correctos
     * @return boolean
     */
    public function test()
    {
        $this->apellidos = $this->no_html($this->apellidos);
        $this->banco = $this->no_html($this->banco);
        $this->cargo = $this->no_html($this->cargo);
        $this->ciudad = $this->no_html($this->ciudad);
        $this->codpostal = $this->no_html($this->codpostal);
        $this->direccion = $this->no_html($this->direccion);
        $this->dnicif = $this->no_html($this->dnicif);
        $this->email = $this->no_html($this->email);
        $this->nombre = $this->no_html($this->nombre);
        $this->provincia = $this->no_html($this->provincia);
        $this->seg_social = $this->no_html($this->seg_social);
        $this->telefono = $this->no_html($this->telefono);

        if (strlen($this->nombre) < 1 || strlen($this->nombre) > 50) {
            $this->new_error_msg("El nombre del empleado debe tener entre 1 y 50 caracteres.");
            return FALSE;
        }

        return TRUE;
    }

    /**
     * Guarda los datos en la base de datos
     * @return boolean
     */
    public function save()
    {
        if ($this->test()) {
            $this->clean_cache();

            $exists = $this->exists();
            if (!$exists && is_null($this->codagente)) {
                $this->codagente = $this->get_new_codigo();
            }

            // Valores siempre como parámetros, nunca dentro del SQL.
            $columns = [
                'nombre' => $this->nombre,
                'apellidos' => $this->apellidos,
                'dnicif' => $this->dnicif,
                'telefono' => $this->telefono,
                'email' => $this->email,
                'cargo' => $this->cargo,
                'provincia' => $this->provincia,
                'ciudad' => $this->ciudad,
                'direccion' => $this->direccion,
                'codpostal' => $this->codpostal,
                'f_nacimiento' => $this->f_nacimiento,
                'f_alta' => $this->f_alta,
                'f_baja' => $this->f_baja,
                'seg_social' => $this->seg_social,
                'banco' => $this->banco,
                'porcomision' => $this->porcomision,
            ];
            $params = array_map([$this, 'bind_value'], array_values($columns));

            if ($exists) {
                $assignments = implode(', ', array_map(static fn(string $column): string => $column . ' = ?', array_keys($columns)));
                $sql = "UPDATE " . $this->table_name . " SET " . $assignments . " WHERE codagente = ?;";
                $params[] = $this->bind_value($this->codagente);
            } else {
                $sql = "INSERT INTO " . $this->table_name . " (codagente, " . implode(', ', array_keys($columns)) . ")"
                    . " VALUES (" . implode(', ', array_fill(0, count($columns) + 1, '?')) . ");";
                array_unshift($params, $this->bind_value($this->codagente));
            }

            return $this->db->exec($sql, NULL, $params);
        }

        return FALSE;
    }

    /**
     * Elimina este empleado/agente
     * @return boolean
     */
    public function delete()
    {
        $this->clean_cache();
        return $this->db->exec("DELETE FROM " . $this->table_name . " WHERE codagente = ?;", NULL, [$this->bind_value($this->codagente)]);
    }

    /**
     * Limpiamos la caché
     */
    private function clean_cache()
    {
        $this->cache->delete('m_agente_all');
    }

    /**
     * Devuelve un array con todos los agentes/empleados.
     * @return \agente
     */
    public function all($incluir_debaja = FALSE)
    {
        if ($incluir_debaja) {
            $listagentes = [];
            $data = $this->db->select("SELECT * FROM " . $this->table_name . " ORDER BY nombre ASC, apellidos ASC;");
            if ($data) {
                foreach ($data as $a) {
                    $listagentes[] = new \agente($a);
                }
            }
        } else {
            /// leemos esta lista de la caché
            $listagentes = $this->cache->get_array('m_agente_all');

            if (empty($listagentes)) {
                /// si no está en caché, leemos de la base de datos
                $data = $this->db->select("SELECT * FROM " . $this->table_name . " WHERE f_baja IS NULL ORDER BY nombre ASC, apellidos ASC;");
                if ($data) {
                    foreach ($data as $a) {
                        $listagentes[] = new \agente($a);
                    }
                }

                /// guardamos la lista en caché
                $this->cache->set('m_agente_all', $listagentes);
            }
        }

        return $listagentes;
    }
}
