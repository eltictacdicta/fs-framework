<?php

declare(strict_types=1);

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace Tests\Base;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_cache.php';

/**
 * fs_cache::normalize_key() turns legacy free-text keys into PSR-6-valid ones.
 */
final class FsCacheKeyNormalizationTest extends TestCase
{
    private function normalize(string $key): string
    {
        $method = new \ReflectionMethod(\fs_cache::class, 'normalize_key');

        return (string) $method->invoke(null, $key);
    }

    #[Test]
    public function validKeysAreLeftUntouched(): void
    {
        self::assertSame('m_fs_page_all', $this->normalize('m_fs_page_all'));
    }

    #[Test]
    public function reservedCharactersAreReplacedAndSuffixedWithASha256Hash(): void
    {
        $key = 'search:{a}(b)/c\\d@e';

        self::assertSame('search__a__b__c_d_e.' . hash('sha256', $key), $this->normalize($key));
        self::assertDoesNotMatchRegularExpression('/[{}()\/\\\\@:]/', $this->normalize($key));
    }

    #[Test]
    public function keysThatSanitizeAlikeDoNotCollide(): void
    {
        self::assertNotSame($this->normalize('a:b'), $this->normalize('a/b'));
    }
}
