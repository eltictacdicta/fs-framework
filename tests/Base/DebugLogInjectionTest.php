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

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Debug log lines built from user data (SQL, uploaded plugin names) must not
 * be able to forge extra entries in the PHP error log (log injection).
 *
 * Each test runs in its own process because the debug branch requires the
 * FS_DEBUG constant, which cannot be undefined afterwards.
 */
class DebugLogInjectionTest extends TestCase
{
    private string $logFile;

    private function enableDebugLogCapture(): void
    {
        if (!defined('FS_DEBUG')) {
            define('FS_DEBUG', true);
        }

        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'fs_debug_log_');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        if (isset($this->logFile) && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    /**
     * @return list<string>
     */
    private function loggedLines(): array
    {
        $contents = (string) file_get_contents($this->logFile);

        return array_values(array_filter(explode("\n", $contents), static fn(string $l) => $l !== ''));
    }

    #[RunInSeparateProcess]
    public function testMysqlDebugLogEscapesLineBreaks(): void
    {
        require_once FS_FOLDER . '/base/fs_core_log.php';
        require_once FS_FOLDER . '/base/fs_db_engine.php';
        require_once FS_FOLDER . '/base/fs_mysql.php';
        $this->enableDebugLogCapture();

        $ref = new ReflectionMethod(\fs_mysql::class, 'logDebug');
        $ref->setAccessible(true);
        $ref->invoke(null, "Query FAILED: SELECT 'x'\nFS_DEBUG: forged entry\r\n");

        $lines = $this->loggedLines();
        $this->assertCount(1, $lines, 'a single debug message must produce a single log line');
        $this->assertStringContainsString('\\nFS_DEBUG: forged entry\\r\\n', $lines[0]);
    }

    #[RunInSeparateProcess]
    public function testPluginAuditDebugLogEscapesLineBreaks(): void
    {
        require_once FS_FOLDER . '/base/fs_cache.php';
        require_once FS_FOLDER . '/base/fs_core_log.php';
        require_once FS_FOLDER . '/base/fs_plugin_manager.php';
        $this->enableDebugLogCapture();

        $auditFile = FS_FOLDER . '/tmp/audit/plugin_audit.log';
        $snapshot = is_file($auditFile) ? (string) file_get_contents($auditFile) : false;

        try {
            $ref = new ReflectionMethod(\fs_plugin_manager::class, 'auditLog');
            $ref->setAccessible(true);
            $ref->invoke(new \fs_plugin_manager(), 'install', "evil\nPlugin audit: forged", ['success' => true]);
        } finally {
            if ($snapshot === false) {
                @unlink($auditFile);
            } else {
                @file_put_contents($auditFile, $snapshot, LOCK_EX);
            }
        }

        $lines = array_values(array_filter(
            $this->loggedLines(),
            static fn(string $l) => str_contains($l, 'Plugin audit:')
        ));
        $this->assertCount(1, $lines, 'the plugin name must not split the audit debug line');
        $this->assertStringContainsString('install on evil\\nPlugin audit: forged', $lines[0]);
    }
}
