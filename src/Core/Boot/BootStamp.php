<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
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

namespace FSFramework\Core\Boot;

/**
 * Per-request boot work that only needs to happen once: file stamps in tmp/.
 *
 * Plugin Init classes run on every request, before any page. Work that is
 * idempotent but costs queries (settings upgrades, "does the role exist?",
 * schema backfills) should run once per deploy, not once per request. A stamp
 * records that a named step ran with a given fingerprint (plugin version, code
 * mtimes...) and when; reading it costs one small file read and no query.
 *
 * - {@see run()}: run a step unless it ran with this fingerprint less than
 *   $ttl seconds ago. A step that throws leaves no stamp, so the next request
 *   retries. The TTL is the self-healing safety net (a row deleted by hand).
 * - {@see remember()}: cache a small value read from the database at boot.
 * - {@see lottery()}: housekeeping (sweeping expired temp files) on a fraction
 *   of the requests, like PHP's session garbage collector.
 *
 * Stamps are scoped by database identity, so two installs sharing a folder do
 * not share them.
 *
 * Invalidation bumps a generation token. {@see run()} and {@see remember()}
 * publish only if the generation did not change while they computed, and
 * re-check it after publishing: a request that read the old value can never
 * re-publish it after {@see forget()} or {@see invalidateAll()}. {@see invalidateAll()} drops them all; the core calls it from
 * {@see \FSFramework\Core\Schema\CoreSchemaBootstrap::invalidate()} (cache
 * clearing, database restore).
 */
final class BootStamp
{
    public const DEFAULT_TTL = 3600;

    private const FILE_PREFIX = 'boot_';

    /** Generation token file (not *.json, so invalidateAll() keeps it). */
    private const GENERATION_FILE = 'generation';

    private static ?self $instance = null;

    /** @var array<string, true> steps already handled in this request */
    private array $handled = [];

    /**
     * @param string $prefix path prefix of every stamp file (directory + name prefix)
     * @param string $scope  identity of the database the stamps belong to
     */
    public function __construct(private string $prefix, private string $scope)
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(self::defaultPrefix(), self::databaseScope());
    }

    /** Test hook: replace (or with null, forget) the shared instance. */
    public static function setInstance(?self $instance): void
    {
        self::$instance = $instance;
    }

    /**
     * Runs $step unless it already ran with $fingerprint less than $ttl seconds
     * ago (a $ttl of 0 or less never expires). Within a request each name runs
     * at most once.
     *
     * @param callable(): mixed $step
     * @return bool whether the step ran
     */
    public function run(string $name, string $fingerprint, callable $step, int $ttl = self::DEFAULT_TTL, ?int $now = null): bool
    {
        if (isset($this->handled[$name])) {
            return false;
        }
        $this->handled[$name] = true;

        $now ??= time();
        if ($this->isFresh($name, $fingerprint, $ttl, $now)) {
            return false;
        }

        $generation = $this->generation();
        $step();
        $this->publish($name, ['fp' => $fingerprint, 'at' => $now, 'value' => null], $generation);

        return true;
    }

    /** Whether $name has a stamp with this fingerprint younger than $ttl seconds. */
    public function isFresh(string $name, string $fingerprint, int $ttl = self::DEFAULT_TTL, ?int $now = null): bool
    {
        $record = $this->read($name);
        if ($record === null || ($record['fp'] ?? null) !== $fingerprint) {
            return false;
        }

        return $ttl <= 0 || ($now ?? time()) - (int) ($record['at'] ?? 0) < $ttl;
    }

    /**
     * Records that $name ran with $fingerprint at $at (default: now). Never
     * throws: a stamp that cannot be written only means the step runs again.
     */
    public function mark(string $name, string $fingerprint, ?int $at = null, mixed $value = null): void
    {
        $this->write($name, ['fp' => $fingerprint, 'at' => $at ?? time(), 'value' => $value]);
    }

    /**
     * Returns the value cached under $name, computing and storing it when it is
     * missing or older than $ttl seconds. $compute must return JSON-encodable data.
     *
     * @template T
     * @param callable(): T $compute
     * @return T
     */
    public function remember(string $name, int $ttl, callable $compute, ?int $now = null): mixed
    {
        $now ??= time();
        $record = $this->read($name);
        if ($record !== null && array_key_exists('value', $record) && ($ttl <= 0 || $now - (int) ($record['at'] ?? 0) < $ttl)) {
            return $record['value'];
        }

        $generation = $this->generation();
        $value = $compute();
        $this->publish($name, ['fp' => '', 'at' => $now, 'value' => $value], $generation);

        return $value;
    }

    /** Drops the stamp of $name, so the next request runs or recomputes it. */
    public function forget(string $name): void
    {
        unset($this->handled[$name]);
        // Bump first: a computation in flight then sees the change and does not publish.
        self::bumpGeneration($this->prefix);
        $file = $this->file($name);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /** Drops every boot stamp of every database (cache clearing, restore). */
    public static function invalidateAll(): void
    {
        self::bumpGeneration(self::defaultPrefix());
        foreach (glob(self::defaultPrefix() . '*.json') ?: [] as $file) {
            @unlink($file);
        }
        self::$instance?->resetRequestState();
    }

    /** Forgets which steps ran in this request (tests and long-running workers). */
    public function resetRequestState(): void
    {
        $this->handled = [];
    }

    /**
     * True on $chances out of $outOf calls: for housekeeping that only needs
     * to happen now and then (sweeping expired temporary files).
     */
    public static function lottery(int $chances = 1, int $outOf = 100): bool
    {
        if ($outOf <= 1 || $chances >= $outOf) {
            return true;
        }

        return $chances > 0 && random_int(1, $outOf) <= $chances;
    }

    /** Short hash of the configured database, so stamps do not cross installs. */
    public static function databaseScope(): string
    {
        $db = implode('|', array_map(
            static fn (string $c): string => defined($c) ? (string) constant($c) : '',
            ['FS_DB_TYPE', 'FS_DB_HOST', 'FS_DB_PORT', 'FS_DB_NAME']
        ));

        return substr(md5($db), 0, 12);
    }

    /** FS_TMP_NAME is a name prefix, not always a directory: it may lack the trailing slash. */
    private static function defaultPrefix(): string
    {
        return (defined('FS_FOLDER') ? FS_FOLDER : '.') . '/tmp/'
            . (defined('FS_TMP_NAME') ? FS_TMP_NAME : '') . self::FILE_PREFIX;
    }

    private function file(string $name): string
    {
        $safe = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);

        return $this->prefix . $safe . '_' . substr(md5($name), 0, 8) . '_' . $this->scope . '.json';
    }

    /**
     * Writes a stamp computed since $generation, unless an invalidation
     * happened meanwhile. Re-checked after the write: an invalidation that
     * raced with it removes what was just published.
     *
     * @param array<string, mixed> $record
     */
    private function publish(string $name, array $record, string $generation): void
    {
        if ($this->generation() !== $generation) {
            return;
        }
        $this->write($name, $record);
        if ($this->generation() !== $generation) {
            @unlink($this->file($name));
        }
    }

    private function generation(): string
    {
        return (string) @file_get_contents($this->prefix . self::GENERATION_FILE);
    }

    private static function bumpGeneration(string $prefix): void
    {
        $file = $prefix . self::GENERATION_FILE;
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, bin2hex(random_bytes(8))) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /** @return array<string, mixed>|null */
    private function read(string $name): ?array
    {
        $file = $this->file($name);
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $record */
    private function write(string $name, array $record): void
    {
        $file = $this->file($name);
        $json = json_encode($record);
        if ($json === false) {
            return;
        }

        // Write then rename: a concurrent reader sees the old stamp or the new
        // one, never a half-written file.
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            error_log('[BootStamp] could not write ' . $file);
        }
    }
}
