<?php

declare(strict_types=1);

/**
 * This file is part of FSFramework
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace Tests\Core;

use FSFramework\Core\Boot\BootStamp;
use PHPUnit\Framework\TestCase;

final class BootStampTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/boot_stamp_test_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        BootStamp::setInstance(null);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testAStepRunsOnceThenOnlyAgainWithAnotherFingerprintOrAfterTheTtl(): void
    {
        $calls = 0;
        $step = static function () use (&$calls): void {
            $calls++;
        };

        self::assertTrue($this->stamp()->run('step', 'v1', $step, 3600, 1000));
        self::assertFalse($this->stamp()->run('step', 'v1', $step, 3600, 1001), 'stamped: a new request skips it');
        self::assertTrue($this->stamp()->run('step', 'v2', $step, 3600, 1002), 'new fingerprint');
        self::assertFalse($this->stamp()->run('step', 'v2', $step, 3600, 1002 + 3599));
        self::assertTrue($this->stamp()->run('step', 'v2', $step, 3600, 1002 + 3600), 'TTL elapsed');
        self::assertSame(3, $calls);
    }

    public function testWithinOneRequestAStepIsHandledOnce(): void
    {
        $stamp = $this->stamp();
        $calls = 0;
        $step = static function () use (&$calls): void {
            $calls++;
        };

        self::assertTrue($stamp->run('step', 'v1', $step));
        $stamp->forget('step');
        self::assertTrue($stamp->run('step', 'v1', $step), 'forget() drops the stamp and the request memo');

        self::assertFalse($stamp->run('step', 'v1', $step));
        self::assertSame(2, $calls);
    }

    public function testAFailingStepLeavesNoStampSoTheNextRequestRetries(): void
    {
        try {
            $this->stamp()->run('step', 'v1', static function (): void {
                throw new \RuntimeException('boom');
            });
            self::fail('The exception must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertFalse($this->stamp()->isFresh('step', 'v1'));
        self::assertSame([], glob($this->dir . '/*.json'));
    }

    public function testStampsAreScopedByDatabase(): void
    {
        $this->stamp('db_a')->mark('step', 'v1');

        self::assertTrue($this->stamp('db_a')->isFresh('step', 'v1'));
        self::assertFalse($this->stamp('db_b')->isFresh('step', 'v1'));
    }

    public function testAZeroTtlNeverExpires(): void
    {
        $this->stamp()->mark('step', 'v1', 0);

        self::assertTrue($this->stamp()->isFresh('step', 'v1', 0, PHP_INT_MAX));
    }

    public function testRememberCachesTheValueIncludingNullUntilTheTtl(): void
    {
        $reads = 0;
        $read = static function () use (&$reads): ?string {
            $reads++;

            return $reads === 1 ? null : 'https://b.example';
        };

        self::assertNull($this->stamp()->remember('url', 60, $read, 100));
        self::assertNull($this->stamp()->remember('url', 60, $read, 159), 'a cached null is a hit');
        self::assertSame('https://b.example', $this->stamp()->remember('url', 60, $read, 160));
        self::assertSame(2, $reads);
    }

    public function testAValueComputedBeforeAnInvalidationIsNotPublished(): void
    {
        $stamp = $this->stamp();
        $other = $this->stamp(); // another request, same files

        // While this request reads the old value, another one saves a new one and forgets the cache.
        $old = $stamp->remember('url', 3600, static function () use ($other): string {
            $other->forget('url');

            return 'https://old.example';
        }, 100);
        self::assertSame('https://old.example', $old, 'the caller still gets what it read');

        self::assertSame(
            'https://new.example',
            $other->remember('url', 3600, static fn (): string => 'https://new.example', 101),
            'the stale value was not cached'
        );
    }

    public function testAStepThatRacedWithInvalidateAllLeavesNoStamp(): void
    {
        $runs = 0;
        $stamp = $this->stamp();
        $step = function () use (&$runs, $stamp): void {
            $runs++;
            if ($runs === 1) {
                $stamp->forget('other'); // any invalidation bumps the generation
            }
        };

        self::assertTrue($stamp->run('step', 'v1', $step, 3600, 100));
        $stamp->resetRequestState();
        self::assertTrue($stamp->run('step', 'v1', $step, 3600, 101), 'not stamped: it runs again');
        $stamp->resetRequestState();
        self::assertFalse($stamp->run('step', 'v1', $step, 3600, 102));
        self::assertSame(2, $runs);
    }

    public function testACorruptStampIsAMiss(): void
    {
        $this->stamp()->mark('step', 'v1');
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            file_put_contents($file, '{not json');
        }

        self::assertFalse($this->stamp()->isFresh('step', 'v1'));
    }

    public function testTheLotteryHonoursItsBounds(): void
    {
        self::assertTrue(BootStamp::lottery(1, 1));
        self::assertTrue(BootStamp::lottery(5, 5));
        self::assertFalse(BootStamp::lottery(0, 100));
    }

    public function testTheDatabaseScopeIsAShortStableHash(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', BootStamp::databaseScope());
        self::assertSame(BootStamp::databaseScope(), BootStamp::databaseScope());
    }

    private function stamp(string $scope = 'test'): BootStamp
    {
        return new BootStamp($this->dir . '/boot_', $scope);
    }
}
