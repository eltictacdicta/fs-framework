<?php
/**
 * This file is part of FSFramework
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

declare(strict_types=1);

namespace FSFramework\Database;

final class SchemaComparator
{
    private const IDENTIFIER_REGEX = '/^[a-z0-9_]+$/i';
    private const SQL_MODIFY_COL = ' MODIFY `';
    private const SQL_ALTER_TABLE = 'ALTER TABLE ';
    private const CONSTRAINT_PRIMARY_KEY = 'PRIMARY KEY';
    private const CONSTRAINT_FOREIGN_KEY = 'FOREIGN KEY';

    private object $db;
    private ?SchemaInspector $inspector;
    private ?FkCompatibilityValidator $fkValidator = null;

    public function __construct(object $db, ?SchemaInspector $inspector = null)
    {
        $this->db = $db;
        $this->inspector = $inspector;
    }

    public function compareColumns(string $tableName, array $xmlCols, array $dbCols): string
    {
        $rawTableName = $this->requireIdentifier($tableName, 'table');
        $quotedTable = $this->quoteIdentifier($rawTableName);
        $sql = '';
        $fkColumns = $this->inspector()->getFkColumnNames($rawTableName);

        foreach ($xmlCols as $xmlCol) {
            $sql .= $this->compareSingleXmlColumn($quotedTable, $xmlCol, $dbCols, $fkColumns);
        }

        return $this->fixPostgresql($sql);
    }

    /**
     * @param array<int, array<string, mixed>> $dbCols
     * @param array<int, string> $fkColumns
     */
    private function compareSingleXmlColumn(string $quotedTable, array $xmlCol, array $dbCols, array $fkColumns): string
    {
        $xmlType = strtolower($xmlCol['tipo']) === 'serial'
            ? FS_DB_INTEGER
            : TypeNormalizer::convertPostgresType($xmlCol['tipo']);

        if (strtolower($xmlType) == 'integer') {
            $xmlType = FS_DB_INTEGER;
        }

        $xmlDefault = TypeNormalizer::normalizeDefault($xmlCol['defecto'] ?? null, $xmlType);
        $dbCol = $this->searchInArray($dbCols, 'name', $xmlCol['nombre']);
        if (empty($dbCol)) {
            return $this->buildAddColumnSql($quotedTable, $xmlCol, $xmlType, $xmlDefault);
        }

        return $this->buildTypeChangeSql($quotedTable, $xmlCol, $xmlType, $dbCol, $fkColumns)
            . $this->buildNullableChangeSql($quotedTable, $xmlCol, $xmlType, $dbCol, $fkColumns)
            . $this->buildDefaultChangeSql($quotedTable, $xmlCol, $xmlType, $xmlDefault, $dbCol);
    }

    public function compareConstraints(string $tableName, array $xmlCons, array $dbCons, bool $deleteOnly = false): string
    {
        $rawTableName = $this->requireIdentifier($tableName, 'table');
        $quotedTable = $this->quoteIdentifier($rawTableName);
        $sql = '';

        $dbSignatures = $this->buildDbConstraintSignatures($rawTableName);
        $xmlSignatures = $this->buildXmlConstraintSignatures($xmlCons);

        if (!$deleteOnly) {
            foreach ($xmlCons as $c) {
                if ($this->xmlConstraintHasEquivalentDbDefinition($c, $dbSignatures, $xmlSignatures)) {
                    continue;
                }

                $consulta = trim((string) ($c['consulta'] ?? ''));
                if ($consulta !== '' && !$this->canAddForeignKeyConstraint($rawTableName, $consulta)) {
                    // FK incompatible (collation/charset/tipo): se omite y se
                    // registra warning; se reintentará en el próximo sync cuando
                    // las columnas estén alineadas (SS-04 defensivo).
                    continue;
                }

                $sql .= self::SQL_ALTER_TABLE . $quotedTable . ' ADD ' . $consulta . ';';
            }
        }

        foreach ($dbCons as $c) {
            if ($this->constraintHasEquivalentXmlDefinition($c, $dbSignatures, $xmlSignatures)) {
                continue;
            }

            if ($c['type'] === self::CONSTRAINT_PRIMARY_KEY) {
                $sql .= self::SQL_ALTER_TABLE . $quotedTable . ' DROP PRIMARY KEY;';
            } elseif ($c['type'] === 'UNIQUE') {
                $sql .= self::SQL_ALTER_TABLE . $quotedTable . ' DROP INDEX `' . $c['name'] . '`;';
            } elseif ($c['type'] === self::CONSTRAINT_FOREIGN_KEY) {
                $sql .= self::SQL_ALTER_TABLE . $quotedTable . ' DROP FOREIGN KEY `' . $c['name'] . '`;';
            }
        }

        return $this->fixPostgresql($sql);
    }

    /**
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     */
    public function generateTable(string $tableName, array $xmlCols, array $xmlCons, array $tableOptions = []): string
    {
        $tableName = $this->quoteIdentifier($tableName);

        $validatedCons = $this->validateFkConstraints($xmlCons, $xmlCols, $tableOptions);
        $fkCollations = $this->resolveFkColumnCollations($validatedCons, $xmlCols, $tableOptions);

        $sql = "CREATE TABLE IF NOT EXISTS " . $tableName . " ( ";
        $i = false;
        foreach ($xmlCols as $col) {
            if ($i) {
                $sql .= ", ";
            } else {
                $i = true;
            }

            $xmlType = strtolower($col['tipo']) === 'serial'
                ? FS_DB_INTEGER
                : TypeNormalizer::convertPostgresType($col['tipo']);

            if (strtolower($col['tipo']) == 'serial') {
                $sql .= '`' . $col['nombre'] . '` ' . FS_DB_INTEGER . ' NOT NULL AUTO_INCREMENT';
            } else {
                if (strtolower($xmlType) == 'integer') {
                    $xmlType = FS_DB_INTEGER;
                }

                $sql .= '`' . $col['nombre'] . '` ' . $xmlType;

                if (isset($fkCollations[$col['nombre']])) {
                    $sql .= ' CHARACTER SET ' . $fkCollations[$col['nombre']]['charset']
                        . ' COLLATE ' . $fkCollations[$col['nombre']]['collation'];
                }

                if ($col['nulo'] == 'NO') {
                    $sql .= " NOT NULL";
                } else {
                    $sql .= " NULL";
                }

                if ($col['defecto'] !== null) {
                    $normalizedDefault = TypeNormalizer::normalizeDefault($col['defecto'], $xmlType);
                    // A NOT NULL column cannot carry DEFAULT NULL (errno 1067);
                    // omit the clause and let the server apply its implicit
                    // default.
                    if ($normalizedDefault !== 'NULL' || $col['nulo'] !== 'NO') {
                        $sql .= " DEFAULT " . $normalizedDefault;
                    }
                }
            }
        }

        $sql .= ' ' . $this->generateTableConstraints($validatedCons) . ' )';
        $sql .= ' ' . $this->tableCharsetCollationSql($tableOptions) . ';';

        return $this->fixPostgresql($sql);
    }

    private function buildAddColumnSql(string $quotedTable, array $xmlCol, string $xmlType, string $xmlDefault): string
    {
        $sql = self::SQL_ALTER_TABLE . $quotedTable . ' ADD `' . $xmlCol['nombre'] . '` ';

        if ($xmlCol['tipo'] == 'serial') {
            return $sql . FS_DB_INTEGER . ' NOT NULL AUTO_INCREMENT;';
        }

        $sql .= $xmlType;
        $sql .= ($xmlCol['nulo'] == 'NO') ? " NOT NULL" : " NULL";

        if ($xmlDefault !== 'NULL') {
            return $sql . " DEFAULT " . $xmlDefault . ";";
        }

        return $sql . (($xmlCol['nulo'] == 'YES') ? " DEFAULT NULL;" : ";");
    }

    private function buildTypeChangeSql(string $quotedTable, array $xmlCol, string $xmlType, array $dbCol, array $fkColumns): string
    {
        if (TypeNormalizer::compareDataTypes($dbCol['type'], $xmlType)) {
            return '';
        }

        if (in_array($xmlCol['nombre'], $fkColumns) && !$this->columnTypeReallyDiffers($dbCol['type'], $xmlType)) {
            return '';
        }

        return self::SQL_ALTER_TABLE . $quotedTable . self::SQL_MODIFY_COL . $xmlCol['nombre'] . '` ' . $xmlType . ';';
    }

    private function buildNullableChangeSql(string $quotedTable, array $xmlCol, string $xmlType, array $dbCol, array $fkColumns): string
    {
        if ($dbCol['is_nullable'] == $xmlCol['nulo']) {
            return '';
        }

        if (in_array($xmlCol['nombre'], $fkColumns) && !$this->columnTypeReallyDiffers($dbCol['type'], $xmlType)) {
            return '';
        }

        $nullable = ($xmlCol['nulo'] == 'YES') ? ' NULL;' : ' NOT NULL;';
        return self::SQL_ALTER_TABLE . $quotedTable . self::SQL_MODIFY_COL . $xmlCol['nombre'] . '` ' . $xmlType . $nullable;
    }

    private function buildDefaultChangeSql(string $quotedTable, array $xmlCol, string $xmlType, string $xmlDefault, array $dbCol): string
    {
        // A SERIAL/AUTO_INCREMENT column has no meaningful user default: the
        // server owns it. Comparing/ALTERing it never converges.
        if (($dbCol['extra'] ?? '') === 'auto_increment') {
            return '';
        }

        if (strtolower(substr($xmlDefault, 0, 9)) == "nextval('") {
            if (($dbCol['extra'] ?? '') == 'auto_increment') {
                return '';
            }
            $nullable = ($xmlCol['nulo'] == 'YES') ? ' NULL AUTO_INCREMENT;' : ' NOT NULL AUTO_INCREMENT;';
            return self::SQL_ALTER_TABLE . $quotedTable . self::SQL_MODIFY_COL . $xmlCol['nombre'] . '` ' . $xmlType . $nullable;
        }

        if ($this->compareDefaults($dbCol['default'] ?? '', $xmlDefault)) {
            return '';
        }

        if ($xmlDefault === 'NULL') {
            // "No explicit default" is already satisfied when the database
            // reports no default (SQL NULL) or an explicit DEFAULT NULL. Without
            // this, a blank temporal default would re-emit DROP DEFAULT on every
            // sync and never converge.
            if ($dbCol['default'] === null || $dbCol['default'] === 'NULL') {
                return '';
            }

            return self::SQL_ALTER_TABLE . $quotedTable . ' ALTER `' . $xmlCol['nombre'] . '` DROP DEFAULT;';
        }

        return self::SQL_ALTER_TABLE . $quotedTable . ' ALTER `' . $xmlCol['nombre'] . '` SET DEFAULT ' . $xmlDefault . ";";
    }

    private function columnTypeReallyDiffers(string $dbType, string $xmlType): bool
    {
        $dbType = strtolower($dbType);
        $xmlType = strtolower($xmlType);

        if ($dbType == $xmlType) {
            return false;
        }

        if (strpos($dbType, 'int') === 0 && $xmlType == 'integer') {
            return false;
        }

        if (strpos($dbType, 'varchar') === 0 && strpos($xmlType, 'varchar') === 0) {
            return false;
        }

        return true;
    }

    private function compareDefaults(string $dbDefault, string $xmlDefault): bool
    {
        if ($dbDefault == $xmlDefault) {
            return true;
        }

        // MariaDB/MySQL report CURRENT_TIMESTAMP defaults as `current_timestamp()`
        // (older versions as `CURRENT_TIMESTAMP`). Normalise both spellings so the
        // sync converges instead of re-emitting the same ALTER on every run.
        if ($this->isSameTemporalDefault($dbDefault, $xmlDefault)) {
            return true;
        }

        // XML string defaults are SQL literals ("'x'"); SHOW COLUMNS reports the
        // raw value, so `DEFAULT ''` and "'" . "''" must compare equal or the
        // ALTER churns forever.
        $unquoted = self::unquoteSqlLiteral($xmlDefault);
        if ($unquoted !== null && $unquoted === $dbDefault) {
            return true;
        }

        if (in_array($dbDefault, ['0', 'false', 'FALSE'])) {
            return in_array($xmlDefault, ['0', 'false', 'FALSE']);
        }

        if (in_array($dbDefault, ['1', 'true', 'TRUE'])) {
            return in_array($xmlDefault, ['1', 'true', 'TRUE']);
        }

        if (substr($xmlDefault, 0, 8) == 'nextval(') {
            return true;
        }

        return false;
    }

    private function isSameTemporalDefault(string $dbDefault, string $xmlDefault): bool
    {
        $temporal = [
            'current_timestamp',
            'current_timestamp()',
            'now()',
            'now',
            'current_date',
            'current_date()',
            'current_time',
            'current_time()',
            // MariaDB informa CURRENT_TIME/CURRENT_DATE como curtime()/curdate().
            'curtime()',
            'curdate()',
        ];

        return in_array(strtolower(trim($dbDefault)), $temporal, true)
            && in_array(strtolower(trim($xmlDefault)), $temporal, true);
    }

    private static function unquoteSqlLiteral(string $value): ?string
    {
        if (preg_match("/^'(.*)'$/s", $value, $matches) === 1) {
            return str_replace("''", "'", $matches[1]);
        }

        return null;
    }

    private function constraintHasEquivalentXmlDefinition(array $dbConstraint, array $dbSignatures, array $xmlSignatures): bool
    {
        $sig = $dbSignatures[$dbConstraint['name']] ?? null;
        return $sig !== null && in_array($sig, $xmlSignatures, true);
    }

    private function xmlConstraintHasEquivalentDbDefinition(array $xmlConstraint, array $dbSignatures, array $xmlSignatures): bool
    {
        $sig = $xmlSignatures[$xmlConstraint['nombre']] ?? null;
        return $sig !== null && in_array($sig, $dbSignatures, true);
    }

    private function buildXmlConstraintSignatures(array $xmlConstraints): array
    {
        $sigs = [];
        foreach ($xmlConstraints as $c) {
            $normalized = $this->normalizeXmlConstraintSignature($c['consulta']);
            if ($normalized !== null) {
                $sigs[$c['nombre']] = $normalized;
            }
        }
        return $sigs;
    }

    private function buildDbConstraintSignatures(string $tableName): array
    {
        $grouped = [];
        foreach ($this->inspector()->getConstraintsExtended($tableName) as $row) {
            if (empty($row['name']) || empty($row['type'])) {
                continue;
            }

            $name = $row['name'];
            if (!isset($grouped[$name])) {
                $grouped[$name] = [
                    'type' => strtoupper($row['type']),
                    'rows' => [],
                ];
            }

            $grouped[$name]['rows'][] = $row;
        }

        $signatures = [];
        foreach ($grouped as $name => $constraint) {
            $signature = $this->normalizeDbConstraintSignature($constraint);
            if ($signature !== null) {
                $signatures[$name] = $signature;
            }
        }

        return $signatures;
    }

    private function normalizeXmlConstraintSignature(string $query): ?string
    {
        $normalized = preg_replace('/\s+/', ' ', trim($query));
        if (!is_string($normalized) || $normalized === '') {
            return null;
        }

        if (preg_match('/^PRIMARY KEY\s*\(([^)]+)\)$/i', $normalized, $matches)) {
            return 'PRIMARY KEY|' . implode(',', $this->normalizeIdentifierList($matches[1]));
        }

        if (preg_match('/^UNIQUE\s*\(([^)]+)\)$/i', $normalized, $matches)) {
            return 'UNIQUE|' . implode(',', $this->normalizeIdentifierList($matches[1]));
        }

        if (!preg_match('/^FOREIGN KEY\s*\(([^)]+)\)\s+REFERENCES\s+([^\s(]+)\s*\(([^)]+)\)(.*)$/i', $normalized, $matches)) {
            return null;
        }

        $localColumns = implode(',', $this->normalizeIdentifierList($matches[1]));
        $foreignTable = $this->normalizeIdentifier($matches[2]);
        $foreignColumns = implode(',', $this->normalizeIdentifierList($matches[3]));
        $tail = $this->matchTail($matches);

        return sprintf(
            'FOREIGN KEY|%s|%s|%s|%s|%s',
            $localColumns,
            $foreignTable,
            $foreignColumns,
            $this->extractRuleFromSqlTail($tail, 'UPDATE'),
            $this->extractRuleFromSqlTail($tail, 'DELETE')
        );
    }

    private function normalizeDbConstraintSignature(array $constraint): ?string
    {
        if (empty($constraint['type']) || empty($constraint['rows'])) {
            return null;
        }

        $rows = $constraint['rows'];
        usort($rows, static function (array $left, array $right): int {
            $leftPosition = (int) ($left['ordinal_position'] ?? 0);
            $rightPosition = (int) ($right['ordinal_position'] ?? 0);

            if ($leftPosition !== $rightPosition) {
                return $leftPosition <=> $rightPosition;
            }

            return strcmp((string) ($left['column_name'] ?? ''), (string) ($right['column_name'] ?? ''));
        });

        $type = strtoupper($constraint['type']);
        $columns = [];
        foreach ($rows as $row) {
            if (!empty($row['column_name'])) {
                $columns[] = $this->normalizeIdentifier($row['column_name']);
            }
        }

        if ($type === self::CONSTRAINT_PRIMARY_KEY || $type === 'UNIQUE') {
            return $type . '|' . implode(',', $columns);
        }

        if ($type !== self::CONSTRAINT_FOREIGN_KEY) {
            return null;
        }

        $firstRow = $rows[0];
        $foreignColumns = [];
        foreach ($rows as $row) {
            if (!empty($row['foreign_column_name'])) {
                $foreignColumns[] = $this->normalizeIdentifier($row['foreign_column_name']);
            }
        }

        return sprintf(
            'FOREIGN KEY|%s|%s|%s|%s|%s',
            implode(',', $columns),
            $this->normalizeIdentifier((string) ($firstRow['foreign_table_name'] ?? '')),
            implode(',', $foreignColumns),
            strtoupper((string) ($firstRow['on_update'] ?? 'RESTRICT')),
            strtoupper((string) ($firstRow['on_delete'] ?? 'RESTRICT'))
        );
    }

    private function validateFkConstraints(array $xmlCons, array $xmlCols, array $tableOptions = []): array
    {
        if (empty($xmlCons)) {
            return $xmlCons;
        }

        $tableNames = $this->collectKnownTableNamesLowercase();
        $validated = [];
        foreach ($xmlCons as $con) {
            if ($this->shouldKeepFkConstraint($con, $tableNames, $xmlCols, $tableOptions)) {
                $validated[] = $con;
            }
        }

        return $validated;
    }

    /**
     * @return list<string>
     */
    private function collectKnownTableNamesLowercase(): array
    {
        $tables = $this->db->list_tables();
        if (!is_array($tables)) {
            return [];
        }

        $tableNames = [];
        foreach ($tables as $t) {
            $tableNames[] = strtolower($t['name']);
        }

        return $tableNames;
    }

    /**
     * @param array<string, mixed> $con
     * @param list<string> $tableNames
     * @param array<int, array<string, mixed>> $xmlCols
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     */
    private function shouldKeepFkConstraint(array $con, array $tableNames, array $xmlCols, array $tableOptions = []): bool
    {
        if (stripos((string) ($con['consulta'] ?? ''), 'FOREIGN KEY') === false) {
            return true;
        }

        $refTable = $this->extractReferencedTableName((string) ($con['consulta'] ?? ''));
        if ($refTable === null) {
            return true;
        }

        if (!in_array(strtolower($refTable), $tableNames, true)) {
            // La tabla referenciada no existe: omitir la FK (el CREATE no debe
            // fallar con errno 150 por una tabla ausente). Se reintentará vía
            // compare_constraints cuando la tabla exista.
            return false;
        }

        $localColInfo = $this->resolveLocalFkColumnInfo($con['consulta'], $xmlCols, $tableOptions);
        if ($localColInfo === null) {
            return true;
        }

        return $this->fkValidator()->isFkCompatible((string) ($con['consulta'] ?? ''), $localColInfo);
    }

    /**
     * Decide si una FK puede añadirse por ALTER (compare_constraints). En el
     * path de ADD la tabla local YA existe, así que la metadata de la columna
     * local se lee de information_schema (a diferencia del CREATE, donde la
     * tabla aún no existe y el charset local queda desconocido).
     */
    private function canAddForeignKeyConstraint(string $tableName, string $consulta): bool
    {
        if (stripos($consulta, 'FOREIGN KEY') === false) {
            return true;
        }

        $parts = FkCompatibilityValidator::parseFkParts($consulta);
        if ($parts === null) {
            return true;
        }

        $localColInfo = $this->resolveLocalColumnFromDb($tableName, $parts['localColumn']);
        if ($localColInfo === null) {
            // Metadata local ausente: permisivo (SS-02).
            return true;
        }

        return $this->fkValidator()->isFkCompatible($consulta, $localColInfo);
    }

    /**
     * Lee charset/collation/tipo de una columna local existente desde
     * information_schema.columns (solo válido cuando la tabla ya existe).
     *
     * @return array{name: string, type: string, charset: ?string, collation: ?string}|null
     */
    private function resolveLocalColumnFromDb(string $tableName, string $columnName): ?array
    {
        $sql = "SELECT character_set_name AS charset_name, collation_name AS collation_name, column_type AS column_type"
            . " FROM information_schema.columns"
            . " WHERE table_schema = DATABASE()"
            . " AND table_name = '" . $this->requireIdentifier($tableName, 'table') . "'"
            . " AND column_name = '" . $this->requireIdentifier($columnName, 'column') . "'"
            . " LIMIT 1;";

        $rows = $this->db->select($sql);
        if (empty($rows)) {
            return null;
        }

        $charset = isset($rows[0]['charset_name']) ? strtolower((string) $rows[0]['charset_name']) : '';
        $collation = isset($rows[0]['collation_name']) ? strtolower((string) $rows[0]['collation_name']) : '';
        $type = isset($rows[0]['column_type']) ? strtolower((string) $rows[0]['column_type']) : '';

        if ($charset === '' && $collation === '' && $type === '') {
            return null;
        }

        return [
            'name' => $columnName,
            'type' => $type,
            'charset' => $charset !== '' ? $charset : null,
            'collation' => $collation !== '' ? $collation : null,
        ];
    }

    /**
     * Resolves the local FK column info from the XML (never from
     * information_schema: the local table does not exist yet in the CREATE
     * path).
     *
     * When the table declares an optional charset/collation (via the XML
     * `<charset>`/`<collation>` elements, threaded as $tableOptions), the local
     * column inherits it and the validator performs a REAL comparison against
     * the referenced column. When nothing is declared, both stay null (unknown =
     * compatible) exactly as before.
     *
     * @param array<int, array<string, mixed>> $xmlCols
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     *
     * @return array{name: string, type: string, charset: ?string, collation: ?string}|null
     */
    private function resolveLocalFkColumnInfo(string $consulta, array $xmlCols, array $tableOptions = []): ?array
    {
        $parts = FkCompatibilityValidator::parseFkParts($consulta);
        if ($parts === null) {
            return null;
        }

        $localColumn = $parts['localColumn'];
        $localCol = $this->searchInArray($xmlCols, 'nombre', $localColumn);
        if ($localCol === null) {
            return null;
        }

        $type = strtolower((string) ($localCol['tipo'] ?? ''));
        if ($type === '') {
            return null;
        }

        $declared = TableCharsetOptions::fromArray($tableOptions);

        return [
            'name' => $localColumn,
            'type' => TypeNormalizer::convertPostgresType($type),
            'charset' => $declared['charset'],
            'collation' => $declared['collation'],
        ];
    }

    /**
     * Charset/collation que cada columna local de una FK debe heredar de la
     * columna referenciada. MySQL exige que coincidan (errno 150 si no) y el
     * default de la base de datos puede diferir del de las tablas ya existentes
     * (p. ej. tablas utf8mb3 heredadas en un servidor con default utf8mb4).
     *
     * Solo aplica a las FK que realmente se van a emitir y no cuando la tabla
     * declara su propio charset en el XML: en ese caso la columna hereda el de
     * la tabla y validateFkConstraints() ya compara de verdad.
     *
     * @param array<int, array<string, mixed>> $validatedCons
     * @param array<int, array<string, mixed>> $xmlCols
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     * @return array<string, array{charset: string, collation: string}> columna local => charset/collation
     */
    private function resolveFkColumnCollations(array $validatedCons, array $xmlCols, array $tableOptions): array
    {
        if (defined('FS_FOREIGN_KEYS') && !FS_FOREIGN_KEYS) {
            return [];
        }

        if (TableCharsetOptions::fromArray($tableOptions)['charset'] !== null) {
            return [];
        }

        $collations = [];
        foreach ($validatedCons as $con) {
            $consulta = (string) ($con['consulta'] ?? '');
            $parts = FkCompatibilityValidator::parseFkParts($consulta);
            if ($parts === null) {
                continue;
            }

            $localCol = $this->searchInArray($xmlCols, 'nombre', $parts['localColumn']);
            if ($localCol === null || strtolower((string) ($localCol['tipo'] ?? '')) === 'serial') {
                continue;
            }

            $inherited = $this->fkValidator()->referencedCollationFor(
                $consulta,
                TypeNormalizer::convertPostgresType((string) ($localCol['tipo'] ?? ''))
            );
            if ($inherited !== null) {
                $collations[$parts['localColumn']] = $inherited;
            }
        }

        return $collations;
    }

    private function fkValidator(): FkCompatibilityValidator
    {
        return $this->fkValidator ??= new FkCompatibilityValidator($this->db);
    }

    private function extractReferencedTableName(string $consulta): ?string
    {
        if (!preg_match(
            '/REFERENCES\s+((?:`[^`]+`|"[^"]+"|[A-Za-z0-9_]+)(?:\.(?:`[^`]+`|"[^"]+"|[A-Za-z0-9_]+))*)\s*\(/i',
            $consulta,
            $m
        )) {
            return null;
        }

        if (!preg_match_all('/(?:`([^`]+)`|"([^"]+)"|([A-Za-z0-9_]+))/', $m[1], $parts, PREG_SET_ORDER)) {
            return null;
        }

        $lastPart = end($parts);
        $refTable = $lastPart[1] ?: ($lastPart[2] ?: ($lastPart[3] ?? ''));

        return $refTable !== '' ? $refTable : null;
    }

    private function generateTableConstraints(array $xmlCons): string
    {
        $sql = '';
        foreach ($xmlCons as $c) {
            $consulta = trim((string) ($c['consulta'] ?? ''));
            if ($consulta === '') {
                continue;
            }

            $constraintType = $this->detectConstraintType($consulta);
            if ($constraintType === self::CONSTRAINT_FOREIGN_KEY && defined('FS_FOREIGN_KEYS') && !FS_FOREIGN_KEYS) {
                continue;
            }

            // Los XML declaran índices como "CREATE INDEX ... ON ...", que no es
            // válido dentro de un CREATE TABLE. Se traduce a un índice inline.
            if (stripos($consulta, 'CREATE ') === 0 && stripos($consulta, 'INDEX') !== false) {
                $inlineIndex = $this->indexConstraintAsInline($consulta, (string) ($c['nombre'] ?? ''));
                if ($inlineIndex !== '') {
                    $sql .= ', ' . $inlineIndex;
                }
                continue;
            }

            if ($constraintType === self::CONSTRAINT_PRIMARY_KEY || $this->hasExplicitConstraintName($consulta) || empty($c['nombre'])) {
                $sql .= ', ' . $consulta;
                continue;
            }

            $sql .= ', CONSTRAINT ' . $this->quoteIdentifier((string) $c['nombre']) . ' ' . $consulta;
        }

        return $sql;
    }

    /**
     * Convierte "CREATE [UNIQUE] INDEX nombre ON tabla (cols)" en una cláusula
     * de índice válida dentro de un CREATE TABLE (MySQL):
     * "[UNIQUE] INDEX `nombre` (cols)".
     */
    private function indexConstraintAsInline(string $consulta, string $fallbackName): string
    {
        if (preg_match('/CREATE\s+(UNIQUE\s+)?INDEX\s+([^\s(]+)\s+ON\s+[^\s(]+\s*\(([^)]*)\)/i', $consulta, $m) !== 1) {
            return '';
        }

        $unique = !empty(trim($m[1])) ? 'UNIQUE ' : '';
        $name = trim($m[2]);
        if ($name === '') {
            $name = $fallbackName;
        }

        $columns = trim($m[3]);
        if ($name === '' || $columns === '') {
            return '';
        }

        return $unique . 'INDEX ' . $this->quoteIdentifier($name) . ' (' . $columns . ')';
    }

    private function fixPostgresql(string $sql): string
    {
        if (!defined('FS_DB_TYPE') || FS_DB_TYPE !== 'POSTGRESQL') {
            return $sql;
        }

        $sql = str_replace(
            ['INT(11)', 'TINYINT(1)', 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'],
            ['INTEGER', 'BOOLEAN', ''],
            $sql
        );

        return (string) preg_replace('/ENGINE=InnoDB DEFAULT CHARSET=[a-z0-9_]+ COLLATE=[a-z0-9_]+/i', '', $sql);
    }

    /**
     * @param array{charset?: ?string, collation?: ?string} $tableOptions
     */
    private function tableCharsetCollationSql(array $tableOptions = []): string
    {
        if (defined('FS_DB_TYPE') && FS_DB_TYPE !== 'MYSQL') {
            return '';
        }

        $charset = 'utf8mb4';
        $collation = 'utf8mb4_unicode_ci';

        $dbConf = $this->db->select('SELECT @@character_set_database AS db_charset, @@collation_database AS db_collation;');
        if (!empty($dbConf)) {
            $dbCharset = isset($dbConf[0]['db_charset']) ? strtolower((string) $dbConf[0]['db_charset']) : '';
            $dbCollation = isset($dbConf[0]['db_collation']) ? strtolower((string) $dbConf[0]['db_collation']) : '';

            if (preg_match(self::IDENTIFIER_REGEX, $dbCharset)) {
                $charset = $dbCharset;
            }

            if (preg_match(self::IDENTIFIER_REGEX, $dbCollation)) {
                $collation = $dbCollation;
            }
        }

        $declared = TableCharsetOptions::fromArray($tableOptions);

        return TableCharsetOptions::mysqlClause($declared, $charset, $collation);
    }

    private function searchInArray(array $array, string $key, string $value): ?array
    {
        foreach ($array as $item) {
            if (($item[$key] ?? null) === $value) {
                return $item;
            }
        }

        return null;
    }

    private function requireIdentifier(string $identifier, string $kind = 'identifier'): string
    {
        if (!preg_match(self::IDENTIFIER_REGEX, $identifier)) {
            throw new \InvalidArgumentException('Invalid SQL ' . $kind . ': ' . $identifier);
        }

        return $identifier;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . $this->requireIdentifier($identifier) . '`';
    }

    private function normalizeIdentifierList(string $list): array
    {
        $items = array_map('trim', explode(',', $list));
        $items = array_values(array_filter($items, static function (string $item): bool {
            return $item !== '';
        }));

        return array_map(function (string $item): string {
            return $this->normalizeIdentifier($item);
        }, $items);
    }

    private function normalizeIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);
        $identifier = trim($identifier, "`\" ");

        if (str_contains($identifier, '.')) {
            $parts = explode('.', $identifier);
            $identifier = (string) end($parts);
            $identifier = trim($identifier, "`\" ");
        }

        return strtolower($identifier);
    }

    private function detectConstraintType(string $consulta): ?string
    {
        $normalized = preg_replace('/\s+/', ' ', trim($consulta));
        if (!is_string($normalized) || $normalized === '') {
            return null;
        }

        if (!preg_match('/^(?:CONSTRAINT\s+(?:`[^`]+`|"[^"]+"|[A-Za-z0-9_]+)\s+)?(PRIMARY KEY|UNIQUE|FOREIGN KEY)\b/i', $normalized, $matches)) {
            return null;
        }

        return strtoupper($matches[1]);
    }

    private function hasExplicitConstraintName(string $consulta): bool
    {
        return preg_match('/^CONSTRAINT\s+(?:`[^`]+`|"[^"]+"|[A-Za-z0-9_]+)\s+/i', trim($consulta)) === 1;
    }

    private function extractRuleFromSqlTail(string $tail, string $ruleType): string
    {
        if (!preg_match('/ON ' . $ruleType . '\s+(RESTRICT|CASCADE|SET NULL|NO ACTION|SET DEFAULT)/i', $tail, $matches)) {
            return 'RESTRICT';
        }

        return strtoupper($matches[1]);
    }

    private function matchTail(array $matches): string
    {
        return isset($matches[4]) ? (string) $matches[4] : '';
    }

    private function inspector(): SchemaInspector
    {
        return $this->inspector ??= new SchemaInspector($this->db);
    }
}
