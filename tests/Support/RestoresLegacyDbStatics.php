<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Para tests que instalan un motor falso en el estático fs_db2::$engine (y ajustan
 * los estáticos de fs_model): guarda el estado antes de tocarlo y lo restaura en
 * tearDown. Sin esto, los tests posteriores del mismo proceso heredan el falso y
 * fallan según el orden de ejecución.
 *
 * Uso: llamar a snapshotLegacyDbStatics() antes de instalar el falso y a
 * restoreLegacyDbStatics() en tearDown().
 */
trait RestoresLegacyDbStatics
{
    private const LEGACY_DB_STATICS = [
        ['fs_db2', 'engine'],
        ['fs_db2', 'table_list'],
        ['fs_model', 'checked_tables'],
        ['fs_model', 'base_dir'],
        ['fs_model', 'core_log'],
    ];

    /** @var array<string, mixed>|null */
    private ?array $legacyDbStaticsBefore = null;

    /** Idempotente dentro de un test: solo guarda la primera vez. */
    protected function snapshotLegacyDbStatics(): void
    {
        if ($this->legacyDbStaticsBefore !== null) {
            return;
        }

        $this->legacyDbStaticsBefore = [];
        foreach (self::LEGACY_DB_STATICS as [$class, $prop]) {
            if (class_exists($class)) {
                $this->legacyDbStaticsBefore[$class . '::' . $prop] = (new \ReflectionProperty($class, $prop))->getValue();
            }
        }
    }

    protected function restoreLegacyDbStatics(): void
    {
        foreach ($this->legacyDbStaticsBefore ?? [] as $key => $value) {
            [$class, $prop] = explode('::', $key);
            (new \ReflectionProperty($class, $prop))->setValue(null, $value);
        }
        $this->legacyDbStaticsBefore = null;
    }
}
