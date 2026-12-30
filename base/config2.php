<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 * Copyright (C) 2013-2020 Carlos Garcia Gomez <neorazorx@gmail.com> (lead developer of Facturascript)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 * 
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */
if (!defined('FS_PLUGINS_DIR')) {
    define('FS_PLUGINS_DIR', FS_FOLDER . '/plugins/');
}

foreach (['FS_TMP_NAME', 'FS_MYDOCS'] as $name) {
    if (!defined($name)) {
        define($name, '');
    }
}

// FS_PATH debe ser calculado automáticamente si no está definido
// Esto permite que la aplicación funcione correctamente en subdirectorios
// y con proxies como ngrok
if (!defined('FS_PATH')) {
    $fs_path_calculated = '';
    if (!empty($_SERVER['SCRIPT_NAME'])) {
        $script_dir = dirname($_SERVER['SCRIPT_NAME']);
        // Asegurar que termine con / si no está en la raíz
        if ($script_dir !== '/' && $script_dir !== '\\' && $script_dir !== '.') {
            $fs_path_calculated = rtrim($script_dir, '/') . '/';
        }
    }
    define('FS_PATH', $fs_path_calculated);
}

if (FS_TMP_NAME != '' && !file_exists(FS_FOLDER . '/tmp/' . FS_TMP_NAME)) {
    if (!file_exists(FS_FOLDER . '/tmp') && mkdir(FS_FOLDER . '/tmp')) {
        file_put_contents(FS_FOLDER . '/tmp/index.php', "<?php\necho 'ACCESO DENEGADO';");
    }

    mkdir(FS_FOLDER . '/tmp/' . FS_TMP_NAME);
}

if (!defined('FS_COMMUNITY_URL')) {
    define('FS_COMMUNITY_URL', 'https://github.com/eltictacdicta/fs-framework/comm3');
}

$GLOBALS['config2'] = array(
    'zona_horaria' => 'Europe/Madrid',
    'nf0' => 2,
    'nf0_art' => 2,
    'nf1' => ',',
    'nf2' => ' ',
    'pos_divisa' => 'right',
    'factura' => 'factura',
    'facturas' => 'facturas',
    'factura_simplificada' => 'factura simplificada',
    'factura_rectificativa' => 'factura rectificativa',
    'albaran' => 'albarán',
    'albaranes' => 'albaranes',
    'pedido' => 'pedido',
    'pedidos' => 'pedidos',
    'presupuesto' => 'presupuesto',
    'presupuestos' => 'presupuestos',
    'provincia' => 'provincia',
    'apartado' => 'apartado',
    'cifnif' => 'CIF/NIF',
    'iva' => 'IVA',
    'irpf' => 'IRPF',
    'numero2' => 'número 2',
    'serie' => 'serie',
    'series' => 'series',
    'cost_is_average' => 1,
    'precio_compra' => 'coste',
    'homepage' => 'admin_home',
    'check_db_types' => 0,
    'stock_negativo' => 1,
    'ventas_sin_stock' => 1,
    'ip_whitelist' => '*',
    'libros_contables' => 1,
    'foreign_keys' => 1,
    'new_codigo' => 'new',
    'db_integer' => 'INTEGER',
    'disable_remote_plugin_catalog' => 0
);

if (file_exists(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'config2.ini')) {
    $ini_data = parse_ini_file(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'config2.ini');
    foreach ($ini_data as $i => $value) {
        $GLOBALS['config2'][$i] = $value;
    }
}

foreach ($GLOBALS['config2'] as $i => $value) {
    if ($i == 'zona_horaria') {
        date_default_timezone_set($value);
    } else {
        define('FS_' . strtoupper($i), $value);
    }
}

// 0755, not 0750: when the web server and PHP run as different users (HestiaCP, suexec, php-fpm
// pools) the web server must traverse plugins/ to serve plugin assets and the system_updater
// endpoints. 0750 made nginx fail with open() EACCES. Installs created with 0750 are healed here.
if (!file_exists('plugins')) {
    mkdir('plugins', 0755, true);
    chmod('plugins', 0755);
} else {
    $pluginsPerms = fileperms('plugins') & 07777;
    // Only adds o+rx: keeps group-write/setgid an operator may rely on for deployments.
    if (($pluginsPerms & 0005) !== 0005 && !chmod('plugins', $pluginsPerms | 0005)) {
        error_log('[FSFramework] plugins/ is not readable by the web server and chmod failed: run `chmod o+rx ' . FS_FOLDER . '/plugins`');
    }
}

/// Cargamos la lista de plugins activos
$GLOBALS['plugins'] = [];
if (file_exists(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'enabled_plugins.list')) {
    $list_raw = file_get_contents(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'enabled_plugins.list');
    $list = explode(',', $list_raw);
    if (!empty($list)) {
        foreach ($list as $f) {
            $f = trim($f);
            // El nombre acaba en require_once: nada vacío, oculto ni con rutas ('..', '/').
            if ($f === '' || $f[0] === '.' || strpbrk($f, '/\\') !== false) {
                continue;
            }
            if (file_exists('plugins/' . $f)) {
                $GLOBALS['plugins'][] = $f;
            }
        }
    }
}

/**
 * SISTEMA DE TEMAS: Auto-activación del tema por defecto
 * 
 * Si no hay plugins activados y existe el tema por defecto (AdminLTE),
 * lo activamos automáticamente. Esto garantiza que las nuevas instalaciones
 * tengan una interfaz moderna sin necesidad de configuración manual.
 * 
 * El tema puede ser configurado mediante la constante FS_DEFAULT_THEME en config.php
 */
if (empty($GLOBALS['plugins'])) {
    $default_theme = defined('FS_DEFAULT_THEME') ? FS_DEFAULT_THEME : 'AdminLTE';

    if (file_exists(FS_PLUGINS_DIR . $default_theme)) {
        $GLOBALS['plugins'][] = $default_theme;

        /// Guardamos el tema por defecto en la lista de plugins activos
        if (FS_TMP_NAME != '' && !file_exists(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'enabled_plugins.list')) {
            file_put_contents(
                FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'enabled_plugins.list',
                $default_theme
            );
        }
    }
}

/// cargamos las funciones de los plugins
foreach ($GLOBALS['plugins'] as $plug) {
    if (file_exists(FS_PLUGINS_DIR . $plug . '/functions.php')) {
        require_once FS_PLUGINS_DIR . $plug . '/functions.php';
    }
}