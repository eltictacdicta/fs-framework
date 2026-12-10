<?php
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

use fs_user;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/model/core/fs_user.php';

/**
 * Database double that records every statement with its bound parameters.
 */
final class FsUserBoundParamsDbStub
{
    /** @var array<int, array<string, mixed>>|false */
    public array|false $existsResult = false;

    /** @var list<array{string, array<int, mixed>}> */
    public array $statements = [];

    public function select(string $sql, array $params = []): array|false
    {
        $this->statements[] = [$sql, $params];

        return str_starts_with($sql, 'SELECT * FROM fs_users WHERE nick') ? $this->existsResult : false;
    }

    public function exec(string $sql, $transaction = null, array $params = []): bool
    {
        $this->statements[] = [$sql, $params];

        return true;
    }

    public function bind_value($value): mixed
    {
        return is_bool($value) ? ($value ? 1 : 0) : $value;
    }
}

/**
 * fs_user values reach the database only as bound parameters: the user nick,
 * email and agent come from admin forms (Sonar phpsecurity:S3649), so no value
 * may be concatenated into the SQL text.
 */
final class FsUserBoundParamsTest extends TestCase
{
    private const HOSTILE_EMAIL = "x'); drop table fs_users; --@example.com";

    private function makeUser(FsUserBoundParamsDbStub $db): fs_user
    {
        return new class ($db) extends fs_user {
            public function __construct(FsUserBoundParamsDbStub $db)
            {
                // @phpstan-ignore assign.propertyType (anonymous stub exposes only the fs_db2 methods fs_user uses)
                $this->db = $db;
                $this->table_name = 'fs_users';
                // @phpstan-ignore assign.propertyType (no-op cache: save()/delete() only clear a key)
                $this->cache = new class () {
                    public function delete(string $key): void
                    {
                    }
                };
                $this->nick = 'user1';
                $this->password = 'hash';
                $this->log_key = 'key';
                $this->admin = false;
                $this->enabled = true;
                $this->last_login = '09-12-2026';
            }

            protected function new_error_msg($msg)
            {
            }
        };
    }

    private static function assertNoValueInSql(FsUserBoundParamsDbStub $db): void
    {
        foreach ($db->statements as [$sql]) {
            self::assertStringNotContainsString('user1', $sql);
            self::assertStringNotContainsString('drop table', $sql);
        }
    }

    #[Test]
    public function insertBindsEveryColumn(): void
    {
        $db = new FsUserBoundParamsDbStub();
        $user = $this->makeUser($db);
        $user->email = self::HOSTILE_EMAIL;

        self::assertTrue($user->save());

        [$sql, $params] = end($db->statements);
        self::assertStringStartsWith('INSERT INTO fs_users (nick, password, email,', $sql);
        self::assertSame(substr_count($sql, '?'), count($params));
        self::assertSame('user1', $params[0]);
        self::assertSame(self::HOSTILE_EMAIL, $params[2]);
        self::assertSame(0, $params[5], 'admin=false must be bound as 0, never as an empty string');
        self::assertSame(1, $params[6], 'enabled=true must be bound as 1');
        self::assertNoValueInSql($db);
    }

    #[Test]
    public function updateBindsEveryColumnAndTheNickLast(): void
    {
        $db = new FsUserBoundParamsDbStub();
        $db->existsResult = [['nick' => 'user1']];
        $user = $this->makeUser($db);
        $user->email = self::HOSTILE_EMAIL;

        self::assertTrue($user->save());

        [$sql, $params] = end($db->statements);
        self::assertStringStartsWith('UPDATE fs_users SET password = ?, email = ?,', $sql);
        self::assertStringEndsWith(' WHERE nick = ?;', $sql);
        self::assertSame(substr_count($sql, '?'), count($params));
        self::assertSame(self::HOSTILE_EMAIL, $params[1]);
        self::assertSame('user1', end($params));
        self::assertNoValueInSql($db);
    }

    #[Test]
    public function deleteBindsTheNick(): void
    {
        $db = new FsUserBoundParamsDbStub();
        $user = $this->makeUser($db);

        $user->delete();

        $deletes = array_values(array_filter($db->statements, static fn(array $s) => str_starts_with($s[0], 'DELETE')));
        self::assertNotEmpty($deletes);
        self::assertSame(['DELETE FROM fs_users WHERE nick = ?;', ['user1']], $deletes[0]);
    }
}
