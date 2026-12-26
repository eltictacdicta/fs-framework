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
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 * 
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */
require_once 'base/fs_core_log.php';
require_once 'base/fs_cache.php';
require_once 'base/fs_db2.php';
require_once 'base/fs_functions.php';
require_once 'base/fs_default_items.php';

/**
 * La clase de la que heredan todos los modelos, conecta a la base de datos,
 * comprueba la estructura de la tabla y de ser necesario la crea o adapta.
 * 
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
#[AllowDynamicProperties]
abstract class fs_model
{
    private const ERR_CHECK_TABLE = 'Error al comprobar la tabla ';
    private const SQL_LABEL = ' [SQL: ';
    private const ERROR_LABEL = '] [Error: ';

    /**
     * Directorio donde se encuentra el directorio table con
     * el XML con la estructura de la tabla.
     * @var string[] 
     */
    private static $base_dir;

    /**
     * Permite conectar e interactuar con memcache.
     * @var fs_cache
     */
    protected $cache;

    /**
     * Lista de tablas ya comprobadas.
     * @var array 
     */
    private static $checked_tables;

    /**
     * Gestiona el log de todos los controladores, modelos y base de datos.
     * @var fs_core_log 
     */
    private static $core_log;

    /**
     * Proporciona acceso directo a la base de datos.
     * Implementa la clase fs_mysql o fs_postgresql.
     * @var fs_db2
     */
    protected $db;

    /**
     * Clase que se utiliza para definir algunos valores por defecto:
     * codejercicio, codserie, coddivisa, etc...
     * @var fs_default_items
     */
    protected $default_items;

    /**
     * Nombre de la tabla en la base de datos.
     * @var string 
     */
    protected $table_name;

    /**
     * Columnas del XML de cada tabla, memorizadas por get_xml_table() para que
     * pre_migrate_data() pueda consultar la nulidad declarada sin cambiar su
     * firma (los modelos de plugin la sobrescriben con dos parámetros).
     * @var array<string, array<int, array{nombre: string, nulo: string}>>
     */
    private $xml_columns = [];

    /**
     * Charset/collation opcionales declarados por tabla en el XML
     * (`<charset>`/`<collation>`), memorizados por get_xml_table() para que
     * check_table() los pase al generador del CREATE. Ausentes = default de la BD.
     * @var array<string, array{charset: ?string, collation: ?string}>
     */
    private $xml_table_options = [];

    /**
     * Esta función sirve para eliminar los datos del objeto de la base de datos
     */
    abstract public function delete();

    /**
     * Esta función devuelve TRUE si los datos del objeto se encuentran
     * en la base de datos.
     */
    abstract public function exists();

    /**
     * Esta función sirve tanto para insertar como para actualizar
     * los datos del objeto en la base de datos.
     */
    abstract public function save();

    /**
     * Constructor.
     * @param string $table_name nombre de la tabla de la base de datos.
     */
    public function __construct($table_name)
    {
        $this->cache = new fs_cache();
        $this->db = new fs_db2();
        $this->table_name = $table_name;
        $this->default_items = new fs_default_items();

        if (!isset(self::$checked_tables)) {
            self::$base_dir = [];
            self::$core_log = new fs_core_log();

            self::$checked_tables = $this->cache->get_array('fs_checked_tables');
            if (!empty(self::$checked_tables)) {
                /// nos aseguramos de que existan todas las tablas que se suponen comprobadas
                foreach (self::$checked_tables as $ckt) {
                    if (!$this->db->table_exists($ckt)) {
                        $this->clean_checked_tables();
                        break;
                    }
                }
            }
        }

        if (!isset(self::$base_dir[$table_name])) {
            $this->get_base_dir($table_name);
        }

        if ($table_name != '' && !in_array($table_name, self::$checked_tables) && $this->check_table($table_name)) {
            self::$checked_tables[] = $table_name;
            $this->cache->set('fs_checked_tables', self::$checked_tables, 5400);
        }
    }

    /**
     * Vacía la lista de errores de los modelos.
     */
    public function clean_errors()
    {
        self::$core_log->clean_errors();
    }

    /**
     * Vacía la lista de mensajes de los modelos.
     */
    public function clean_messages()
    {
        self::$core_log->clean_messages();
    }

    /**
     * Compara dos números en coma flotante con una precisión de $precision,
     * devuelve TRUE si son iguales, FALSE en caso contrario.
     * @param double $f1
     * @param double $f2
     * @param integer $precision
     * @param boolean $round
     * @return boolean
     */
    public function floatcmp($f1, $f2, $precision = 10, $round = FALSE)
    {
        if ($round || !function_exists('bccomp')) {
            return (abs($f1 - $f2) < 6 / pow(10, $precision + 1));
        }

        return (bccomp((string) $f1, (string) $f2, $precision) == 0);
    }

    /**
     * Devuelve la lista de mensajes de error de los modelos.
     * @return array lista de errores.
     */
    public function get_errors()
    {
        return self::$core_log->get_errors();
    }

    /**
     * Devuelve la lista de mensajes de los modelos.
     * @return array
     */
    public function get_messages()
    {
        return self::$core_log->get_messages();
    }

    /**
     * Devuelve el valor entero de la variable $s,
     * o NULL si es NULL. La función intval() del php devuelve 0 si es NULL.
     * @param mixed $str
     * @return integer
     */
    public function intval($str)
    {
        return ($str === NULL) ? NULL : (int) $str;
    }

    /**
     * Esta función convierte:
     * < en &lt;
     * > en &gt;
     * " en &quot;
     * ' en &#39;
     *
     * Las comillas dobles se convierten por simetría con las simples
     * y para preservar el contrato documentado. var2str()/escape_string()
     * siguen siendo la única protección contra SQL injection.
     * @param string $txt
     * @return string
     */
    public function no_html($txt)
    {
        if ($txt === null) {
            return '';
        }

        $newt = str_replace(
            array('&', '"', "'", '<', '>'),
            array('&amp;', '&quot;', '&#39;', '&lt;', '&gt;'),
            $txt
        );

        return trim($newt);
    }

    /**
     * PostgreSQL guarda los valores TRUE como 't', MySQL como 1.
     * Esta función devuelve TRUE si el valor se corresponde con
     * alguno de los anteriores.
     * @param string $val
     * @return boolean
     */
    public function str2bool($val)
    {
        return ($val == 't' || $val == '1');
    }

    /**
     * Devuelve el nombre de la tabla de este modelo.
     * @return string
     */
    public function table_name()
    {
        return $this->table_name;
    }

    /**
     * Transforma una variable en una cadena de texto válida para ser
     * utilizada en una consulta SQL.
     * @param mixed $val
     * @return string
     */
    public function var2str($val)
    {
        return $this->db->var2str($val);
    }

    /**
     * Valor para un parámetro enlazado (?), con las mismas conversiones que
     * var2str(). Ver fs_db2::bind_value().
     * @param mixed $val
     * @return string|int|float|null
     */
    public function bind_value($val)
    {
        return $this->db->bind_value($val);
    }

    /**
     * Inserta o actualiza la fila de este modelo con sentencias preparadas.
     *
     * Los nombres de columna van en su propia lista, separados de los valores:
     * el SQL se construye sólo con ellos y ningún dato puede llegar al texto.
     *
     * @param string $key columna clave
     * @param list<string> $columns resto de columnas; cada una es también una propiedad del modelo
     */
    protected function save_row(string $key, array $columns, bool $exists): bool
    {
        $params = array_map(fn(string $column) => $this->bind_value($this->{$column}), $columns);

        if ($exists) {
            $sql = 'UPDATE ' . $this->table_name . ' SET ' . implode(' = ?, ', $columns) . ' = ? WHERE ' . $key . ' = ?;';
            $params[] = $this->bind_value($this->{$key});
        } else {
            $sql = 'INSERT INTO ' . $this->table_name . ' (' . $key . ', ' . implode(', ', $columns) . ')'
                . ' VALUES (?' . str_repeat(', ?', count($columns)) . ');';
            array_unshift($params, $this->bind_value($this->{$key}));
        }

        return (bool) $this->db->exec($sql, NULL, $params);
    }

    /**
     * Convierte una variable con contenido binario a texto.
     * Lo hace en base64.
     * @param mixed $val
     * @return string
     */
    protected function bin2str($val)
    {
        return is_null($val) ? 'NULL' : "'" . base64_encode($val) . "'";
    }

    /**
     * Comprueba y actualiza la estructura de la tabla si es necesario
     * @param string $table_name
     * @return boolean
     */
    protected function check_table($table_name)
    {
        $xml_cols = [];
        $xml_cons = [];

        if (!$this->get_xml_table($table_name, $xml_cols, $xml_cons)) {
            $this->new_error_msg('Error con el xml.');
            return FALSE;
        }

        if ($this->db->table_exists($table_name)) {
            $sql = $this->buildExistingTableSql($table_name, $xml_cols, $xml_cons);
            if ($sql === false) {
                return FALSE;
            }

            if ($sql !== '' && !$this->db->exec($sql, null, [], true)) {
                return $this->retryTableCheck($table_name, $xml_cols, $xml_cons, $sql);
            }

            return $this->finalizeTableSeed($table_name);
        }

        if (!$this->ensureInstallDependencies()) {
            return FALSE;
        }

        $createSql = $this->db->generate_table(
            $table_name,
            $xml_cols,
            $xml_cons,
            $this->xml_table_options[$table_name] ?? []
        );
        if ($createSql === false || $createSql === '') {
            $this->new_error_msg('Error al generar la tabla ' . $table_name . '.');

            return FALSE;
        }

        if (!$this->db->exec($createSql, null, [], false)) {
            return $this->retryTableCheck($table_name, $xml_cols, $xml_cons, $createSql);
        }

        return $this->finalizeTableSeed($table_name);
    }

    /**
     * Inserta datos por defecto cuando la tabla quedó vacía tras crear o sincronizar el esquema.
     */
    private function finalizeTableSeed(string $table_name): bool
    {
        try {
            $this->seed_if_empty();
        } catch (\RuntimeException $e) {
            $this->new_error_msg('Error al insertar datos por defecto en ' . $table_name . ': ' . $e->getMessage());

            return FALSE;
        }

        return TRUE;
    }

    /**
     * Genera el SQL necesario para sincronizar una tabla existente con su definición XML.
     * Ejecuta migraciones previas y elimina restricciones obsoletas como efecto secundario.
     */
    private function buildExistingTableSql($table_name, $xml_cols, $xml_cons)
    {
        if (!$this->db->check_table_aux($table_name)) {
            $this->new_error_msg('Error al convertir la tabla a InnoDB.');
            return false;
        }

        $this->pre_migrate_data($table_name, $xml_cons);

        $db_cons = $this->db->get_constraints($table_name);
        $sql2 = $this->db->compare_constraints($table_name, $xml_cons, $db_cons, TRUE);
        if ($sql2 != '') {
            if (!$this->db->exec($sql2, null, [], true)) {
                $this->new_error_msg(self::ERR_CHECK_TABLE . $table_name);
                return false;
            }
            $db_cons = $this->db->get_constraints($table_name);
        }

        $db_cols = $this->db->get_columns($table_name);
        $sql = $this->db->compare_columns($table_name, $xml_cols, $db_cols);
        $sql .= $this->db->compare_constraints($table_name, $xml_cons, $db_cons);

        return $sql;
    }

    /**
     * Reintenta la sincronización de tabla cuando el SQL inicial falla.
     * En instalaciones parciales la tabla puede aparecer entre intentos.
     */
    private function retryTableCheck($table_name, $xml_cols, $xml_cons, $original_sql)
    {
        $initial_error = $this->db->get_error_msg();

        if (!$this->db->table_exists($table_name)) {
            $this->new_error_msg(self::ERR_CHECK_TABLE . $table_name . self::SQL_LABEL . $original_sql . self::ERROR_LABEL . $initial_error . ']');
            return FALSE;
        }

        $this->pre_migrate_data($table_name, $xml_cons);

        $db_cons = $this->db->get_constraints($table_name);
        $sql2 = $this->db->compare_constraints($table_name, $xml_cons, $db_cons, TRUE);
        if ($sql2 != '' && !$this->db->exec($sql2, null, [], true)) {
            $this->new_error_msg(self::ERR_CHECK_TABLE . $table_name . self::SQL_LABEL . $sql2 . self::ERROR_LABEL . $this->db->get_error_msg() . ']');
            return FALSE;
        }

        $db_cons = $this->db->get_constraints($table_name);
        $db_cols = $this->db->get_columns($table_name);
        $retry_sql = $this->db->compare_columns($table_name, $xml_cols, $db_cols);
        $retry_sql .= $this->db->compare_constraints($table_name, $xml_cons, $db_cons);

        if ($retry_sql != '' && !$this->db->exec($retry_sql, null, [], true)) {
            $this->new_error_msg(self::ERR_CHECK_TABLE . $table_name . self::SQL_LABEL . $retry_sql . self::ERROR_LABEL . $this->db->get_error_msg() . ']');
            return FALSE;
        }

        $this->clear_error_msg($initial_error);
        return TRUE;
    }

    /**
     * Ejecuta migraciones de datos necesarias antes de aplicar restricciones.
     * Convierte cadenas vacías a NULL en columnas que tendrán restricción UNIQUE
     * o que participan en una FOREIGN KEY declarada en el XML, siempre que la
     * columna pueda ser nula.
     *
     * La nulidad se decide mirando la base de datos Y el XML: compare_columns()
     * corre después y puede convertir en nula una columna que hoy es NOT NULL,
     * así que basta con que cualquiera de las dos fuentes la declare nula.
     *
     * Un '' en una columna FK solo se normaliza cuando la tabla referenciada no
     * contiene '' como clave; si lo contiene, el valor es una referencia real y
     * convertirlo a NULL rompería la relación.
     */
    protected function pre_migrate_data($table_name, $xml_cons)
    {
        $table_name = (string) $table_name;

        \FSFramework\Database\FkDataSanitizer::normalizeEmptyStringsForConstraints(
            $this->db,
            $table_name,
            is_array($xml_cons) ? $xml_cons : [],
            $this->xml_columns[$table_name] ?? []
        );
    }

    /**
     * Limpia la lista de tablas comprobadas.
     */
    protected function clean_checked_tables()
    {
        self::$checked_tables = [];
        $this->cache->delete('fs_checked_tables');
    }

    /**
     * Elimina tablas concretas de la caché de tablas ya comprobadas.
     * Útil tras actualizar el esquema de un plugin.
     *
     * @param list<string> $tableNames
     */
    public static function forgetCheckedTables(array $tableNames): void
    {
        if ($tableNames === []) {
            return;
        }

        $cache = new fs_cache();

        if (!isset(self::$checked_tables)) {
            self::$checked_tables = $cache->get_array('fs_checked_tables');
            if (!is_array(self::$checked_tables)) {
                self::$checked_tables = [];
            }
        }

        self::$checked_tables = array_values(array_diff(self::$checked_tables, $tableNames));
        $cache->set('fs_checked_tables', self::$checked_tables, 5400);
    }

    /**
     * Devuelve un array con todas las fechas entre $first y $last.
     * @param string $first
     * @param string $last
     * @param string $step
     * @param string $format
     * @return array
     */
    protected function date_range($first, $last, $step = '+1 day', $format = 'd-m-Y')
    {
        $dates = [];
        $current = strtotime($first);
        $last = strtotime($last);

        while ($current <= $last) {
            $dates[] = date($format, $current);
            $current = strtotime($step, $current);
        }

        return $dates;
    }

    /**
     * Escapa las comillas de una cadena de texto.
     * @param string $str cadena de texto a escapar
     * @return string cadena de texto resultante
     */
    protected function escape_string($str = '')
    {
        return $this->db->escape_string($str);
    }

    /**
     * buscamos el xml de la tabla en los plugins
     * @param string $table_name
     */
    private function get_base_dir($table_name)
    {
        self::$base_dir[$table_name] = '';
        $plugins = $GLOBALS['plugins'] ?? [];
        if (!is_array($plugins) && !$plugins instanceof \Traversable) {
            return;
        }

        foreach ($plugins as $plugin) {
            if (file_exists('plugins/' . $plugin . '/model/table/' . $table_name . '.xml')) {
                self::$base_dir[$table_name] = 'plugins/' . $plugin . '/';
                break;
            }
        }
    }

    /**
     * Obtiene las columnas y restricciones del fichero xml para una tabla
     * @param string $table_name
     * @param array $columns
     * @param array $constraints
     * @return boolean
     */
    protected function get_xml_table($table_name, &$columns, &$constraints)
    {
        $filename = self::$base_dir[$table_name] . 'model/table/' . $table_name . '.xml';
        if (!file_exists($filename)) {
            $this->new_error_msg('Archivo ' . $filename . ' no encontrado.');
            return FALSE;
        }

        $xml = simplexml_load_string(file_get_contents('./' . $filename, FILE_USE_INCLUDE_PATH));
        if (!$xml) {
            $this->new_error_msg('Error al leer el archivo ' . $filename);
            return FALSE;
        }

        $charset = isset($xml->charset) ? trim((string) $xml->charset) : '';
        $collation = isset($xml->collation) ? trim((string) $xml->collation) : '';
        if ($charset !== '' || $collation !== '') {
            $this->xml_table_options[$table_name] = [
                'charset' => $charset !== '' ? $charset : null,
                'collation' => $collation !== '' ? $collation : null,
            ];
        }

        $return = FALSE;
        if ($xml->columna) {
            $i = 0;
            foreach ($xml->columna as $col) {
                $columns[$i]['nombre'] = (string) $col->nombre;
                $columns[$i]['tipo'] = (string) $col->tipo;

                $columns[$i]['nulo'] = 'YES';
                if ($col->nulo && strtolower($col->nulo) == 'no') {
                    $columns[$i]['nulo'] = 'NO';
                }

                if ($col->defecto == '') {
                    $columns[$i]['defecto'] = NULL;
                } else {
                    $columns[$i]['defecto'] = (string) $col->defecto;
                }

                $i++;
            }

            /// debe de haber columnas, sino es un fallo
            $return = TRUE;
        }

        if ($xml->restriccion) {
            $i = 0;
            foreach ($xml->restriccion as $col) {
                $constraints[$i]['nombre'] = (string) $col->nombre;
                $constraints[$i]['consulta'] = (string) $col->consulta;
                $i++;
            }
        }

        if ($return) {
            $this->xml_columns[$table_name] = $columns;
        }

        return $return;
    }

    /**
     * Comprueba dependencias antes de crear la tabla (p. ej. tablas referenciadas por FK).
     *
     * @return bool FALSE para abortar la creación de la tabla
     */
    protected function ensureInstallDependencies(): bool
    {
        return true;
    }

    /**
     * Garantiza que la tabla de un modelo relacionado exista (p. ej. claves foráneas en install()).
     *
     * @param class-string<fs_model> $modelClass
     * @return bool FALSE si la clase no es válida, no se puede instanciar o su tabla no quedó preparada
     */
    protected function ensureRelatedModelTable(string $modelClass): bool
    {
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, self::class, true)) {
            $this->new_error_msg('Modelo relacionado no válido: ' . $modelClass);
            return false;
        }

        $related = $this->instantiateRelatedModel($modelClass);
        if ($related === null) {
            return false;
        }

        $tableName = $related->table_name();
        if ($tableName === '') {
            $this->new_error_msg('Modelo relacionado sin nombre de tabla: ' . $modelClass);
            return false;
        }

        if (in_array($tableName, self::$checked_tables, true)) {
            return true;
        }

        $this->new_error_msg('No se pudo preparar la tabla del modelo relacionado: ' . $modelClass);
        return false;
    }

    /**
     * @param class-string<fs_model> $modelClass
     */
    private function instantiateRelatedModel(string $modelClass): ?fs_model
    {
        try {
            $reflection = new \ReflectionClass($modelClass);
            $constructor = $reflection->getConstructor();

            if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
                $this->new_error_msg(
                    'No se puede instanciar el modelo relacionado (constructor con parámetros obligatorios): ' . $modelClass
                );
                return null;
            }

            return new $modelClass();
        } catch (\Throwable $e) {
            error_log('No se pudo instanciar el modelo relacionado ' . $modelClass . ': ' . $e->getMessage());
            $this->new_error_msg('No se pudo instanciar el modelo relacionado: ' . $modelClass);
            return null;
        }
    }

    /**
     * Devuelve TRUE si la tabla del modelo tiene al menos una fila.
     */
    public function table_has_rows(): bool
    {
        if ($this->table_name === '' || !$this->db->table_exists($this->table_name)) {
            return false;
        }

        $rows = $this->db->select('SELECT 1 FROM ' . $this->table_name . ' LIMIT 1;');

        return !empty($rows);
    }

    /**
     * Inserta datos por defecto cuando la tabla existe pero está vacía.
     * Cubre el caso en que el esquema XML creó la tabla sin ejecutar install().
     */
    public function seed_if_empty(): bool
    {
        if ($this->table_has_rows()) {
            return false;
        }

        $sql = $this->install();
        if ($sql === '') {
            return false;
        }

        if (!$this->db->exec($sql, null, [], true)) {
            throw new \RuntimeException('Fallo al ejecutar install() en ' . $this->table_name);
        }

        return true;
    }

    /**
     * Esta función es llamada al crear una tabla.
     * Permite insertar valores en la tabla.
     */
    protected function install()
    {
        return '';
    }

    /**
     * Muestra al usuario un consejo.
     * @param string $msg
     */
    protected function new_advice($msg)
    {
        self::$core_log->new_advice($msg);
    }

    /**
     * Muestra al usuario un mensaje de error
     * @param string $msg mensaje de error
     */
    protected function new_error_msg($msg)
    {
        self::$core_log->new_error($msg);
        self::$core_log->save($msg);
    }

    /**
     * Elimina un mensaje de error concreto del listado de errores del modelo.
     * @param string $msg
     */
    protected function clear_error_msg($msg)
    {
        self::$core_log->clear_error($msg);
    }

    /**
     * Muestra al usuario un mensaje.
     * @param string $msg
     */
    protected function new_message($msg)
    {
        self::$core_log->new_message($msg);
    }

    /**
     * Devuelve una cadena de texto aleatorio de longitud $length
     * @param integer $length
     * @return string
     */
    protected function random_string($length = 10)
    {
        return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length);
    }

    /**
     * Convierte un texto a binario.
     * Lo hace con base64.
     * @param string $val
     * @return null|string
     */
    protected function str2bin($val)
    {
        return is_null($val) ? NULL : base64_decode($val);
    }
}
