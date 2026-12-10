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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\RestoresLegacyDbStatics;

require_once FS_FOLDER . '/base/fs_core_log.php';
require_once FS_FOLDER . '/base/fs_db_engine.php';
require_once FS_FOLDER . '/base/fs_mysql.php';
require_once FS_FOLDER . '/base/fs_db2.php';

/**
 * fs_db2::bind_value() is the bound-parameter counterpart of var2str(): same
 * conversions (NULL, booleans, d-m-Y dates), but the value travels unquoted
 * and unescaped because the driver sends it apart from the SQL.
 */
final class FsDb2BindValueTest extends TestCase
{
    use RestoresLegacyDbStatics;

    private \fs_db2 $db;

    protected function setUp(): void
    {
        $this->snapshotLegacyDbStatics();

        // Connected engine double: only what var2str()/bind_value() consult.
        $engine = new class () {
            public function connected(): bool
            {
                return true;
            }

            public function date_style(): string
            {
                return 'Y-m-d';
            }

            public function escape_string(string $value): string
            {
                return addslashes($value);
            }
        };
        (new \ReflectionProperty(\fs_db2::class, 'engine'))->setValue(null, $engine);

        $this->db = (new \ReflectionClass(\fs_db2::class))->newInstanceWithoutConstructor();
    }

    protected function tearDown(): void
    {
        $this->restoreLegacyDbStatics();
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function values(): iterable
    {
        yield 'null stays null' => [null, null];
        // FS_DB_TYPE is MYSQL in the test bootstrap: booleans become 1/0, never ''.
        yield 'true' => [true, 1];
        yield 'false is not an empty string' => [false, 0];
        yield 'int' => [42, 42];
        yield 'float' => [1.5, 1.5];
        yield 'date d-m-Y to engine style' => ['09-12-2026', '2026-12-09'];
        yield 'datetime d-m-Y H:i:s to engine style' => ['09-12-2026 08:05:03', '2026-12-09 08:05:03'];
        yield 'impossible date becomes null' => ['31-02-2026', null];
        yield 'text is not quoted nor escaped' => ["O'Brien\" OR 1=1 --", "O'Brien\" OR 1=1 --"];
    }

    #[Test]
    #[DataProvider('values')]
    public function convertsLikeVar2strWithoutQuoting(mixed $input, mixed $expected): void
    {
        self::assertSame($expected, $this->db->bind_value($input));
    }

    #[Test]
    public function var2strKeepsItsQuotedOutput(): void
    {
        self::assertSame('NULL', $this->db->var2str(null));
        self::assertSame('TRUE', $this->db->var2str(true));
        self::assertSame("'2026-12-09'", $this->db->var2str('09-12-2026'));
        self::assertSame("'2026-12-09 08:05:03'", $this->db->var2str('09-12-2026 08:05:03'));
        self::assertSame('NULL', $this->db->var2str('31-02-2026'));
        self::assertSame("'O\\'Brien'", $this->db->var2str("O'Brien"));
    }
}
