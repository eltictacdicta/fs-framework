<?php
/**
 * This file is part of FSFramework
 */

namespace Tests\Core;

use FSFramework\Database\SchemaComparator;
use PHPUnit\Framework\TestCase;

/**
 * Regression: MySQL rejects a FOREIGN KEY between string columns with different
 * charset/collation (errno 150). The CREATE TABLE generator must make the local
 * FK column inherit the charset/collation of the referenced column, otherwise a
 * new table on a database whose default differs from its existing tables (e.g.
 * legacy utf8mb3 tables on a utf8mb4-default server) can never be created.
 */
final class SchemaComparatorFkCollationTest extends TestCase
{
    private const FK_ROLES = 'FOREIGN KEY (codrol) REFERENCES fs_roles (codrol) ON DELETE CASCADE ON UPDATE CASCADE';

    /** @return list<array<string, mixed>> */
    private function columns(string $codrolType = 'character varying(20)'): array
    {
        return [
            ['nombre' => 'codrol', 'tipo' => $codrolType, 'nulo' => 'NO', 'defecto' => null],
            ['nombre' => 'app', 'tipo' => 'character varying(50)', 'nulo' => 'NO', 'defecto' => null],
        ];
    }

    /** @return list<array<string, string>> */
    private function constraints(string $fk = self::FK_ROLES): array
    {
        $cons = [['nombre' => 'api_role_access_pkey', 'consulta' => 'PRIMARY KEY (codrol, app)']];
        if ($fk !== '') {
            $cons[] = ['nombre' => 'ca_api_role_access_roles', 'consulta' => $fk];
        }

        return $cons;
    }

    public function testFkColumnInheritsCharsetAndCollationOfTheReferencedColumn(): void
    {
        $db = $this->fakeDb(['fs_roles' => ['codrol' => ['utf8mb3', 'utf8mb3_general_ci', 'varchar(20)']]], ['fs_roles']);

        $sql = (new SchemaComparator($db))->generateTable('api_role_access', $this->columns(), $this->constraints());

        $this->assertStringContainsString(
            '`codrol` VARCHAR(20) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL',
            $sql
        );
        $this->assertStringContainsString('FOREIGN KEY (codrol) REFERENCES fs_roles (codrol)', $sql);
        $this->assertStringContainsString('`app` VARCHAR(50) NOT NULL', $sql, 'columns without FK keep the table default');
        $this->assertStringContainsString('DEFAULT CHARSET=utf8mb4', $sql, 'the table default is untouched');
    }

    public function testTableWithoutForeignKeysIsUnchanged(): void
    {
        $db = $this->fakeDb(['fs_roles' => ['codrol' => ['utf8mb3', 'utf8mb3_general_ci', 'varchar(20)']]], ['fs_roles']);

        $sql = (new SchemaComparator($db))->generateTable('plain', $this->columns(), $this->constraints(''));

        $this->assertStringNotContainsString('CHARACTER SET', $sql);
        $this->assertStringContainsString('`codrol` VARCHAR(20) NOT NULL', $sql);
    }

    public function testDeclaredTableCharsetKeepsTheDeclaredFlow(): void
    {
        $db = $this->fakeDb(['fs_roles' => ['codrol' => ['utf8mb3', 'utf8mb3_general_ci', 'varchar(20)']]], ['fs_roles']);

        $sql = (new SchemaComparator($db))->generateTable(
            'api_role_access',
            $this->columns(),
            $this->constraints(),
            ['charset' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci']
        );

        $this->assertStringNotContainsString('CHARACTER SET', $sql, 'a declared charset is applied at table level only');
        $this->assertStringContainsString('DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci', $sql);
    }

    public function testNoClauseWhenTheReferencedTableDoesNotExistYet(): void
    {
        $db = $this->fakeDb(['fs_roles' => ['codrol' => ['utf8mb3', 'utf8mb3_general_ci', 'varchar(20)']]], []);

        $sql = (new SchemaComparator($db))->generateTable('api_role_access', $this->columns(), $this->constraints());

        $this->assertStringNotContainsString('FOREIGN KEY', $sql);
        $this->assertStringNotContainsString('CHARACTER SET', $sql);
    }

    public function testNoClauseWhenTheReferencedColumnHasNoMetadata(): void
    {
        $db = $this->fakeDb([], ['fs_roles']);

        $sql = (new SchemaComparator($db))->generateTable('api_role_access', $this->columns(), $this->constraints());

        $this->assertStringNotContainsString('CHARACTER SET', $sql);
    }

    public function testNoClauseForNonStringForeignKeyColumns(): void
    {
        $db = $this->fakeDb(['fs_roles' => ['id' => ['', '', 'int(11)']]], ['fs_roles']);

        $sql = (new SchemaComparator($db))->generateTable(
            'child',
            [['nombre' => 'rol_id', 'tipo' => 'integer', 'nulo' => 'NO', 'defecto' => null]],
            [['nombre' => 'fk_rol', 'consulta' => 'FOREIGN KEY (rol_id) REFERENCES fs_roles (id)']]
        );

        $this->assertStringNotContainsString('CHARACTER SET', $sql);
    }

    public function testMatchingCharsetStillProducesAValidExplicitClause(): void
    {
        $db = $this->fakeDb(['fs_roles' => ['codrol' => ['utf8mb4', 'utf8mb4_general_ci', 'varchar(20)']]], ['fs_roles']);

        $sql = (new SchemaComparator($db))->generateTable('api_role_access', $this->columns(), $this->constraints());

        $this->assertStringContainsString('CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL', $sql);
    }

    /**
     * @param array<string, array<string, array{0: string, 1: string, 2: string}>> $refColumns table => column => [charset, collation, type]
     * @param list<string> $tables
     */
    private function fakeDb(array $refColumns, array $tables): object
    {
        return new class($refColumns, $tables) {
            public function __construct(private array $refColumns, private array $tables)
            {
            }

            public function select(string $sql): array
            {
                if (strpos($sql, '@@character_set_database') !== false) {
                    return [['db_charset' => 'utf8mb4', 'db_collation' => 'utf8mb4_general_ci']];
                }

                if (preg_match("/table_name\s*=\s*'(.*?)'\s+AND\s+column_name\s*=\s*'(.*?)'/i", $sql, $m)) {
                    $meta = $this->refColumns[$m[1]][$m[2]] ?? null;

                    return $meta === null ? [] : [[
                        'charset_name' => $meta[0] === '' ? null : $meta[0],
                        'collation_name' => $meta[1] === '' ? null : $meta[1],
                        'column_type' => $meta[2],
                    ]];
                }

                return [];
            }

            public function list_tables(): array
            {
                return array_map(static fn(string $t): array => ['name' => $t], $this->tables);
            }

            public function escape_string(string $str): string
            {
                return addslashes($str);
            }
        };
    }
}
