<?php
declare(strict_types=1);

namespace Tests\Base;

use FSFramework\Translation\Store\RowTranslationStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_model.php';

/**
 * Sonar phpsecurity:S3649: the values of the core models reach the database as
 * bound parameters, never inside the SQL text.
 */
final class ModelsBindEveryValueTest extends TestCase
{
    private const HOSTILE = "x' OR '1'='1";

    /**
     * @param list<string> $fields
     * @param array<string, list<mixed>> $calls
     */
    #[Test]
    #[DataProvider('models')]
    public function noValueIsWrittenIntoTheSql(string $class, string $table, array $fields, array $calls): void
    {
        foreach ([false, [['total' => '0'] + array_fill_keys([...$fields, 'name', 'varchar', 'page_from', 'page_to', 'key_ref', 'password', 'last_used', 'token_hash', 'nick', 'created_at'], '1')]] as $rows) {
            $db = $this->recordingDb($rows);
            $model = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(\fs_model::class, 'db'))->setValue($model, $db);
            (new \ReflectionProperty(\fs_model::class, 'table_name'))->setValue($model, $table);
            foreach ($fields as $field) {
                $model->{$field} = self::HOSTILE;
            }

            foreach ($calls as $method => $args) {
                // With rows, a finder would build a real model, which needs a database; its query is covered without rows.
                if ($rows !== false && preg_match('/^(get|all|responsables)/', $method) === 1) {
                    continue;
                }
                $model->{$method}(...$args);
            }

            $this->assertBound($db->statements);
        }
    }

    /**
     * @return array<string, array{string, string, list<string>, array<string, list<mixed>>}>
     */
    public static function models(): array
    {
        $h = self::HOSTILE;
        $write = ['exists' => [], 'save' => [], 'delete' => []];

        return [
            'fs_rol' => ['fs_rol', 'fs_roles', ['codrol', 'descripcion'], $write + ['get' => [$h]]],
            'fs_rol_user' => ['fs_rol_user', 'fs_roles_users', ['codrol', 'fs_user', 'responsable'], $write + ['all_from_rol' => [$h], 'responsables_from_rol' => [$h], 'all_from_user' => [$h]]],
            'fs_access' => ['fs_access', 'fs_access', ['fs_user', 'fs_page', 'allow_delete'], $write + ['all_from_nick' => [$h]]],
            'fs_var' => ['fs_var', 'fs_vars', ['name', 'varchar'], $write + ['simple_get' => [$h], 'simple_save' => [$h, $h], 'simple_delete' => [$h], 'get_many' => [[$h, $h]]]],
            'fs_log' => ['fs_log', 'fs_logs', ['id', 'fecha', 'tipo', 'detalle', 'usuario', 'ip', 'alerta', 'controlador'], $write + ['get' => [$h], 'all_from' => [$h], 'all_by' => [$h]]],
            'fs_extension' => ['fs_extension', 'fs_extensions2', ['name', 'from', 'to', 'type', 'text', 'params'], $write + ['get' => [$h, $h], 'all_from' => [$h], 'all_to' => [$h], 'all_4_type' => [$h]]],
            'fs_user_token' => ['fs_user_token', 'fs_user_tokens', [], ['issue' => [$h, $h, $h, $h], 'isValid' => [$h, $h, $h], 'isLive' => [$h, $h], 'revoke' => [$h, $h], 'revokeAll' => [$h], 'active' => [$h]]],
        ];
    }

    #[Test]
    public function rowTranslationStoreBindsRecordLocaleAndValue(): void
    {
        foreach ([false, [['total' => '1']]] as $rows) {
            $db = $this->recordingDb($rows);
            $store = new RowTranslationStore('tabla_traducciones', ['nombre' => 'nombre'], 'record_key', self::HOSTILE, 'codidioma', $db);
            $store->get('nombre', self::HOSTILE);
            $store->set('nombre', self::HOSTILE, self::HOSTILE);
            $store->set('nombre', self::HOSTILE, null);
            $store->purgeLanguage(self::HOSTILE);

            $this->assertBound($db->statements);
        }
    }

    /**
     * @param list<array{string, array<mixed>}> $statements
     */
    private function assertBound(array $statements): void
    {
        $this->assertNotEmpty($statements);
        foreach ($statements as [$sql, $params]) {
            $this->assertStringNotContainsString('OR', str_replace(['ORDER', ' OR t.created_at', ' OR created_at'], '', $sql), $sql);
            $this->assertStringNotContainsString("'", $sql, $sql);
            $this->assertSame(substr_count($sql, '?'), count($params), $sql);
        }
    }

    private function recordingDb(array|false $rows): object
    {
        return new class ($rows) {
            /** @var list<array{string, array<mixed>}> */
            public array $statements = [];

            public function __construct(private array|false $rows)
            {
            }

            public function select(string $sql, array $params = []): array|false
            {
                $this->statements[] = [$sql, $params];

                return $this->rows;
            }

            public function select_limit(string $sql, int $limit, int $offset, array $params = []): array|false
            {
                return $this->select($sql, $params);
            }

            public function exec(string $sql, $transaction = null, array $params = []): bool
            {
                $this->statements[] = [$sql, $params];

                return true;
            }

            public function bind_value(mixed $value): mixed
            {
                return $value;
            }

            public function var2str(mixed $value): string
            {
                return "'" . $value . "'";
            }

            public function lastval(): int
            {
                return 1;
            }
        };
    }
}
