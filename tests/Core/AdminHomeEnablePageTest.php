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

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\TestCase;

/**
 * Enabling pages from admin_home builds each controller only to read its page
 * data. It must do so in "registering pages" mode, or the controller runs its
 * private_core() and a page that answers on its own (JSON, downloads) prints
 * its response inside admin_home.
 */
final class AdminHomeEnablePageTest extends TestCase
{
    private static function body(string $src, string $method): string
    {
        $start = strpos($src, 'private function ' . $method . '(');
        self::assertNotFalse($start, $method . '() must exist');
        $next = strpos($src, "\n    private function ", $start + 1);

        return substr($src, $start, $next === false ? null : $next - $start);
    }

    public function test_enable_page_registers_controllers_with_the_registering_flag(): void
    {
        $src = (string) file_get_contents(FS_FOLDER . '/controller/admin_home.php');
        $enable = self::body($src, 'enable_page');

        $this->assertMatchesRegularExpression(
            '/setRegisteringPluginPages\(true\);\s*try \{\s*return \$this->register_page\(\$page\);\s*\} finally \{\s*\\\\fs_controller::setRegisteringPluginPages\(false\);/',
            $enable,
            'the flag is set around the whole registration and always reset'
        );

        $register = self::body($src, 'register_page');
        $this->assertStringContainsString('new $fullClass()', $register, 'modern controllers are built inside the flag');
        $this->assertStringContainsString('new $page->name()', $register, 'legacy controllers are built inside the flag');
    }

    public function test_the_flag_stops_the_controller_before_private_core(): void
    {
        $src = (string) file_get_contents(FS_FOLDER . '/base/fs_controller.php');
        $flag = strpos($src, 'if (self::$registeringPluginPages) {');
        $core = strpos($src, '$this->private_core();');

        $this->assertNotFalse($flag);
        $this->assertNotFalse($core);
        $this->assertLessThan($core, $flag, 'the constructor returns before running private_core()');
    }
}
