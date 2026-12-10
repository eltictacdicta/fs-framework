<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 * Copyright (C) 2013-2020 Carlos Garcia Gomez <neorazorx@gmail.com>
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

namespace Tests\Support;

/**
 * For tests that install a fake engine in the legacy statics of `fs_db2` and
 * `fs_model`: those statics outlive the test, so later tests in the same
 * process would inherit the fake.
 *
 * Call `snapshotLegacyDbStatics()` before touching them and
 * `restoreLegacyDbStatics()` in `tearDown()`. Restoring without a snapshot is a
 * no-op, so it is safe in a tearDown shared by tests that never install a fake.
 */
trait RestoresLegacyDbStatics
{
    /** @var array<string, array<string, mixed>>|null class => property => value */
    private ?array $legacyDbStaticsSnapshot = null;

    /** @return array<string, list<string>> */
    private static function legacyDbStaticProperties(): array
    {
        return [
            \fs_db2::class => ['engine', 'table_list', 'auto_transactions'],
            \fs_model::class => ['checked_tables', 'base_dir', 'core_log'],
        ];
    }

    protected function snapshotLegacyDbStatics(): void
    {
        if ($this->legacyDbStaticsSnapshot !== null) {
            return; // keep the first, real state
        }
        $snapshot = [];
        foreach (self::legacyDbStaticProperties() as $class => $properties) {
            if (!class_exists($class)) {
                continue;
            }
            foreach ($properties as $property) {
                $ref = new \ReflectionProperty($class, $property);
                $snapshot[$class][$property] = $ref->getValue();
            }
        }
        $this->legacyDbStaticsSnapshot = $snapshot;
    }

    protected function restoreLegacyDbStatics(): void
    {
        if ($this->legacyDbStaticsSnapshot === null) {
            return;
        }
        foreach ($this->legacyDbStaticsSnapshot as $class => $properties) {
            foreach ($properties as $property => $value) {
                (new \ReflectionProperty($class, $property))->setValue(null, $value);
            }
        }
        $this->legacyDbStaticsSnapshot = null;
    }
}
