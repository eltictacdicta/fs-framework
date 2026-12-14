<?php

declare(strict_types=1);

/**
 * This file is part of FSFramework
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace FSFramework\Core;

/**
 * Public base URL of the installation (FS_BASE_URL).
 *
 * Precedence, so existing installs keep behaving exactly as before:
 *  1. FS_BASE_URL defined in config.php (always wins).
 *  2. The `base_url` row in fs_vars, editable from admin_home » Avanzado.
 *  3. Nothing: PageDispatcher derives it from the request, as it always did.
 *
 * Consumers keep reading the FS_BASE_URL constant; this class only decides
 * whether the database value defines it. system_updater preserves the row of
 * the target server across a database restore, so restoring a backup taken
 * on another host does not import that host's URL.
 */
final class BaseUrl
{
    public const VAR_NAME = 'base_url';

    /** BootStamp entry caching the stored value between requests. */
    private const CACHE_NAME = 'core_base_url';

    /** Safety net for edits made outside admin_home (SQL, restore without cache clearing). */
    private const CACHE_TTL = 3600;

    /** Exception code of an unreachable database: expected (installer, outage), not logged. */
    private const DB_UNAVAILABLE = 1;

    public const SOURCE_CONFIG = 'config';
    public const SOURCE_DATABASE = 'database';
    public const SOURCE_REQUEST = 'request';

    private static ?string $source = null;

    /**
     * Canonical form (scheme://host[:port][/path], no trailing slash) or null
     * when the value is not a usable absolute http(s) URL.
     */
    public static function normalize(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || preg_match('/[\s\x00-\x1F\x7F]/', $raw) === 1) {
            return null;
        }

        $parts = parse_url($raw);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        // parse_url() splits but does not validate: "https://[not-ipv6]" would pass.
        if (!self::isValidHost($host)) {
            return null;
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme . '://' . $host . $port . $path;
    }

    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']')
                && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /**
     * Defines FS_BASE_URL from the database when config.php did not. Never
     * throws: any failure leaves the constant undefined (request fallback).
     */
    public static function defineFromDatabase(?\fs_db2 $db = null): void
    {
        if (defined('FS_BASE_URL')) {
            self::$source ??= self::SOURCE_CONFIG;
            return;
        }

        // Production path: the stored value only changes from admin_home, which
        // calls forgetCached(), so it is read from the database once an hour at
        // most instead of on every request. An injected $db reads it directly.
        try {
            $raw = $db === null
                ? \FSFramework\Core\Boot\BootStamp::instance()->remember(self::CACHE_NAME, self::CACHE_TTL, static fn (): ?string => self::fetch(new \fs_db2()))
                : self::fetch($db);
        } catch (\Throwable $e) {
            // Not cached: the next request reads the database again.
            self::logUnlessUnavailable($e);
            $raw = null;
        }
        $value = self::normalize(is_string($raw) ? $raw : null);
        if ($value !== null) {
            define('FS_BASE_URL', $value);
            self::$source = self::SOURCE_DATABASE;
        }
    }

    /** Where the current FS_BASE_URL came from; null when it is not defined yet. */
    public static function source(): ?string
    {
        if (self::$source !== null) {
            return self::$source;
        }

        return defined('FS_BASE_URL') ? self::SOURCE_REQUEST : null;
    }

    /** Raw stored value, or null when absent or unreadable. */
    public static function readStored(?\fs_db2 $db = null): ?string
    {
        try {
            return self::fetch($db ?? new \fs_db2());
        } catch (\Throwable $e) {
            self::logUnlessUnavailable($e);
            return null;
        }
    }

    /**
     * Stored value, or null when absent.
     *
     * @throws \RuntimeException when the database is unreachable or the query fails (a failure is never cached as "absent")
     */
    private static function fetch(\fs_db2 $db): ?string
    {
        if (!$db->connect()) {
            throw new \RuntimeException('database unavailable', self::DB_UNAVAILABLE);
        }

        $rows = $db->select('SELECT * FROM fs_vars WHERE name = ' . $db->var2str(self::VAR_NAME) . ';');
        if ($rows === false) {
            // A failed query is not "no value": throw so it is not cached.
            throw new \RuntimeException('could not read ' . self::VAR_NAME);
        }
        $value = isset($rows[0]['varchar']) ? (string) $rows[0]['varchar'] : '';

        return $value !== '' ? $value : null;
    }

    /** Drops the boot-time cache of the stored value; call it after saving or deleting it. */
    public static function forgetCached(): void
    {
        \FSFramework\Core\Boot\BootStamp::instance()->forget(self::CACHE_NAME);
    }

    private static function logUnlessUnavailable(\Throwable $e): void
    {
        if ($e->getCode() !== self::DB_UNAVAILABLE) {
            error_log('BaseUrl: ' . $e->getMessage());
        }
    }

    /** Test hook: forget the resolved source. */
    public static function reset(): void
    {
        self::$source = null;
    }
}
