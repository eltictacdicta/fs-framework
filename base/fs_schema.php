<?php
/**
 * This file is part of FSFramework
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

/**
 * Gestiona los esquemas de tablas desde archivos XML
 * 
 * Compatible con el formato de FacturaScripts y mejora la creación
 * de tablas con soporte para MySQL y PostgreSQL.
 * 
 * Uso:
 *   // Crear tabla desde XML
 *   fs_schema::createFromXml('model/table/clientes.xml');
 *   
 *   // Verificar si tabla existe
 *   if (fs_schema::tableExists('clientes')) { ... }
 *   
 *   // Instalar tablas del core
 *   fs_schema::installCoreTables();
 * 
 * @author Javier Trujillo <mistertekcom@gmail.com>
 */
class fs_schema
{
    /** @var array<string, true> */
    private static array $protectedTableNames = [];

    private const SQL_LINE_SEPARATOR = ",\n  ";
    private const SQL_DEFAULT = ' DEFAULT ';

    /**
     * Marks a failed statement inside the flat syncTable() result so
     * collectSyncTableChanges() routes it to the `errors` channel instead of
     * reporting it as a successful change.
     */
    private const SYNC_ERROR_PREFIX = '[sync-error] ';
    private const CORE_TABLE_FILES = [
        'fs_pages.xml',
        'fs_users.xml',
        'fs_roles.xml',
        'fs_access.xml',
        'fs_roles_access.xml',
        'fs_roles_users.xml',
        'fs_vars.xml',
        'fs_user_tokens.xml',
    ];
    private const CORE_MODEL_MAP = [
        'fs_pages' => ['file' => 'model/fs_page.php', 'class' => 'fs_page'],
        'fs_users' => ['file' => 'model/fs_user.php', 'class' => 'fs_user'],
        'fs_roles' => ['file' => 'model/fs_rol.php', 'class' => 'fs_rol'],
        'fs_access' => ['file' => 'model/fs_access.php', 'class' => 'fs_access'],
        'fs_roles_access' => ['file' => 'model/fs_rol_access.php', 'class' => 'fs_rol_access'],
        'fs_roles_users' => ['file' => 'model/fs_rol_user.php', 'class' => 'fs_rol_user'],
        'fs_vars' => ['file' => 'model/fs_var.php', 'class' => 'fs_var'],
        'fs_user_tokens' => ['file' => 'model/fs_user_token.php', 'class' => 'fs_user_token'],
    ];

    /**
     * Mapeo de tipos PostgreSQL a MySQL
     * @var array
     */
    private static $typeMapping = [
        'character varying' => 'VARCHAR',
        'character' => 'CHAR',
        'text' => 'TEXT',
        'integer' => 'INT',
        'smallint' => 'SMALLINT',
        'bigint' => 'BIGINT',
        'boolean' => 'TINYINT(1)',
        'double precision' => 'DOUBLE',
        'real' => 'FLOAT',
        'numeric' => 'DECIMAL',
        'date' => 'DATE',
        'time' => 'TIME',
        'timestamp' => 'TIMESTAMP',
        'datetime' => 'DATETIME',
        'bytea' => 'BLOB',
        'serial' => 'INT AUTO_INCREMENT',
    ];

    /**
     * @var fs_db2|null
     */
    private static $db = null;

    /**
     * Obtiene la instancia de base de datos
     * 
     * @return fs_db2
     */
    private static function getDb()
    {
        if (self::$db === null) {
            self::$db = new fs_db2();
        }
        return self::$db;
    }

    /**
     * Verifica si estamos usando MySQL
     * 
     * @return bool
     */
    private static function isMySQL()
    {
        return defined('FS_DB_TYPE') && strtolower(FS_DB_TYPE) === 'mysql';
    }

    /**
     * Crea una tabla desde un archivo XML
     * 
     * @param string $xmlFile Ruta al archivo XML
     * @return bool
     * @throws Exception Si el archivo no existe o hay error de parseo
     */
    public static function createFromXml($xmlFile)
    {
        if (!file_exists($xmlFile)) {
            throw new Exception("Archivo XML no encontrado: {$xmlFile}");
        }

        $xml = simplexml_load_file($xmlFile);
        if ($xml === false) {
            throw new Exception("Error al parsear XML: {$xmlFile}");
        }

        $tableName = pathinfo($xmlFile, PATHINFO_FILENAME);
        
        return self::createTable($tableName, $xml);
    }

    /**
     * Crea una tabla desde un objeto SimpleXML
     * 
     * @param string $tableName Nombre de la tabla
     * @param SimpleXMLElement $xml Definición XML
     * @return bool
     */
    public static function createTable($tableName, $xml)
    {
        self::requireIdentifier((string) $tableName);
        $isMySQL = self::isMySQL();
        $columns = self::collectColumns($xml, $isMySQL);
        $constraints = self::collectConstraints($xml, $isMySQL);

        if (empty($columns)) {
            return false;
        }
        $sql = self::buildCreateTableSql($tableName, $columns, $constraints, $isMySQL, self::declaredTableCharset($xml));

        try {
            $db = self::getDb();
            return $db->exec($sql);
        } catch (Exception $e) {
            $code = (string) $e->getCode();
            if ($code === '1050' || strtoupper($code) === '42P07') {
                return true;
            }
            throw $e;
        }
    }

    /** Los nombres de tabla y columna del XML se interpolan en el DDL. */
    private static function requireIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_$]{0,63}$/D', $identifier)) {
            throw new \InvalidArgumentException('Invalid SQL identifier: ' . $identifier);
        }

        return $identifier;
    }

    private static function collectColumns($xml, $isMySQL)
    {
        $columns = [];
        if (!isset($xml->columna)) {
            return $columns;
        }

        foreach ($xml->columna as $col) {
            $colDef = self::parseColumn($col, $isMySQL);
            if ($colDef) {
                $columns[] = $colDef;
            }
        }

        return $columns;
    }

    /**
     * Recolecta restricciones SQL desde XML.
     *
     * @param SimpleXMLElement $xml Definición XML
     * @param bool $isMySQL Si es MySQL
     * @param bool $validateFks Si true, valida que la tabla referenciada exista (requiere conexión DB)
     * @return array
     */
    private static function collectConstraints($xml, $isMySQL, bool $validateFks = true)
    {
        $constraints = [];
        if (!isset($xml->restriccion)) {
            return $constraints;
        }

        $db = null;
        if ($validateFks) {
            $db = self::getDb();
        }

        foreach ($xml->restriccion as $rest) {
            $name = (string) $rest->nombre;
            $query = (string) $rest->consulta;
            if (stripos($query, 'PRIMARY KEY') !== false || stripos($query, 'UNIQUE') !== false) {
                $constraints[] = $query;
                continue;
            }

            if (stripos($query, 'FOREIGN KEY') !== false) {
                $localColInfo = self::resolveLocalFkColumnInfo($xml, $isMySQL, $query);
                self::addForeignKeyConstraint($query, $name, $db, $constraints, $isMySQL, $validateFks, $localColInfo);
            }
        }

        return $constraints;
    }

    /**
     * Resolves the local FK column info from the XML (never from
     * information_schema: the local table does not exist yet in the CREATE
     * path).
     *
     * When the table XML declares an optional `<charset>`/`<collation>`, the
     * local column inherits it and the validator performs a REAL
     * charset/collation comparison against the referenced column. When nothing
     * is declared, both stay null (unknown = compatible) exactly as before.
     *
     * @param SimpleXMLElement $xml Definición XML
     * @param bool $isMySQL Si es MySQL
     * @param string $query Consulta de la constraint
     * @return array{name?: string, type?: string, charset?: ?string, collation?: ?string}
     */
    private static function resolveLocalFkColumnInfo($xml, $isMySQL, $query)
    {
        $parts = \FSFramework\Database\FkCompatibilityValidator::parseFkParts($query);
        if ($parts === null || !isset($xml->columna)) {
            return [];
        }

        foreach ($xml->columna as $col) {
            if ((string) $col->nombre !== $parts['localColumn']) {
                continue;
            }

            $type = (string) $col->tipo;
            if ($type === '') {
                return [];
            }

            $declared = \FSFramework\Database\TableCharsetOptions::fromArray(self::declaredTableCharset($xml));

            return [
                'name' => $parts['localColumn'],
                'type' => self::convertType($type, $isMySQL),
                'charset' => $declared['charset'],
                'collation' => $declared['collation'],
            ];
        }

        return [];
    }

    /**
     * Lee los elementos opcionales `<charset>`/`<collation>` de la tabla. La
     * validación de identificador vive en TableCharsetOptions (se aplica al
     * construir la cláusula y al resolver la compatibilidad de FK).
     *
     * @param SimpleXMLElement $xml Definición XML
     * @return array{charset: ?string, collation: ?string}
     */
    private static function declaredTableCharset($xml): array
    {
        return [
            'charset' => isset($xml->charset) ? (string) $xml->charset : null,
            'collation' => isset($xml->collation) ? (string) $xml->collation : null,
        ];
    }

    /**
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     */
    private static function buildCreateTableSql($tableName, array $columns, array $constraints, $isMySQL, array $tableOptions = [])
    {
        $quote = $isMySQL ? '`' : '"';
        $sql = "CREATE TABLE IF NOT EXISTS {$quote}{$tableName}{$quote} (\n";
        $sql .= "  " . implode(self::SQL_LINE_SEPARATOR, $columns);
        if (!empty($constraints)) {
            $sql .= self::SQL_LINE_SEPARATOR . implode(self::SQL_LINE_SEPARATOR, $constraints);
        }
        $sql .= "\n)";

        if ($isMySQL) {
            $sql .= self::getMysqlTableOptions($tableOptions);
        }

        return $sql;
    }

    /**
     * Devuelve las opciones ENGINE/CHARSET/COLLATE para MySQL.
     *
     * El charset/collation declarados en el XML tienen prioridad; si la tabla no
     * declara nada, se usa la configuración real de la base de datos para
     * mantener consistencia con las tablas creadas por fs_mysql::generate_table().
     *
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     * @return string
     */
    private static function getMysqlTableOptions(array $tableOptions = [])
    {
        $charset = 'utf8mb4';
        $collation = 'utf8mb4_unicode_ci';

        try {
            $db = self::getDb();
            $dbConf = $db->select("SELECT @@character_set_database AS db_charset, @@collation_database AS db_collation;");
            if (!empty($dbConf)) {
                $dbCharset = isset($dbConf[0]['db_charset']) ? $dbConf[0]['db_charset'] : '';
                $dbCollation = isset($dbConf[0]['db_collation']) ? $dbConf[0]['db_collation'] : '';

                if (preg_match('/^[a-z0-9_]+$/i', $dbCharset)) {
                    $charset = strtolower($dbCharset);
                }
                if (preg_match('/^[a-z0-9_]+$/i', $dbCollation)) {
                    $collation = strtolower($dbCollation);
                }
            }
        } catch (\Throwable $e) {
            // fallback to defaults
        }

        $declared = \FSFramework\Database\TableCharsetOptions::fromArray($tableOptions);

        return ' ' . \FSFramework\Database\TableCharsetOptions::mysqlClause($declared, $charset, $collation);
    }

    /**
     * Parsea una columna XML y devuelve la definición SQL
     * 
     * @param SimpleXMLElement $col Elemento columna
     * @param bool $isMySQL Si es MySQL
     * @return string
     */
    private static function parseColumn($col, $isMySQL)
    {
        $name = self::requireIdentifier((string) $col->nombre);
        $type = (string) $col->tipo;
        $nullable = !isset($col->nulo) || strtoupper((string) $col->nulo) !== 'NO';
        $default = isset($col->defecto) ? (string) $col->defecto : null;

        $sqlType = self::convertType($type, $isMySQL);
        $normalizedDefault = self::normalizeDefault($default, $sqlType, $isMySQL);

        $quote = $isMySQL ? '`' : '"';
        $def = "{$quote}{$name}{$quote} {$sqlType}";

        if (!$nullable) {
            $def .= " NOT NULL";
        }

        return $def . self::buildDefaultClause($normalizedDefault, $isMySQL);
    }

    private static function buildDefaultClause($normalizedDefault, $isMySQL)
    {
        if ($normalizedDefault === null || $normalizedDefault === '') {
            return '';
        }

        $upper = strtoupper($normalizedDefault);

        if ($upper === 'TRUE' || $upper === 'FALSE') {
            $val = $isMySQL ? ($upper === 'TRUE' ? '1' : '0') : $upper;
            return self::SQL_DEFAULT . $val;
        }

        if (is_numeric($normalizedDefault)) {
            return self::SQL_DEFAULT . $normalizedDefault;
        }

        if (in_array($upper, ['CURRENT_TIMESTAMP', 'NOW()', 'CURRENT_TIME', 'CURRENT_DATE', 'NULL'])) {
            return self::SQL_DEFAULT . $upper;
        }

        $escaped = str_replace("'", "''", $normalizedDefault);
        return self::SQL_DEFAULT . "'{$escaped}'";
    }

    /**
     * Normaliza el valor por defecto según motor y tipo de columna.
     *
     * @param string|null $default
     * @param string $sqlType
     * @param bool $isMySQL
     * @return string|null
     */
    private static function normalizeDefault($default, $sqlType, $isMySQL)
    {
        if ($default === null) {
            return null;
        }

        $default = trim((string) $default);
        if ($default === '') {
            return $default;
        }

        if (!$isMySQL) {
            return $default;
        }

        // nextval() es de PostgreSQL; en MySQL AUTO_INCREMENT no necesita default
        if (stripos($default, 'nextval(') !== false) {
            return null;
        }

        // Eliminar type casts de PostgreSQL: 'valor'::tipo → valor
        if (preg_match("/^'(.*?)'::/", $default, $m)) {
            $default = $m[1];
        } elseif (strpos($default, '::') !== false) {
            $default = preg_replace('/::.*$/', '', $default);
        }

        $type = strtolower(trim($sqlType));
        $type = preg_replace('/\(.*/', '', $type);

        $upperDefault = strtoupper($default);
        if (in_array($upperDefault, ['NOW()', 'CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP()'])) {
            if ($type === 'time') {
                return 'CURRENT_TIME';
            }

            if ($type === 'date') {
                return 'CURRENT_DATE';
            }

            return 'CURRENT_TIMESTAMP';
        }

        return $default;
    }

    /**
     * Convierte un tipo de datos PostgreSQL a MySQL
     * 
     * @param string $type Tipo original
     * @param bool $isMySQL Si es MySQL
     * @return string
     */
    private static function convertType($type, $isMySQL)
    {
        if (!$isMySQL) {
            return $type;
        }

        // Extraer tipo base y longitud. The optional time-zone qualifier comes
        // after the length in PostgreSQL (`timestamp(6) with time zone`), and
        // MySQL has no time-zone-aware temporal type, so both `with` and
        // `without` are stripped before the mapping lookup. This keeps the
        // fallback from ever emitting invalid MySQL DDL such as
        // `TIMESTAMP WITH TIME ZONE`.
        $matches = [];
        if (preg_match('/^([a-z\s]+?)(?:\((\d+(?:,\d+)?)\))?(?:\s+(?:with|without)\s+time\s+zone)?$/i', trim($type), $matches)) {
            $baseType = strtolower(trim($matches[1]));
            $length = isset($matches[2]) ? $matches[2] : null;

            // Buscar en el mapeo
            foreach (self::$typeMapping as $pgType => $mysqlType) {
                // Exact match: mapping keys are exact, so declaration order never affects the result.
                if ($baseType === $pgType) {
                    if ($length && strpos($mysqlType, '(') === false) {
                        return "{$mysqlType}({$length})";
                    }
                    return $mysqlType;
                }
            }
        }

        // Si no se encuentra, devolver el tipo original en mayúsculas
        return strtoupper($type);
    }

    /**
     * Helper to validate and add a foreign key constraint.
     * If the REFERENCES pattern matches and the referenced table exists, the
     * constraint is pushed into $constraints. Otherwise a warning is logged
     * with the constraint name and raw query so issues are visible.
     *
     * @param string $query
     * @param string $name
     * @param fs_db2 $db
     * @param array &$constraints
     * @param bool $isMySQL
     * @param bool $validateFks
     * @param array{name?: string, type?: string, charset?: ?string, collation?: ?string} $localColInfo
     * @return void
     */
    private static function addForeignKeyConstraint($query, $name, $db, array & $constraints, bool $isMySQL, bool $validateFks, array $localColInfo = [])
    {
        $quote = $isMySQL ? '`' : '"';
        $constraintSql = "CONSTRAINT {$quote}{$name}{$quote} " . $query;

        if (!$validateFks) {
            $constraints[] = $constraintSql;
            return;
        }

        $refTable = self::extractReferencedTable($query);

        if ($refTable === null) {
            error_log("Advertencia: Foreign key '{$name}' omitida - patrón REFERENCES no coincide. Query: {$query}");
            return;
        }

        if ($refTable === '') {
            error_log("Advertencia: Foreign key '{$name}' omitida - nombre de tabla referenciada vacío. Query: {$query}");
            return;
        }

        if (!$db || !$db->table_exists($refTable)) {
            error_log("Advertencia: Foreign key '{$name}' omitida - tabla referenciada '{$refTable}' no existe. Query: {$query}");
            return;
        }

        if ($localColInfo !== [] && $db) {
            $validator = new \FSFramework\Database\FkCompatibilityValidator($db, $isMySQL);
            if (!$validator->isFkCompatible($query, $localColInfo)) {
                return;
            }
        }

        $constraints[] = $constraintSql;
    }

    private static function extractReferencedTable(string $query): ?string
    {
        if (!preg_match('/REFERENCES\s+(?:`([^`]+)`|"([^"]+)"|([A-Za-z0-9_\.]+))/i', $query, $matches)) {
            return null;
        }

        $refTable = ($matches[1] ?? '') ?: ($matches[2] ?? '') ?: ($matches[3] ?? '');

        if (strpos($refTable, '.') !== false) {
            $parts = explode('.', $refTable);
            $refTable = end($parts);
        }

        return trim($refTable, '"`');
    }

    /**
     * Verifica si una tabla existe
     * 
     * @param string $tableName Nombre de la tabla
     * @return bool
     */
    public static function tableExists($tableName)
    {
        try {
            $db = self::getDb();
            return $db->table_exists($tableName);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Elimina una tabla
     * 
     * @param string $tableName Nombre de la tabla
     * @return bool
     */
    public static function dropTable($tableName)
    {
        if (self::isProtectedTable($tableName)) {
            error_log(
                '[fs_schema] BLOCKED dropTable on protected data table: ' . $tableName
                . '. Remove it from the protected registry only for controlled maintenance.'
            );

            return false;
        }

        try {
            $db = self::getDb();
            $quote = self::isMySQL() ? '`' : '"';
            return $db->exec("DROP TABLE IF EXISTS {$quote}{$tableName}{$quote}");
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Registers a table whose DROP must be blocked during normal operation.
     */
    public static function registerProtectedTable(string $tableName): void
    {
        $normalized = strtolower(trim($tableName));
        if ($normalized === '') {
            return;
        }

        self::$protectedTableNames[$normalized] = true;
    }

    /**
     * @param list<string> $tableNames
     */
    public static function registerProtectedTables(array $tableNames): void
    {
        foreach ($tableNames as $tableName) {
            self::registerProtectedTable($tableName);
        }
    }

    public static function isProtectedTable(string $tableName): bool
    {
        return isset(self::$protectedTableNames[strtolower(trim($tableName))]);
    }

    public static function unregisterProtectedTable(string $tableName): void
    {
        unset(self::$protectedTableNames[strtolower(trim($tableName))]);
    }

    /**
     * Obtiene las columnas de una tabla
     * 
     * @param string $tableName Nombre de la tabla
     * @return array
     */
    public static function getColumns($tableName)
    {
        $db = self::getDb();
        return $db->get_columns($tableName);
    }

    /**
     * Obtiene las restricciones de una tabla
     * 
     * @param string $tableName Nombre de la tabla
     * @return array
     */
    public static function getConstraints($tableName)
    {
        $db = self::getDb();
        return $db->get_constraints($tableName);
    }

    /**
     * Compara y actualiza una tabla con su definición XML
     * 
     * @param string $tableName Nombre de la tabla
     * @param string $xmlFile Ruta al archivo XML
     * @return array Cambios realizados
     */
    public static function syncTable($tableName, $xmlFile)
    {
        $changes = [];
        
        if (!file_exists($xmlFile)) {
            return ['error' => "Archivo XML no encontrado: {$xmlFile}"];
        }

        $xml = simplexml_load_file($xmlFile);
        if ($xml === false) {
            return ['error' => "Error al parsear XML: {$xmlFile}"];
        }

        // Si la tabla no existe, crearla
        if (!self::tableExists($tableName)) {
            if (self::createTable($tableName, $xml)) {
                $changes[] = "Tabla {$tableName} creada";
            }
            return $changes;
        }

        $db = self::getDb();
        $dbColumns = $db->get_columns($tableName);
        self::syncColumns($db, $tableName, $xml, $dbColumns, $changes);
        self::syncConstraints($db, $tableName, $xml, $changes);

        return $changes;
    }

    /**
     * Sincroniza todas las tablas definidas en XML de un directorio de plugin.
     *
     * @return array{
     *     changes: list<string>,
     *     errors: list<string>,
     *     tables: list<string>,
     *     error?: string
     * }
     */
    public static function syncPluginTables(string $tableDir): array
    {
        $result = [
            'changes' => [],
            'errors' => [],
            'tables' => [],
        ];

        if (!is_dir($tableDir)) {
            return $result;
        }

        $xmlFiles = glob($tableDir . '/*.xml');
        if ($xmlFiles === false || $xmlFiles === []) {
            return $result;
        }

        sort($xmlFiles);
        foreach ($xmlFiles as $xmlFile) {
            $tableName = pathinfo($xmlFile, PATHINFO_FILENAME);
            $result['tables'][] = $tableName;
            self::collectSyncTableChanges($tableName, $xmlFile, $result);
        }

        // Second pass: parent tables may now exist for deferred foreign keys.
        foreach ($xmlFiles as $xmlFile) {
            $tableName = pathinfo($xmlFile, PATHINFO_FILENAME);
            self::collectSyncTableChanges($tableName, $xmlFile, $result);
        }

        return $result;
    }

    /**
     * Lo que syncPluginTables() cambiaría en las tablas de un directorio, sin ejecutar nada.
     *
     * @return list<array{tabla: string, mensaje: string, sql: string}>
     */
    public static function pendingTableChanges(string $tableDir): array
    {
        $pending = [];
        $db = self::getDb();
        foreach (glob($tableDir . '/*.xml') ?: [] as $xmlFile) {
            $tableName = pathinfo($xmlFile, PATHINFO_FILENAME);
            $xml = simplexml_load_file($xmlFile);
            if ($xml === false) {
                $pending[] = ['tabla' => $tableName, 'mensaje' => 'XML no válido: ' . basename($xmlFile), 'sql' => ''];
                continue;
            }
            if (!self::tableExists($tableName)) {
                $pending[] = ['tabla' => $tableName, 'mensaje' => 'Falta la tabla', 'sql' => ''];
                continue;
            }

            $cols = [];
            foreach ($xml->columna ?? [] as $col) {
                $cols[] = [
                    'nombre' => (string) $col->nombre,
                    'tipo' => (string) $col->tipo,
                    'nulo' => isset($col->nulo) ? (string) $col->nulo : 'YES',
                    'defecto' => isset($col->defecto) ? (string) $col->defecto : null,
                ];
            }
            $sql = (string) $db->compare_columns($tableName, $cols, $db->get_columns($tableName));
            if ($sql !== '') {
                $pending[] = ['tabla' => $tableName, 'mensaje' => 'Columnas distintas del XML', 'sql' => $sql];
            }

            $cons = [];
            foreach ($xml->restriccion ?? [] as $rest) {
                $cons[] = ['nombre' => (string) $rest->nombre, 'consulta' => (string) $rest->consulta];
            }
            if ($cons !== []) {
                $sql = (string) $db->compare_constraints($tableName, $cons, $db->get_constraints($tableName));
                if ($sql !== '') {
                    $pending[] = ['tabla' => $tableName, 'mensaje' => 'Restricciones distintas del XML', 'sql' => $sql];
                }
            }
        }

        return $pending;
    }

    /**
     * @param array{changes: list<string>, errors: list<string>, tables: list<string>} $result
     */
    private static function collectSyncTableChanges(string $tableName, string $xmlFile, array &$result): void
    {
        try {
            $changes = self::syncTable($tableName, $xmlFile);
            if (isset($changes['error'])) {
                $result['errors'][] = (string) $changes['error'];
                return;
            }

            foreach ($changes as $change) {
                if (!is_string($change) || $change === '') {
                    continue;
                }

                if (str_starts_with($change, self::SYNC_ERROR_PREFIX)) {
                    $result['errors'][] = $change;
                    continue;
                }

                $result['changes'][] = $change;
            }
        } catch (Exception $e) {
            $result['errors'][] = basename($xmlFile) . ': ' . $e->getMessage();
        }
    }

    private static function syncColumns($db, $tableName, $xml, $dbColumns, array &$changes)
    {
        $xmlColumns = [];
        if (isset($xml->columna)) {
            foreach ($xml->columna as $col) {
                $xmlColumns[] = [
                    'nombre' => (string) $col->nombre,
                    'tipo' => (string) $col->tipo,
                    'nulo' => isset($col->nulo) ? (string) $col->nulo : 'YES',
                    'defecto' => isset($col->defecto) ? (string) $col->defecto : null,
                ];
            }
        }

        $sql = $db->compare_columns($tableName, $xmlColumns, $dbColumns);
        if (empty($sql)) {
            return;
        }

        if ($db->exec($sql, null, [], true)) {
            $changes[] = "Columnas actualizadas en {$tableName}";
            return;
        }

        $changes[] = self::statementFailure(
            "Error al actualizar las columnas de {$tableName}",
            (string) $sql,
            self::dbErrorMessage($db)
        );
    }

    private static function syncConstraints($db, $tableName, $xml, array &$changes)
    {
        if (!isset($xml->restriccion)) {
            return;
        }

        $dbConstraints = $db->get_constraints($tableName);
        $xmlConstraints = [];
        foreach ($xml->restriccion as $rest) {
            $xmlConstraints[] = [
                'nombre' => (string) $rest->nombre,
                'consulta' => (string) $rest->consulta,
            ];
        }

        $xmlColumns = [];
        if (isset($xml->columna)) {
            foreach ($xml->columna as $col) {
                $xmlColumns[] = [
                    'nombre' => (string) $col->nombre,
                    'nulo' => isset($col->nulo) ? (string) $col->nulo : 'YES',
                ];
            }
        }

        // The fs_schema path never ran fs_model::pre_migrate_data(), so an
        // empty string in a column about to receive a constraint would make the
        // ADD fail (MySQL errno 1452). Normalise it first, reusing the same
        // guarded logic the model path uses.
        $sanitization = \FSFramework\Database\FkDataSanitizer::normalizeEmptyStringsForConstraints(
            $db,
            (string) $tableName,
            $xmlConstraints,
            $xmlColumns
        );
        foreach ($sanitization['failures'] as $failure) {
            $changes[] = self::statementFailure(
                "Error al normalizar los datos de {$tableName} antes de las restricciones",
                (string) $failure['sql'],
                (string) $failure['error']
            );
        }

        $sql = $db->compare_constraints($tableName, $xmlConstraints, $dbConstraints);
        if (empty($sql)) {
            return;
        }

        if ($db->exec($sql, null, [], true)) {
            $changes[] = "Restricciones actualizadas en {$tableName}";
            return;
        }

        // A failed ALTER used to be swallowed here (there was no else), which is
        // how a constraint error such as MySQL 1452 stayed invisible.
        $changes[] = self::statementFailure(
            "Error al actualizar las restricciones de {$tableName}",
            (string) $sql,
            self::dbErrorMessage($db)
        );
    }

    /**
     * Builds and logs the message for a failed schema statement. The prefix is
     * what makes collectSyncTableChanges() route the entry to the errors
     * channel rather than reporting it as a successful change.
     */
    private static function statementFailure(string $context, string $sql, string $dbError): string
    {
        $message = self::SYNC_ERROR_PREFIX . $context
            . ' [SQL: ' . $sql . ']'
            . ' [Error: ' . $dbError . ']';

        error_log($message);

        return $message;
    }

    private static function dbErrorMessage($db): string
    {
        if (is_object($db) && method_exists($db, 'get_error_msg')) {
            return (string) $db->get_error_msg();
        }

        return '';
    }

    /**
     * Instala todas las tablas del sistema desde los archivos XML
     * 
     * @param string|null $tableDir Directorio de tablas (opcional)
     * @return array Resultados de instalación
     */
    public static function installCoreTables($tableDir = null)
    {
        $results = [];
        $folder = defined('FS_FOLDER') ? FS_FOLDER : '.';
        
        if ($tableDir === null) {
            $tableDir = $folder . '/model/table';
        }
        
        if (!is_dir($tableDir)) {
            return ['error' => 'Directorio de tablas no encontrado: ' . $tableDir];
        }

        // Orden de instalación (por dependencias)
        $order = self::CORE_TABLE_FILES;

        // Primero instalar en orden
        foreach ($order as $file) {
            $path = $tableDir . '/' . $file;
            if (file_exists($path)) {
                try {
                    self::createFromXml($path);
                    $results[$file] = 'OK';
                } catch (Exception $e) {
                    $results[$file] = 'ERROR: ' . $e->getMessage();
                }
            }
        }

        // Luego instalar el resto
        foreach (glob($tableDir . '/*.xml') as $file) {
            $filename = basename($file);
            if (!isset($results[$filename])) {
                try {
                    self::createFromXml($file);
                    $results[$filename] = 'OK';
                } catch (Exception $e) {
                    $results[$filename] = 'ERROR: ' . $e->getMessage();
                }
            }
        }

        return $results;
    }

    /**
     * Verifica y crea únicamente tablas core faltantes.
     *
     * @param string|null $tableDir Directorio de tablas (opcional)
     * @return array Resultado con tablas creadas y errores
     */
    public static function selfHealCoreTables($tableDir = null)
    {
        $results = [
            'checked' => [],
            'created' => [],
            'errors' => [],
        ];

        self::loadModelDependencies();

        $folder = defined('FS_FOLDER') ? FS_FOLDER : '.';
        $tableDir = $tableDir ?? $folder . '/model/table';

        if (!is_dir($tableDir)) {
            $results['errors'][] = 'Directorio de tablas no encontrado: ' . $tableDir;
            return $results;
        }

        $db = self::getDb();
        $tables = $db->list_tables();
        if ($tables === false) {
            $results['errors'][] = 'No se pudo obtener la lista de tablas para self-heal.';
            return $results;
        }

        foreach (self::CORE_TABLE_FILES as $xmlFile) {
            $tableName = pathinfo($xmlFile, PATHINFO_FILENAME);
            $results['checked'][] = $tableName;

            if ($db->table_exists($tableName, $tables)) {
                continue;
            }

            self::healCoreTable($tableName, $folder, $db, $tables, $results);
        }

        return $results;
    }

    private static function loadModelDependencies()
    {
        $folder = defined('FS_FOLDER') ? FS_FOLDER : '.';

        if (!class_exists('fs_model', false)) {
            require_once $folder . '/base/fs_model.php';
        }

        if (!class_exists('fs_model_autoloader', false) && file_exists($folder . '/base/fs_model_autoloader.php')) {
            require_once $folder . '/base/fs_model_autoloader.php';
        }

        if (class_exists('fs_model_autoloader', false)) {
            fs_model_autoloader::register(false);
        }
    }

    private static function healCoreTable($tableName, $folder, $db, &$tables, array &$results)
    {
        if (!isset(self::CORE_MODEL_MAP[$tableName])) {
            $results['errors'][] = 'No hay mapeo de modelo para tabla: ' . $tableName;
            return;
        }

        $modelInfo = self::CORE_MODEL_MAP[$tableName];
        $modelPath = $folder . '/' . $modelInfo['file'];
        $modelClass = $modelInfo['class'];

        if (!class_exists($modelClass, false)) {
            if (!file_exists($modelPath)) {
                $results['errors'][] = 'Modelo no encontrado: ' . $modelPath;
                return;
            }
            require_once $modelPath;
        }

        try {
            $model = new $modelClass();
            if (!$model instanceof fs_model) {
                $results['errors'][] = 'El modelo ' . $modelClass . ' no extiende fs_model.';
                return;
            }

            $tables = $db->list_tables();
            if ($tables !== false && $db->table_exists($tableName, $tables)) {
                $results['created'][] = $tableName;
            } else {
                $results['errors'][] = 'La tabla ' . $tableName . ' no se pudo crear mediante el modelo ' . $modelClass;
            }
        } catch (\Throwable $e) {
            $results['errors'][] = $tableName . ': ' . $e->getMessage();
        }
    }

    /**
     * Genera SQL CREATE TABLE desde XML (sin ejecutar).
     *
     * Cuando $validateFks es true se puede requerir acceso a base de datos
     * para validar tablas referenciadas por claves foráneas.
     *
     * @param string $xmlFile Ruta al archivo XML
     * @param bool $validateFks Si true valida FKs contra DB; si false no accede a DB para validar FKs
     * @return string SQL generado
     */
    public static function generateSql($xmlFile, bool $validateFks = true)
    {
        if (!file_exists($xmlFile)) {
            throw new Exception("Archivo XML no encontrado: {$xmlFile}");
        }

        $xml = simplexml_load_file($xmlFile);
        if ($xml === false) {
            throw new Exception("Error al parsear XML: {$xmlFile}");
        }

        $tableName = pathinfo($xmlFile, PATHINFO_FILENAME);
        $isMySQL = self::isMySQL();
        $columns = self::collectColumns($xml, $isMySQL);
        $constraints = self::collectConstraints($xml, $isMySQL, $validateFks);

        return self::buildCreateTableSql($tableName, $columns, $constraints, $isMySQL, self::declaredTableCharset($xml));
    }

    /**
     * Añade un tipo al mapeo
     * 
     * @param string $pgType Tipo PostgreSQL
     * @param string $mysqlType Tipo MySQL equivalente
     * @return void
     */
    public static function addTypeMapping($pgType, $mysqlType)
    {
        self::$typeMapping[$pgType] = $mysqlType;
    }
}
