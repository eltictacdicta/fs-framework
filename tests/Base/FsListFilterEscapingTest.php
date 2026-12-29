<?php

namespace Tests\Base;

use PHPUnit\Framework\TestCase;

class FsListFilterEscapingTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once FS_FOLDER . '/base/fs_list_filter.php';
        require_once FS_FOLDER . '/base/fs_list_filter_date.php';
        require_once FS_FOLDER . '/base/fs_list_filter_select.php';
    }

    public function testDateFilterEscapesInvalidValuesAndConvertsValidOnes(): void
    {
        $filter = new \fs_list_filter_date('fecha', 'desde', '>=');

        $filter->value = '"><script>x</script>';
        $this->assertStringNotContainsString('<script', $filter->show());

        $filter->value = '29-12-2026';
        $this->assertStringContainsString('value="2026-12-29"', $filter->show());
    }

    public function testSelectFilterEscapesOptionsWithoutDoubleEscaping(): void
    {
        $filter = new \fs_list_filter_select('tipo', 'tipo', ['a"b' => '<b>x</b>', 'c' => 'R&amp;D']);
        $filter->value = 'a"b';
        $html = $filter->show();

        $this->assertStringContainsString('<option value="a&quot;b" selected="">&lt;b&gt;x&lt;/b&gt;</option>', $html);
        $this->assertStringContainsString('>R&amp;D</option>', $html);
    }
}
