<?php
declare(strict_types=1);

namespace Tests\Base;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once dirname(__DIR__, 2) . '/base/fs_plugin_downloader.php';

/**
 * fetchJson() may carry a token: like download(), it never talks plain HTTP.
 */
final class FsPluginDownloaderHttpsTest extends TestCase
{
    private \ReflectionProperty $client;

    protected function setUp(): void
    {
        $this->client = new \ReflectionProperty(\fs_plugin_downloader::class, 'httpClient');
    }

    protected function tearDown(): void
    {
        $this->client->setValue(null, null);
    }

    #[Test]
    public function fetchJsonOnlySendsHttpsRequests(): void
    {
        $http = new MockHttpClient(static fn(): MockResponse => new MockResponse('{"ok":true}'));
        $this->client->setValue(null, $http);

        $this->assertNull(\fs_plugin_downloader::fetchJson('http://example.test/a.json', 'token'));
        $this->assertSame(0, $http->getRequestsCount());
        $this->assertSame(['ok' => true], \fs_plugin_downloader::fetchJson('https://example.test/a.json'));
    }
}
