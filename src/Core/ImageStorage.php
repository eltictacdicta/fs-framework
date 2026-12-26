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
 * Where uploaded images live: a folder on disk and the public URL it is served from.
 *
 * Both are rows of fs_vars, editable by an administrator from admin_home » Avanzado.
 * Without them it behaves as always: <FS_FOLDER>/imgs, served as the relative URL "imgs".
 * Plugins build paths as dir() . '/<plugin>/...' and URLs as url() . '/<plugin>/...'.
 */
final class ImageStorage
{
    public const VAR_DIR = 'images_dir';
    public const VAR_URL = 'images_url';
    public const DEFAULT_DIR = 'imgs';

    /** Top-level folders of the core: an update or a cache clean deletes what is in them. */
    private const CORE_DIRS = [
        'base', 'controller', 'model', 'view', 'src', 'themes', 'translations', 'docs', 'extras', 'config',
        'vendor', 'node_modules', 'plugins', 'tmp', 'backups', 'tests', 'openspec', '.git',
    ];

    /** @var array<string, ?string>|null Stored values, read once per request. */
    private static ?array $stored = null;

    /** Absolute folder, without trailing slash. A relative stored value is relative to FS_FOLDER. */
    public static function dir(): string
    {
        $dir = self::stored(self::VAR_DIR) ?? self::DEFAULT_DIR;

        return str_starts_with($dir, '/') ? $dir : FS_FOLDER . '/' . $dir;
    }

    /**
     * Public prefix, without trailing slash: an absolute http(s) URL or a path
     * relative to the site. Defaults to the folder when that one is relative.
     */
    public static function url(): string
    {
        $url = self::stored(self::VAR_URL);
        if ($url !== null) {
            return $url;
        }
        $dir = self::stored(self::VAR_DIR) ?? self::DEFAULT_DIR;

        // A folder outside the core has no URL of its own: admin_home asks for one.
        return self::isInsideCore($dir) ? $dir : self::DEFAULT_DIR;
    }

    /** Whether a stored folder value lives under FS_FOLDER (relative, without leading ".."). */
    public static function isInsideCore(string $dir): bool
    {
        return !str_starts_with($dir, '/') && !str_starts_with($dir, '..');
    }

    /**
     * File behind a URL returned by url(), or null when it is not under it.
     * Rejects ".." so a stored URL never reaches outside the folder.
     */
    public static function pathFor(string $url): ?string
    {
        $prefix = self::url() . '/';
        if (!str_starts_with($url, $prefix)) {
            return null;
        }
        $rest = substr($url, strlen($prefix));
        if ($rest === '' || in_array('..', explode('/', $rest), true)) {
            return null;
        }

        return self::dir() . '/' . $rest;
    }

    /** Canonical folder (absolute, or relative to FS_FOLDER) or null when unusable. */
    public static function normalizeDir(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            return null;
        }
        $absolute = str_starts_with($raw, '/');
        $dir = trim($raw, '/');
        // Leading ".." only, so the folder can sit next to or above the core (core in a subfolder, images at the web root).
        $rest = explode('/', $dir);
        while (!$absolute && ($rest[0] ?? null) === '..') {
            array_shift($rest);
        }
        if ($rest === [] || in_array('..', $rest, true) || in_array('.', $rest, true) || in_array('', $rest, true)) {
            return null;
        }

        $dir = ($absolute ? '/' : '') . $dir;
        $inCore = str_starts_with($dir, FS_FOLDER . '/') ? substr($dir, strlen(FS_FOLDER) + 1) : $dir;

        return in_array(explode('/', $inCore)[0], self::CORE_DIRS, true) ? null : $dir;
    }

    /** Canonical URL prefix (http(s) or site-relative path) or null when unusable. */
    public static function normalizeUrl(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if (preg_match('#^https?://#i', $raw) === 1) {
            return BaseUrl::normalize($raw);
        }
        if (preg_match('#^/?[A-Za-z0-9._~-]+(/[A-Za-z0-9._~-]+)*/?$#', $raw) !== 1
            || in_array('..', explode('/', $raw), true)) {
            return null;
        }

        return rtrim($raw, '/');
    }

    /** Raw stored value, or null when absent or the database is unreachable. */
    public static function stored(string $name): ?string
    {
        if (self::$stored === null) {
            self::$stored = [self::VAR_DIR => null, self::VAR_URL => null];
            try {
                $db = new \fs_db2();
                $rows = $db->connect() ? $db->select('SELECT * FROM fs_vars WHERE name IN ('
                    . $db->var2str(self::VAR_DIR) . ',' . $db->var2str(self::VAR_URL) . ');') : false;
                foreach ($rows ?: [] as $row) {
                    $value = trim((string) $row['varchar']);
                    self::$stored[$row['name']] = $value !== '' ? $value : null;
                }
            } catch (\Throwable $e) {
                error_log('ImageStorage: ' . $e->getMessage());
            }
        }

        return self::$stored[$name] ?? null;
    }

    /** Forget the values read in this request; call it after saving them. */
    public static function reset(?array $stored = null): void
    {
        self::$stored = $stored;
    }
}
