<?php

namespace Tests\Base;

use PHPUnit\Framework\TestCase;

class FsListDecorationEscapingTest extends TestCase
{
    private \fs_list_decoration $decoration;

    protected function setUp(): void
    {
        require_once FS_FOLDER . '/base/fs_list_decoration.php';
        $this->decoration = (new \ReflectionClass(\fs_list_decoration::class))->newInstanceWithoutConstructor();
    }

    public function testTextCellsAreEscapedOnlyOnce(): void
    {
        $column = ['type' => 'string', 'class' => 'x"y', 'base_url' => ''];

        $this->assertSame(
            '<td class="x&quot;y">&lt;b&gt;a&lt;/b&gt; R&amp;D</td>',
            $this->decoration->show('c', $column, ['c' => '<b>a</b> R&amp;D'])
        );
    }

    public function testLinksEncodeTheValue(): void
    {
        $column = ['type' => 'string', 'class' => '', 'base_url' => 'index.php?page=x&cod='];

        $this->assertStringContainsString(
            'href="index.php?page=x&amp;cod=a%22%20onclick%3D%26"',
            $this->decoration->show('c', $column, ['c' => 'a" onclick=&'])
        );

        $this->decoration->add_row_url('t', 'index.php?cod=', 'c');
        $this->assertSame(' clickableRow" href="index.php?cod=1%22x"', $this->decoration->row_class('t', ['c' => '1"x']));
    }
}
