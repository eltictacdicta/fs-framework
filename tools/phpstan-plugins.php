<?php
/**
 * This file is part of FSFramework
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * @license LGPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Runs PHPStan for the installed plugins that opt in.
 *
 * The core names no plugin: each one declares its own analysis in
 * `plugins/<Name>/phpstan.php`, which returns
 *
 *   return [
 *       'paths' => ['Init.php', 'model'],   // relative to the plugin
 *       'siblings' => ['business_data'],    // plugins whose symbols it needs
 *   ];
 *
 * Plugins are separate, optional repositories. When a sibling is not installed
 * its symbols cannot be resolved, so that plugin is skipped with a notice
 * instead of reporting errors that are not in its code.
 *
 * Usage:
 *   ddev exec composer phpstan:plugins
 *   ddev exec php tools/phpstan-plugins.php --no-progress
 */

$root = dirname(__DIR__);
$phpstan = $root . '/vendor/dev-tools/bin/phpstan';

if (!is_file($phpstan)) {
    fwrite(STDERR, "PHPStan is not installed. Run:\n");
    fwrite(STDERR, "  ddev exec composer install --working-dir=dev-tools\n");
    exit(1);
}

$yamlList = static function (array $items): string {
    return implode("\n", array_map(static fn (string $item): string => '        - ' . $item, $items));
};

$extra = implode('', array_map(static fn (string $argument): string => ' ' . escapeshellarg($argument), array_slice($argv, 1)));
$failed = false;
$found = false;

foreach (glob($root . '/plugins/*/phpstan.php') ?: [] as $declaration) {
    $plugin = dirname($declaration);
    $name = basename($plugin);
    if (str_ends_with($name, '_back')) {
        continue;
    }
    $found = true;

    // Inside a function so its variables cannot overwrite the ones used here.
    $config = (static fn () => require $declaration)(); // NOSONAR: the returned value is needed; require_once returns true from the second call on
    if (!is_array($config) || empty($config['paths'])) {
        fwrite(STDERR, "[$name] phpstan.php must return an array with 'paths'.\n");
        $failed = true;
        continue;
    }

    $scanDirectories = [$root . '/base', $root . '/src', $plugin];
    $missing = [];
    foreach ($config['siblings'] ?? [] as $sibling) {
        if (is_dir($root . '/plugins/' . $sibling)) {
            $scanDirectories[] = $root . '/plugins/' . $sibling;
        } else {
            $missing[] = $sibling;
        }
    }
    if ($missing !== []) {
        fwrite(STDERR, "[$name] SKIPPED, not installed: " . implode(', ', $missing) . "\n");
        continue;
    }

    $temporary = sys_get_temp_dir() . '/phpstan-plugins-' . bin2hex(random_bytes(8)) . '.neon';
    $contents = "includes:\n"
        . '    - ' . $root . "/phpstan-plugins.neon\n"
        . "parameters:\n"
        . "    scanDirectories:\n" . $yamlList($scanDirectories) . "\n"
        . "    paths:\n" . $yamlList(array_map(static fn (string $path): string => $plugin . '/' . $path, $config['paths'])) . "\n";
    if (file_put_contents($temporary, $contents) === false) {
        fwrite(STDERR, "Could not create a temporary profile.\n");
        exit(1);
    }

    fwrite(STDERR, "[$name]\n");
    passthru(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpstan) . ' analyse -c ' . escapeshellarg($temporary)
        . ' --memory-limit=1G' . $extra,
        $exitCode
    );
    unlink($temporary);
    $failed = $failed || $exitCode !== 0;
}

if (!$found) {
    fwrite(STDERR, "No installed plugin declares a phpstan.php.\n");
}

exit($failed ? 1 : 0);
