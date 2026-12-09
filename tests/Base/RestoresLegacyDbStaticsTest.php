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

namespace Tests\Base;

use PHPUnit\Framework\TestCase;
use Tests\Support\RestoresLegacyDbStatics;

require_once FS_FOLDER . '/base/fs_core_log.php';
require_once FS_FOLDER . '/base/fs_db2.php';
require_once FS_FOLDER . '/base/fs_model.php';

/** A fake engine installed in the fs_db2/fs_model statics must not outlive its test. */
final class RestoresLegacyDbStaticsTest extends TestCase
{
    use RestoresLegacyDbStatics;

    private function engine(): mixed
    {
        return (new \ReflectionProperty(\fs_db2::class, 'engine'))->getValue();
    }

    private function checked(): mixed
    {
        return (new \ReflectionProperty(\fs_model::class, 'checked_tables'))->getValue();
    }

    public function test_restore_puts_back_the_state_before_the_fake(): void
    {
        $engine = $this->engine();
        $checked = $this->checked();

        $this->snapshotLegacyDbStatics();
        (new \ReflectionProperty(\fs_db2::class, 'engine'))->setValue(null, new \stdClass());
        (new \ReflectionProperty(\fs_model::class, 'checked_tables'))->setValue(null, ['fake']);
        $this->snapshotLegacyDbStatics(); // a second snapshot keeps the first, real state
        $this->restoreLegacyDbStatics();

        $this->assertSame($engine, $this->engine());
        $this->assertSame($checked, $this->checked());
    }

    public function test_restore_without_snapshot_changes_nothing(): void
    {
        (new \ReflectionProperty(\fs_model::class, 'checked_tables'))->setValue(null, ['kept']);
        $this->restoreLegacyDbStatics();

        $this->assertSame(['kept'], $this->checked());
        (new \ReflectionProperty(\fs_model::class, 'checked_tables'))->setValue(null, null);
    }
}
