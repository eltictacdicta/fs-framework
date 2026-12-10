<?php

declare(strict_types=1);

namespace FSFramework\Core\Plugin;

/**
 * «Revisar y corregir» (system_updater): informe sin cambios de lo que no cuadra
 * tras una actualización.
 *
 * - Esquema: lo que fs_schema::syncPluginTables() cambiaría en el núcleo y en
 *   cada plugin activo (tablas que faltan, columnas o restricciones distintas).
 * - Datos: lo que cada plugin declare en un `Init::revisar()` estático opcional
 *   que devuelve una lista de textos (vacía si todo está bien).
 */
final class PluginIntegrityReviewer
{
    /**
     * @param list<string> $plugins plugins activos
     * @param (\Closure(string): list<array{tabla: string, mensaje: string, sql: string}>)|null $pending sustituye a fs_schema::pendingTableChanges() (tests)
     *
     * @return list<array{origen: string, tipo: string, tabla: string, mensaje: string, sql: string}>
     */
    public static function review(array $plugins, string $root, ?\Closure $pending = null): array
    {
        $pending ??= static function (string $dir): array {
            require_once FS_FOLDER . '/base/fs_schema.php';

            return \fs_schema::pendingTableChanges($dir);
        };

        $items = [];
        foreach (['núcleo' => $root . '/model/table'] + self::tableDirs($plugins, $root) as $origen => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach ($pending($dir) as $p) {
                $items[] = ['origen' => (string) $origen, 'tipo' => 'esquema'] + $p;
            }
        }

        foreach ($plugins as $name) {
            $init = '\\FSFramework\\Plugins\\' . $name . '\\Init';
            try {
                if (!class_exists($init) || !is_callable([$init, 'revisar'])) {
                    continue;
                }
                foreach ($init::revisar() as $mensaje) {
                    $items[] = ['origen' => $name, 'tipo' => 'datos', 'tabla' => '', 'mensaje' => (string) $mensaje, 'sql' => ''];
                }
            } catch (\Throwable $e) {
                $items[] = ['origen' => $name, 'tipo' => 'datos', 'tabla' => '', 'mensaje' => 'No se pudo revisar: ' . $e->getMessage(), 'sql' => ''];
            }
        }

        return $items;
    }

    /**
     * @param list<string> $plugins
     *
     * @return array<string, string>
     */
    private static function tableDirs(array $plugins, string $root): array
    {
        $dirs = [];
        foreach ($plugins as $name) {
            $dirs[$name] = $root . '/plugins/' . $name . '/model/table';
        }

        return $dirs;
    }
}
