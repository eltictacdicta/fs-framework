<?php

declare(strict_types=1);

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace Tests\Base;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/model/core/agente.php';

/**
 * Database double that records every statement with its bound parameters.
 */
final class AgenteBoundParamsDbStub
{
    /** @var array<int, array<string, mixed>>|false */
    public array|false $existsResult = false;

    /** @var list<array{string, array<int, mixed>}> */
    public array $statements = [];

    public function select(string $sql, array $params = []): array|false
    {
        $this->statements[] = [$sql, $params];

        if (str_starts_with($sql, 'SELECT MAX(')) {
            return [['cod' => 7]];
        }

        return str_starts_with($sql, 'SELECT * FROM agentes WHERE codagente') ? $this->existsResult : false;
    }

    public function exec(string $sql, $transaction = null, array $params = []): bool
    {
        $this->statements[] = [$sql, $params];

        return true;
    }

    public function bind_value($value): mixed
    {
        return $value;
    }

    public function sql_to_int(string $column): string
    {
        return 'CAST(' . $column . ' AS UNSIGNED)';
    }
}

/**
 * agente values reach the database only as bound parameters: the agent's data
 * comes from the admin_agentes and admin_user forms (Sonar phpsecurity:S3649).
 */
final class AgenteBoundParamsTest extends TestCase
{
    private const HOSTILE = "x'); drop table agentes; --";

    private function makeAgente(AgenteBoundParamsDbStub $db, ?string $codagente = '3'): \agente
    {
        return new class ($db, $codagente) extends \agente {
            public function __construct(AgenteBoundParamsDbStub $db, ?string $codagente)
            {
                // @phpstan-ignore assign.propertyType (anonymous stub exposes only the fs_db2 methods agente uses)
                $this->db = $db;
                $this->table_name = 'agentes';
                // @phpstan-ignore assign.propertyType (no-op cache: save()/delete() only clear a key)
                $this->cache = new class () {
                    public function delete(string $key): void
                    {
                    }
                };
                $this->codagente = $codagente;
                $this->nombre = 'Ana';
                $this->apellidos = 'Pérez';
                $this->porcomision = 0;
            }

            protected function new_error_msg($msg)
            {
            }
        };
    }

    private static function assertNoValueInSql(AgenteBoundParamsDbStub $db): void
    {
        foreach ($db->statements as [$sql]) {
            self::assertStringNotContainsString('Ana', $sql);
            self::assertStringNotContainsString('drop table', $sql);
        }
    }

    #[Test]
    public function getBindsTheCode(): void
    {
        $db = new AgenteBoundParamsDbStub();

        $this->makeAgente($db)->get(self::HOSTILE);

        self::assertSame(['SELECT * FROM agentes WHERE codagente = ?;', [self::HOSTILE]], $db->statements[0]);
    }

    #[Test]
    public function insertBindsEveryColumnAndAssignsANewCode(): void
    {
        $db = new AgenteBoundParamsDbStub();
        $agente = $this->makeAgente($db, null);
        $agente->cargo = self::HOSTILE;

        self::assertTrue($agente->save());

        [$sql, $params] = end($db->statements);
        self::assertStringStartsWith('INSERT INTO agentes (codagente, nombre, apellidos,', $sql);
        self::assertSame(substr_count($sql, '?'), count($params));
        self::assertSame('8', $params[0], 'sin código se asigna el siguiente libre');
        self::assertSame('Ana', $params[1]);
        self::assertContains($agente->cargo, $params, "cargo (ya saneado por test()) va como parámetro");
        self::assertNoValueInSql($db);
    }

    #[Test]
    public function updateBindsEveryColumnAndTheCodeLast(): void
    {
        $db = new AgenteBoundParamsDbStub();
        $db->existsResult = [['codagente' => '3']];
        $agente = $this->makeAgente($db);

        self::assertTrue($agente->save());

        [$sql, $params] = end($db->statements);
        self::assertStringStartsWith('UPDATE agentes SET nombre = ?, apellidos = ?,', $sql);
        self::assertStringEndsWith(' WHERE codagente = ?;', $sql);
        self::assertSame(substr_count($sql, '?'), count($params));
        self::assertSame('Ana', $params[0]);
        self::assertSame('3', end($params));
        self::assertNoValueInSql($db);
    }

    #[Test]
    public function deleteBindsTheCode(): void
    {
        $db = new AgenteBoundParamsDbStub();

        $this->makeAgente($db)->delete();

        self::assertSame([['DELETE FROM agentes WHERE codagente = ?;', ['3']]], $db->statements);
    }
}
