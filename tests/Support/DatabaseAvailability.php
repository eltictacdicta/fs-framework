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

namespace Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Guard for tests that need the real database configured in tests/bootstrap.php.
 *
 * The root suite is meant to run without a database. Tests that still reach
 * fs_db2 (legacy models, fs_login, controllers) carry #[Group('database')] and
 * call requireOrSkip() first: with the ddev database up they run as before;
 * without it they are skipped instead of erroring on the connection.
 *
 * Set FS_TESTS_REQUIRE_DB=1 to turn a missing database into a failure (CI jobs
 * that provide a database service must not silently skip these tests).
 */
final class DatabaseAvailability
{
    private static ?bool $available = null;
    private static string $reason = '';

    public static function requireOrSkip(): void
    {
        if (self::isAvailable()) {
            return;
        }

        $message = 'Database not reachable (' . self::$reason . ').';
        if (in_array(strtolower((string) getenv('FS_TESTS_REQUIRE_DB')), ['1', 'true', 'yes'], true)) {
            TestCase::fail($message . ' FS_TESTS_REQUIRE_DB is set.');
        }

        TestCase::markTestSkipped($message . ' Run inside ddev to execute this test.');
    }

    public static function isAvailable(): bool
    {
        if (self::$available === null) {
            self::$available = self::probe();
        }

        return self::$available;
    }

    /**
     * Sets self::$reason and returns false on the first check that fails.
     */
    private static function probe(): bool
    {
        if (!defined('FS_DB_HOST') || !defined('FS_DB_PORT')) {
            self::$reason = 'FS_DB_HOST/FS_DB_PORT not defined';
            return false;
        }

        $host = (string) FS_DB_HOST;
        $port = (int) FS_DB_PORT;

        return self::portIsOpen($host, $port) && self::credentialsAreAccepted($host, $port);
    }

    /**
     * Fast TCP probe: an unresolvable host or closed port must not cost a full
     * driver timeout on every guarded test.
     */
    private static function portIsOpen(string $host, int $port): bool
    {
        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($host, $port, $errno, $errstr, 1.0);
        if ($socket === false) {
            self::$reason = sprintf('%s:%d unreachable: %s', $host, $port, $errstr !== '' ? $errstr : 'error ' . $errno);
            return false;
        }

        fclose($socket);
        return true;
    }

    /**
     * MySQL only: checks the configured user can log in. Other engines are
     * considered available once their port answers.
     */
    private static function credentialsAreAccepted(string $host, int $port): bool
    {
        $isMysql = defined('FS_DB_TYPE') && strtoupper((string) FS_DB_TYPE) === 'MYSQL' && class_exists(\mysqli::class);
        if (!$isMysql) {
            return true;
        }

        $driver = new \mysqli_driver();
        $previousMode = $driver->report_mode;
        $driver->report_mode = MYSQLI_REPORT_OFF;
        try {
            $link = mysqli_init();
            $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
            $ok = @$link->real_connect($host, (string) FS_DB_USER, (string) FS_DB_PASS, (string) FS_DB_NAME, $port);
            if ($ok) {
                $link->close();
            } else {
                self::$reason = 'MySQL login failed: ' . mysqli_connect_error();
            }
        } finally {
            $driver->report_mode = $previousMode;
        }

        return (bool) $ok;
    }
}
