<?php

declare(strict_types=1);

namespace Tests\Translation;

use PHPUnit\Framework\TestCase;

/** fs_translation::save() must store the text exactly as typed. */
class FsTranslationSaveTest extends TestCase
{
    public function testTextsThatLookLikeDatesAreStoredLiterally(): void
    {
        $db = new \fs_db2();
        try {
            $connected = $db->connect();
        } catch (\mysqli_sql_exception) {
            $connected = false;
        }
        if (!$connected) {
            $this->markTestSkipped('Database not available');
        }

        $translation = new \fs_translation();
        $translation->source = 'core';
        $translation->domain = 'messages';
        $translation->locale = 'es';
        $translation->translation_key = 'phpunit-' . bin2hex(random_bytes(6));

        try {
            foreach (['31-12-2026', "¿It's 01-02-2026?"] as $text) {
                $translation->content = $text;
                $this->assertTrue($translation->save());
                $this->assertSame($text, \fs_translation::overrides()['core']['es']['messages'][$translation->translation_key]);
            }
        } finally {
            $translation->exists();
            $translation->delete();
        }
    }
}
