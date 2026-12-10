<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Cada test es una petición nueva: antes de cada uno se olvidan los estáticos
 * que en producción duran una petición (cachés de modelos, log del controlador).
 * Si no, un test hereda el idioma por defecto o los precios que leyó otro con su
 * base de datos falsa, o el controlador «principal» de otro, y falla según el
 * orden de ejecución.
 */
final class RequestStaticsResetExtension implements Extension
{
    /** clase => método estático que olvida su caché de petición */
    private const RESETS = [
        'FSFramework\\model\\catalogo_idioma' => 'olvidar_default',
        'FSFramework\\model\\catalogo_opcional_precio' => 'olvidar_precargados',
    ];

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class implements PreparationStartedSubscriber {
            public function notify(PreparationStarted $event): void
            {
                RequestStaticsResetExtension::reset();
            }
        });
    }

    /** Estáticos de petición sin método propio para olvidarlos: clase => propiedades a null */
    private const NULLED = [
        // El primer controlador que crea el log se queda como «principal»: en un test
        // posterior, sus new_message() dejarían de registrarse.
        'fs_core_log' => ['data_log', 'controller_name'],
    ];

    public static function reset(): void
    {
        foreach (self::NULLED as $class => $props) {
            if (class_exists($class, false)) {
                foreach ($props as $prop) {
                    (new \ReflectionProperty($class, $prop))->setValue(null, null);
                }
            }
        }
        foreach (self::RESETS as $class => $method) {
            // Sin autoload: si el test no cargó la clase, no hay nada que olvidar.
            if (class_exists($class, false) && method_exists($class, $method)) {
                $class::$method();
            }
        }
    }
}
