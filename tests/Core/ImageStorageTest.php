<?php

declare(strict_types=1);

namespace Tests\Core;

use FSFramework\Core\ImageStorage;
use PHPUnit\Framework\TestCase;

/**
 * Images folder and public URL come from fs_vars; without them it stays <FS_FOLDER>/imgs served as "imgs".
 */
final class ImageStorageTest extends TestCase
{
    protected function tearDown(): void
    {
        ImageStorage::reset();
    }

    public function testDefaultsKeepTheHistoricLocation(): void
    {
        ImageStorage::reset([]);

        $this->assertSame(FS_FOLDER . '/imgs', ImageStorage::dir());
        $this->assertSame('imgs', ImageStorage::url());
        $this->assertSame(FS_FOLDER . '/imgs/api_auth/a.jpg', ImageStorage::pathFor('imgs/api_auth/a.jpg'));
    }

    public function testRelativeFolderIsAlsoItsUrl(): void
    {
        ImageStorage::reset([ImageStorage::VAR_DIR => 'uploads/fotos']);

        $this->assertSame(FS_FOLDER . '/uploads/fotos', ImageStorage::dir());
        $this->assertSame('uploads/fotos', ImageStorage::url());
    }

    public function testParentFolderOfACoreInASubfolder(): void
    {
        ImageStorage::reset([ImageStorage::VAR_DIR => '../imgs', ImageStorage::VAR_URL => '/imgs']);

        $this->assertSame(FS_FOLDER . '/../imgs', ImageStorage::dir());
        $this->assertSame(FS_FOLDER . '/../imgs/api_auth/a.jpg', ImageStorage::pathFor('/imgs/api_auth/a.jpg'));
        $this->assertFalse(ImageStorage::isInsideCore('../imgs'));
    }

    public function testAbsoluteFolderWithItsOwnUrl(): void
    {
        ImageStorage::reset([ImageStorage::VAR_DIR => '/srv/imagenes', ImageStorage::VAR_URL => 'https://cdn.example/img']);

        $this->assertSame('/srv/imagenes', ImageStorage::dir());
        $this->assertSame('/srv/imagenes/api_auth/a.jpg', ImageStorage::pathFor('https://cdn.example/img/api_auth/a.jpg'));
        $this->assertNull(ImageStorage::pathFor('https://cdn.example/img/../../etc/passwd'));
        $this->assertNull(ImageStorage::pathFor('imgs/api_auth/a.jpg'), 'old URLs fall back to the caller');
    }

    public function testFoldersThatACoreUpdateDeletesAreRejected(): void
    {
        $this->assertNull(ImageStorage::normalizeDir('view/img'));
        $this->assertNull(ImageStorage::normalizeDir('tmp'));
        $this->assertNull(ImageStorage::normalizeDir(FS_FOLDER . '/themes/fotos'));
        $this->assertSame('uploads/view', ImageStorage::normalizeDir('uploads/view'));
        $this->assertSame('/srv/view', ImageStorage::normalizeDir('/srv/view'));
    }

    public function testNormalize(): void
    {
        $this->assertSame('imgs', ImageStorage::normalizeDir(' imgs/ '));
        $this->assertSame('/srv/imagenes', ImageStorage::normalizeDir('/srv/imagenes/'));
        $this->assertSame('../imgs', ImageStorage::normalizeDir('../imgs/'));
        $this->assertSame('../../media/imgs', ImageStorage::normalizeDir('../../media/imgs'));
        $this->assertNull(ImageStorage::normalizeDir('imgs/../../fuera'), '.. only at the start');
        $this->assertNull(ImageStorage::normalizeDir('/srv/../etc'));
        $this->assertNull(ImageStorage::normalizeDir('..'));
        $this->assertNull(ImageStorage::normalizeDir('a//b'));
        $this->assertNull(ImageStorage::normalizeDir("im\ngs"));
        $this->assertNull(ImageStorage::normalizeDir('/'));

        $this->assertSame('https://cdn.example/img', ImageStorage::normalizeUrl('HTTPS://cdn.example/img/'));
        $this->assertSame('/media/imgs', ImageStorage::normalizeUrl('/media/imgs/'));
        $this->assertNull(ImageStorage::normalizeUrl('javascript:alert(1)'));
        $this->assertNull(ImageStorage::normalizeUrl('a/../b'));
        $this->assertNull(ImageStorage::normalizeUrl('https://cdn.example/?x=1'));
        $this->assertNull(ImageStorage::normalizeUrl(''));
    }
}
