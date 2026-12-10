<?php

declare(strict_types=1);

/**
 * Fails when the committed vendor/ does not match composer.lock.
 *
 * vendor/ is versioned on purpose (deployments run without composer install),
 * so a change that only touches composer.lock - such as a Dependabot pull
 * request - leaves production on the old code while security alerts close.
 *
 * Usage: php tools/check-vendor-sync.php
 */

$root = dirname(__DIR__);

/**
 * @return array<string, string> package name => version
 */
function fsPackageVersions(string $file, bool $isLock): array
{
    $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $packages = $isLock
        ? array_merge($data['packages'] ?? [], $data['packages-dev'] ?? [])
        : ($data['packages'] ?? $data);

    $versions = [];
    foreach ($packages as $package) {
        $versions[$package['name']] = $package['version'];
    }

    return $versions;
}

$lock = fsPackageVersions($root . '/composer.lock', true);
$installed = fsPackageVersions($root . '/vendor/composer/installed.json', false);

$problems = [];
foreach ($lock as $name => $version) {
    $actual = $installed[$name] ?? null;
    if ($actual !== $version) {
        $problems[] = sprintf('%s: composer.lock=%s vendor=%s', $name, $version, $actual ?? 'missing');
    }
}
foreach (array_diff_key($installed, $lock) as $name => $version) {
    $problems[] = sprintf('%s: in vendor (%s) but not in composer.lock', $name, $version);
}

if ($problems === []) {
    echo 'vendor/ matches composer.lock (' . count($lock) . " packages).\n";
    exit(0);
}

fwrite(STDERR, "vendor/ is out of sync with composer.lock:\n  - " . implode("\n  - ", $problems) . "\n");
fwrite(STDERR, "Run `ddev exec composer install` and commit vendor/ together with composer.lock.\n");
exit(1);
