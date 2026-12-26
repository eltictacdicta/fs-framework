<?php
declare(strict_types=1);

namespace Tests\Support;

/**
 * For fake databases that match on SQL text: shows each bound value in place of
 * its `?`. Tests only; production code never puts values in the SQL.
 */
trait RendersBoundSql
{
    public function bind_value($val)
    {
        return $val;
    }

    private function renderBound(string $sql, array $params): string
    {
        return (string) preg_replace_callback('/\?/', function () use (&$params): string {
            return $this->var2str(array_shift($params));
        }, $sql);
    }
}
