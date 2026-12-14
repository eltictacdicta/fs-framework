<?php

declare(strict_types=1);

namespace Tests\Core;

use FSFramework\Core\BaseUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_db2.php';

/**
 * FS_BASE_URL can live in fs_vars; config.php keeps winning so existing
 * installs do not change, and a bad stored value never defines the constant.
 */
final class BaseUrlTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function urls(): iterable
    {
        yield 'https' => ['https://erp.example.com', 'https://erp.example.com'];
        yield 'trailing slash and case' => ['HTTPS://ERP.Example.com/', 'https://erp.example.com'];
        yield 'port and subdirectory' => ['http://host:8080/fs/', 'http://host:8080/fs'];
        yield 'surrounding spaces' => ['  https://a.example  ', 'https://a.example'];
        yield 'localhost' => ['http://localhost', 'http://localhost'];
        yield 'ipv4' => ['http://192.168.1.10:8000', 'http://192.168.1.10:8000'];
        yield 'ipv6' => ['https://[::1]:8443/', 'https://[::1]:8443'];
        yield 'bracketed non-ip' => ['https://[no-es-ipv6]', null];
        yield 'invalid hostname' => ['https://bad_host!.example', null];
        yield 'empty label' => ['https://a..example', null];
        yield 'empty' => ['', null];
        yield 'relative' => ['/index.php', null];
        yield 'no scheme' => ['erp.example.com', null];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'ftp' => ['ftp://erp.example.com', null];
        yield 'userinfo' => ['https://user:pw@erp.example.com', null];
        yield 'query' => ['https://erp.example.com/?x=1', null];
        yield 'fragment' => ['https://erp.example.com/#x', null];
        yield 'inner whitespace' => ["https://erp.example.com/a b", null];
        yield 'header injection' => ["https://erp.example.com\r\nX: y", null];
    }

    #[DataProvider('urls')]
    public function testNormalize(string $raw, ?string $expected): void
    {
        $this->assertSame($expected, BaseUrl::normalize($raw));
    }

    #[RunInSeparateProcess]
    public function testDatabaseValueDefinesTheConstantWhenConfigDoesNot(): void
    {
        BaseUrl::reset();
        BaseUrl::defineFromDatabase($this->db('https://stored.example/'));

        $this->assertSame('https://stored.example', constant('FS_BASE_URL'));
        $this->assertSame(BaseUrl::SOURCE_DATABASE, BaseUrl::source());
    }

    #[RunInSeparateProcess]
    public function testConfigConstantWinsAndTheDatabaseIsNotRead(): void
    {
        define('FS_BASE_URL', 'https://from-config.example');
        BaseUrl::reset();
        $db = $this->db('https://stored.example');

        BaseUrl::defineFromDatabase($db);

        $this->assertSame('https://from-config.example', FS_BASE_URL);
        $this->assertSame(BaseUrl::SOURCE_CONFIG, BaseUrl::source());
        $this->assertSame(0, $db->selects);
    }

    #[RunInSeparateProcess]
    public function testInvalidOrMissingValueLeavesTheRequestFallback(): void
    {
        BaseUrl::reset();
        BaseUrl::defineFromDatabase($this->db('not a url'));
        BaseUrl::defineFromDatabase($this->db(null));
        BaseUrl::defineFromDatabase($this->db(null, false));

        $this->assertFalse(defined('FS_BASE_URL'));
        $this->assertNull(BaseUrl::source());
    }

    #[RunInSeparateProcess]
    public function testTheDefaultPathReadsTheCachedValueWithoutTheDatabase(): void
    {
        $dir = sys_get_temp_dir() . '/base_url_test_' . bin2hex(random_bytes(6));
        mkdir($dir);
        $stamp = new \FSFramework\Core\Boot\BootStamp($dir . '/boot_', 'test');
        \FSFramework\Core\Boot\BootStamp::setInstance($stamp);

        try {
            // What a previous request cached: no fs_db2 is created on this one.
            $stamp->remember('core_base_url', 3600, static fn (): string => 'https://cached.example/');
            BaseUrl::reset();
            BaseUrl::defineFromDatabase();

            $this->assertSame('https://cached.example', constant('FS_BASE_URL'));

            BaseUrl::forgetCached();
            $this->assertSame([], glob($dir . '/*.json'), 'admin_home drops the cache after saving');
        } finally {
            \FSFramework\Core\Boot\BootStamp::setInstance(null);
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    private function db(?string $value, bool $connects = true): BaseUrlFakeDb
    {
        return new BaseUrlFakeDb($value, $connects);
    }
}

/** fs_db2 that answers the fs_vars lookup without a database. */
final class BaseUrlFakeDb extends \fs_db2
{
    public int $selects = 0;

    public function __construct(private readonly ?string $value, private readonly bool $connects)
    {
    }

    public function connect()
    {
        return $this->connects;
    }

    /** @return list<array<string, string>> */
    public function select($sql, $params = [])
    {
        $this->selects++;

        return $this->value === null ? [] : [['name' => 'base_url', 'varchar' => $this->value]];
    }

    public function var2str($val)
    {
        return "'" . addslashes((string) $val) . "'";
    }
}
