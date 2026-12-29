<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2013-2022 Carlos Garcia Gomez <neorazorx@gmail.com>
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
error_reporting(E_ALL);
date_default_timezone_set('Europe/Madrid');
define('FS_COMMUNITY_URL', 'https://github.com/eltictacdicta/fs-framework');

require_once __DIR__ . '/base/install_security.php';
require_once __DIR__ . '/base/fs_pg_conninfo.php';
require_once __DIR__ . '/vendor/autoload.php';

$errors = [];
$errors2 = [];
$db_type = 'MYSQL';
$db_host = 'localhost';
$db_port = '3306';
$db_name = 'fsframework';
$db_user = '';
$admin_nick = '';
$admin_password = '';

function fs_install_validate_admin_fields(array &$errors, array &$errors2): bool
{
    $nick = fs_install_normalize_admin_nick(filter_input(INPUT_POST, 'admin_nick'));
    $password = fs_install_normalize_admin_password(filter_input(INPUT_POST, 'admin_password'));

    if ($nick === '') {
        $errors[] = 'admin_user';
        $errors2[] = 'El usuario administrador es obligatorio.';

        return false;
    }

    if (!fs_install_is_valid_admin_nick($nick)) {
        $errors[] = 'admin_user';
        $errors2[] = 'El usuario administrador «' . $nick . '» no es válido: debe tener entre 3 y 12 caracteres, '
            . 'sin espacios ni @ (solo letras sin acentos, números, punto, +, - y _).';

        return false;
    }

    if ($password === '') {
        $errors[] = 'admin_user';
        $errors2[] = 'La contraseña del administrador es obligatoria.';

        return false;
    }

    if (!fs_install_is_valid_admin_password($password)) {
        $errors[] = 'admin_user';
        $errors2[] = 'La contraseña del administrador debe tener entre 12 y 32 caracteres.';

        return false;
    }

    return true;
}

function guarda_config(&$errors, $nombre_archivo = 'config.php')
{
    $archivo = fopen(__DIR__ . '/' . $nombre_archivo, "w");
    if ($archivo) {
        // Contiene credenciales y FS_SECRET_KEY: se restringe antes de escribirlos.
        // Hay sistemas de archivos sin permisos Unix: se avisa en el log y se continúa.
        if (!@chmod(__DIR__ . '/' . $nombre_archivo, 0640)) {
            error_log('install.php: no se pudieron restringir los permisos de ' . $nombre_archivo . '; aplica 0640 a mano.');
        }
        fwrite($archivo, "<?php\n");
        fwrite($archivo, "/**\n");
        fwrite($archivo, " * Configuración de FSFramework\n");
        fwrite($archivo, " * Generado automáticamente el " . date('Y-m-d H:i:s') . "\n");
        fwrite($archivo, " */\n\n");

        // Configuración de base de datos
        fwrite($archivo, "// Configuración de base de datos\n");
        $fields = ['DB_TYPE', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'CACHE_HOST', 'CACHE_PORT', 'CACHE_PREFIX'];
        foreach ($fields as $name) {
            $value = filter_input(INPUT_POST, strtolower($name)) ?? '';
            $exportedValue = var_export($value, true);
            fwrite($archivo, "define('FS_" . $name . "', " . $exportedValue . ");\n");
        }


        if (filter_input(INPUT_POST, 'db_type') == 'MYSQL' && filter_input(INPUT_POST, 'mysql_socket') != '') {
            $socketValue = var_export(filter_input(INPUT_POST, 'mysql_socket') ?? '', true);
            fwrite($archivo, "ini_set('mysqli.default_socket', " . $socketValue . ");\n");
        }

        fwrite($archivo, "\n// Configuración general\n");
        $tmpName = random_string(20) . '/';
        fwrite($archivo, "define('FS_TMP_NAME', '" . $tmpName . "');\n");
        fwrite($archivo, "define('FS_COOKIES_EXPIRE', 604800);\n");
        fwrite($archivo, "define('FS_SESSION_IDLE_TIMEOUT', 7200);\n");
        fwrite($archivo, "define('FS_SESSION_ABSOLUTE_TIMEOUT', 28800);\n");
        fwrite($archivo, "define('FS_ITEM_LIMIT', 50);\n");
        fwrite($archivo, "define('FS_SECRET_KEY', '" . random_secret_key() . "');\n");

        // Sistema de temas: Definir tema por defecto
        fwrite($archivo, "\n// Sistema de temas\n");
        fwrite($archivo, "// El tema por defecto se activa automáticamente en config2.php\n");
        fwrite($archivo, "// Si el tema no existe, el sistema usará las vistas del core\n");

        global $default_theme, $theme_available;
        if ($theme_available) {
            fwrite($archivo, "define('FS_DEFAULT_THEME', '" . $default_theme . "');\n");
        } else {
            fwrite($archivo, "// define('FS_DEFAULT_THEME', 'AdminLTE'); // Tema no encontrado, usando vistas del core\n");
        }

        $fieldsFalse = ['DB_HISTORY', 'DEMO', 'DISABLE_MOD_PLUGINS', 'DISABLE_ADD_PLUGINS', 'DISABLE_RM_PLUGINS'];
        foreach ($fieldsFalse as $name) {
            fwrite($archivo, "define('FS_" . $name . "', FALSE);\n");
        }

        if (filter_input(INPUT_POST, 'proxy_type')) {
            $proxyType = var_export(filter_input(INPUT_POST, 'proxy_type') ?? '', true);
            $proxyHost = var_export(filter_input(INPUT_POST, 'proxy_host') ?? '', true);
            $proxyPort = var_export(filter_input(INPUT_POST, 'proxy_port') ?? '', true);
            fwrite($archivo, "define('FS_PROXY_TYPE', " . $proxyType . ");\n");
            fwrite($archivo, "define('FS_PROXY_HOST', " . $proxyHost . ");\n");
            fwrite($archivo, "define('FS_PROXY_PORT', " . $proxyPort . ");\n");
        }

        $adminNick = fs_install_normalize_admin_nick(filter_input(INPUT_POST, 'admin_nick'));
        $adminPassword = fs_install_normalize_admin_password(filter_input(INPUT_POST, 'admin_password'));
        $adminHash = password_hash(
            $adminPassword,
            PASSWORD_ARGON2ID,
            ['memory_cost' => 65536, 'time_cost' => 4]
        );
        if ($adminHash === false) {
            fclose($archivo);
            @unlink(__DIR__ . '/' . $nombre_archivo);
            $errors[] = 'admin_user';
            global $errors2;
            $errors2[] = 'No se pudo generar el hash de la contraseña del administrador.';

            return;
        }

        fwrite($archivo, "\n// Administrador inicial\n");
        fwrite($archivo, "define('FS_INSTALL_ADMIN_NICK', " . var_export($adminNick, true) . ");\n");
        fwrite($archivo, "define('FS_INSTALL_ADMIN_PASSWORD_HASH', " . var_export($adminHash, true) . ");\n");

        fclose($archivo);

        header('Location: index.php?page=login');
        exit();
    }

    $errors[] = "permisos";
}

// Verificar que el tema por defecto existe
$default_theme = 'AdminLTE';
$theme_available = file_exists(__DIR__ . '/themes/' . $default_theme);

function test_mysql(&$errors, &$errors2)
{
    if (!class_exists('mysqli')) {
        $errors[] = "db_mysql";
        $errors2[] = 'No tienes instalada la extensión de PHP para MySQL.';
        return;
    }

    if (filter_input(INPUT_POST, 'mysql_socket') != '') {
        ini_set('mysqli.default_socket', filter_input(INPUT_POST, 'mysql_socket'));
    }

    $db_name = filter_input(INPUT_POST, 'db_name', FILTER_SANITIZE_SPECIAL_CHARS);

    if (!fs_install_is_valid_database_name($db_name)) {
        $errors[] = "db_mysql";
        $errors2[] = "Nombre de base de datos inválido. Solo se permiten letras, números y guiones bajos.";
        return;
    }

    $host = filter_input(INPUT_POST, 'db_host');
    $port = intval(filter_input(INPUT_POST, 'db_port'));
    $user = filter_input(INPUT_POST, 'db_user');
    $pass = filter_input(INPUT_POST, 'db_pass');
    $socket = filter_input(INPUT_POST, 'mysql_socket') ?: null;

    try {
        $link = @new mysqli($host, $user, $pass, '', $port, $socket);

        if ($link->connect_error) {
            throw new RuntimeException('Conexión fallida: ' . $link->connect_error);
        }

        $link->set_charset('utf8mb4');

        $result = $link->query("SHOW DATABASES");
        $databases = [];
        if ($result) {
            while ($row = $result->fetch_row()) {
                $databases[] = $row[0];
            }
        }

        if (!in_array($db_name, $databases, true)) {
            $escapedName = $link->real_escape_string($db_name);
            if (!$link->query("CREATE DATABASE `" . $escapedName . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
                throw new RuntimeException('Error al crear la base de datos: ' . $link->error);
            }
        }

        if (!$link->select_db($db_name)) {
            throw new RuntimeException('No se puede seleccionar la base de datos: ' . $db_name);
        }

        $link->close();
        guarda_config($errors);
    } catch (RuntimeException $e) {
        $errors[] = "db_mysql";
        error_log('Installer MySQL error: ' . $e->getMessage());
        $errors2[] = 'Los datos de conexión a la base de datos son incorrectos. Verifica host, puerto, usuario y contraseña.';
        $errors2[] = "Por favor, crea manualmente la base de datos '" . $db_name . "' o proporciona un usuario con privilegios para crear bases de datos.";
        $errors2[] = "Comando SQL: CREATE DATABASE `" . $db_name . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
    }
}

function test_postgresql(&$errors, &$errors2)
{
    if (!function_exists('pg_connect')) {
        $errors[] = "db_postgresql";
        $errors2[] = 'No tienes instalada la extensión de PHP para PostgreSQL.';
        return;
    }

    $db_name = filter_input(INPUT_POST, 'db_name', FILTER_SANITIZE_SPECIAL_CHARS);

    if (!fs_install_is_valid_database_name($db_name)) {
        $errors[] = "db_postgresql";
        $errors2[] = "Nombre de base de datos inválido. Solo se permiten letras, números y guiones bajos.";
        return;
    }

    // Raw values: they are what guarda_config() writes, so test exactly those (no HTML sanitizing).
    $server = [
        'host' => filter_input(INPUT_POST, 'db_host'),
        'port' => intval(filter_input(INPUT_POST, 'db_port')) ?: null, // empty → libpq default 5432
        'user' => filter_input(INPUT_POST, 'db_user'),
        'password' => filter_input(INPUT_POST, 'db_pass'),
    ];

    try {
        // Conectar al servidor (sin especificar base de datos)
        $connStr = fs_pg_conninfo($server + ['dbname' => 'postgres']);

        $conn = @pg_connect($connStr, PGSQL_CONNECT_FORCE_NEW);
        if (!$conn) {
            throw new RuntimeException('No se puede conectar al servidor PostgreSQL.');
        }

        // Verificar si la base de datos existe
        $result = pg_query_params($conn, 'SELECT 1 FROM pg_database WHERE datname = $1', [$db_name]);
        if ($result && pg_num_rows($result) === 0) {
            // Crear la base de datos (no se pueden usar prepared statements para CREATE DATABASE)
            $escapedName = pg_escape_identifier($conn, $db_name);
            if (!pg_query($conn, 'CREATE DATABASE ' . $escapedName)) { // NOSONAR: CREATE DATABASE takes no parameters; identifier escaped with pg_escape_identifier
                throw new RuntimeException('Error al crear la base de datos: ' . pg_last_error($conn));
            }
        }
        pg_close($conn);

        // Verificar que podemos conectar a la base de datos específica
        $connStr = fs_pg_conninfo($server + ['dbname' => $db_name]);
        $dbConn = @pg_connect($connStr, PGSQL_CONNECT_FORCE_NEW);
        if (!$dbConn) {
            throw new RuntimeException('No se puede conectar a la base de datos creada.');
        }
        pg_query($dbConn, 'SELECT 1');
        pg_close($dbConn);

        guarda_config($errors);
    } catch (RuntimeException $e) {
        $errors[] = "db_postgresql";
        error_log('Installer PostgreSQL error: ' . $e->getMessage());
        $errors2[] = 'Error al crear o conectar a la base de datos.';
    }
}

function random_string($length = 20)
{
    return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length);
}

function random_secret_key(int $length = 64): string
{
    return bin2hex(random_bytes(intdiv($length, 2)));
}
/**
 * Security: Block installer if already configured
 */
if (file_exists('config.php')) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><title>Instalador bloqueado</title></head><body>';
    echo '<h1>Instalador no disponible</h1>';
    echo '<p>La aplicacion ya esta configurada. El instalador ha sido deshabilitado por seguridad.</p>';
    echo '<p>Si necesita reinstalar, elimine el archivo <code>config.php</code> manualmente.</p>';
    echo '<p><a href="index.php">Ir a la aplicacion</a></p>';
    echo '</body></html>';
    exit(0);
}

/**
 * Buscamos errores
 */
$csrfToken = fs_install_get_csrf_token();

if (version_compare(PHP_VERSION, '8.2', '<')) {
    $errors[] = 'php';
} else if (floatval('3,1') >= floatval('3.1')) {
    $errors[] = "floatval";
    $errors2[] = 'El separador de decimales de esta versión de PHP no es el punto,'
        . ' como sucede en las instalaciones estándar. Debes corregirlo.';
} else if (!function_exists('mb_substr')) {
    $errors[] = "mb_substr";
} else if (!extension_loaded('simplexml')) {
    $errors[] = "simplexml";
    $errors2[] = 'No se encuentra la extensión simplexml en tu instalación de PHP.'
        . ' Debes instalarla o activarla.';
    $errors2[] = 'Linux: instala el paquete php-xml y reinicia el Apache.';
} else if (!extension_loaded('openssl')) {
    $errors[] = "openssl";
} else if (!extension_loaded('zip')) {
    $errors[] = "ziparchive";
} else if (!is_writable(__DIR__)) {
    $errors[] = "permisos";
} else if (filter_input(INPUT_POST, 'db_type')) {
    if (!fs_install_validate_csrf_token(filter_input(INPUT_POST, '_csrf_token'))) {
        $errors[] = 'csrf';
        $errors2[] = 'Token de seguridad inválido. Recarga la página y vuelve a intentarlo.';
    } else if (filter_input(INPUT_POST, 'db_type') == 'MYSQL') {
        if (fs_install_validate_admin_fields($errors, $errors2)) {
            test_mysql($errors, $errors2);
        }
    } else if (filter_input(INPUT_POST, 'db_type') == 'POSTGRESQL') {
        if (fs_install_validate_admin_fields($errors, $errors2)) {
            test_postgresql($errors, $errors2);
        }
    }

    $db_type = filter_input(INPUT_POST, 'db_type');
    $db_host = filter_input(INPUT_POST, 'db_host');
    $db_port = filter_input(INPUT_POST, 'db_port');
    $db_name = filter_input(INPUT_POST, 'db_name');
    $db_user = filter_input(INPUT_POST, 'db_user');
    $admin_nick = fs_install_normalize_admin_nick(filter_input(INPUT_POST, 'admin_nick'));
    $admin_password = fs_install_normalize_admin_password(filter_input(INPUT_POST, 'admin_password'));
}

$system_info = 'facturascripts: ' . file_get_contents('VERSION') . "\n";
$system_info .= 'os: ' . php_uname() . "\n";
$system_info .= 'php: ' . phpversion() . "\n";

if (isset($_SERVER['REQUEST_URI'])) {
    $system_info .= 'url: ' . $_SERVER['REQUEST_URI'] . "\n------";
}
foreach ($errors as $e) {
    $system_info .= "\n" . $e;
}

$system_info = str_replace('"', "'", $system_info);
$system_info_attr = htmlspecialchars($system_info, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

?>
<!DOCTYPE html>
<html xmlns="http://www.w3.org/1999/xhtml" lang="es" xml:lang="es">

<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
    <title>FSFramework - Instalador</title>
    <meta name="description"
        content="FSFramework es un framework para el desarrollo de aplicaciones web. Es software libre bajo licencia GNU/LGPL." />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="robots" content="noindex" />
    <link rel="shortcut icon" href="view/img/favicon.ico" />
    <!-- Bootstrap y estilos core -->
    <link rel="stylesheet" href="view/css/bootstrap.min.css" />
    <link rel="stylesheet" href="view/css/font-awesome.min.css" />
    <?php
    // Cargar estilos de AdminLTE si está disponible (tema por defecto)
    $nl = "\n        ";
    if (file_exists('themes/AdminLTE/css/AdminLTE.min.css')) {
        echo '<link rel="stylesheet" href="themes/AdminLTE/css/AdminLTE.min.css" />' . $nl;
    }
    if (file_exists('themes/AdminLTE/css/skins/skin-blue.min.css')) {
        echo '<link rel="stylesheet" href="themes/AdminLTE/css/skins/skin-blue.min.css" />' . $nl;
    }
    ?>
    <link rel="stylesheet" href="view/css/custom.css" />
    <?php
    // Estilos adicionales de AdminLTE
    if (file_exists('themes/AdminLTE/css/estilo.css')) {
        echo '<link rel="stylesheet" href="themes/AdminLTE/css/estilo.css" />' . $nl;
    }
    ?>
    <!-- Scripts JavaScript -->
    <script type="text/javascript" src="view/js/jquery.min.js"></script>
    <script type="text/javascript" src="view/js/bootstrap.min.js"></script>
    <?php
    // Scripts de AdminLTE si están disponibles
    if (file_exists('themes/AdminLTE/js/jquery.slimscroll.min.js')) {
        echo '<script type="text/javascript" src="themes/AdminLTE/js/jquery.slimscroll.min.js"></script>' . $nl;
    }
    if (file_exists('themes/AdminLTE/js/adminlte.min.js')) {
        echo '<script type="text/javascript" src="themes/AdminLTE/js/adminlte.min.js"></script>' . $nl;
    }
    ?>
    <script type="text/javascript" src="view/js/base.js"></script>
</head>
<?php if ($theme_available) { ?>
    <!-- Estructura AdminLTE para instalador -->

    <body class="hold-transition skin-blue layout-top-nav">
        <div class="wrapper">
            <header class="main-header">
                <nav class="navbar navbar-static-top">
                    <div class="container">
                        <div class="navbar-header">
                            <a href="index.php" class="navbar-brand">
                                <b>FS</b>Framework <small>Instalador</small>
                            </a>
                        </div>
                        <!-- Menú de navegación deshabilitado - no necesario en instalador
                        <div class="collapse navbar-collapse pull-left" id="navbar-collapse">
                            <ul class="nav navbar-nav">
                                <li class="active"><a href="#"><i class="fa fa-cloud-upload"></i> Instalación</a></li>
                            </ul>
                        </div>
                        -->
                        <!-- Menú de ayuda deshabilitado temporalmente
                        <div class="navbar-custom-menu">
                            <ul class="nav navbar-nav">
                                <li class="dropdown">
                                    <a href="#" class="dropdown-toggle" data-toggle="dropdown">
                                        <i class="fa fa-question-circle"></i>
                                        <span class="hidden-xs">Ayuda</span>
                                    </a>
                                    <ul class="dropdown-menu">
                                        <li>
                                            <a href="<?php echo FS_COMMUNITY_URL; ?>/ayuda" rel="nofollow" target="_blank">
                                                <i class="fa fa-book"></i> Documentación
                                            </a>
                                        </li>
                                        <li>
                                            <a href="<?php echo FS_COMMUNITY_URL; ?>/contacto" rel="nofollow" target="_blank">
                                                <i class="fa fa-shield"></i> Soporte oficial
                                            </a>
                                        </li>
                                        <li class="divider"></li>
                                        <li>
                                            <a href="#" id="b_feedback">
                                                <i class="fa fa-edit"></i> Informar de error...
                                            </a>
                                        </li>
                                    </ul>
                                </li>
                            </ul>
                        </div>
                        -->
                    </div>
                </nav>
            </header>
            <div class="content-wrapper" style="min-height: 100vh; background-color: #ecf0f5;">
                <div class="container" style="padding-top: 20px;">
                <?php } else { ?>
                    <!-- Estructura Bootstrap básica cuando no hay AdminLTE -->

                    <body>
                        <nav class="navbar navbar-default" role="navigation" style="margin: 0px;">
                            <div class="container-fluid">
                                <div class="navbar-header">
                                    <a class="navbar-brand" href="index.php">FSFramework</a>
                                </div>
                                <!-- Menú de ayuda deshabilitado temporalmente
                <div class="collapse navbar-collapse" id="bs-example-navbar-collapse-1">
                    <ul class="nav navbar-nav navbar-right">
                        <li>
                            <a href="#" class="dropdown-toggle" data-toggle="dropdown">
                                <span class="hidden-xs">
                                    <i class="fa fa-question-circle fa-fw" aria-hidden="true"></i> Ayuda
                                </span>
                                <span class="visible-xs">Ayuda</span>
                            </a>
                            <ul class="dropdown-menu">
                                <li>
                                    <a href="<?php echo FS_COMMUNITY_URL; ?>/ayuda" rel="nofollow" target="_blank">
                                        <i class="fa fa-book fa-fw" aria-hidden="true"></i> Documentación
                                    </a>
                                </li>
                                <li>
                                    <a href="<?php echo FS_COMMUNITY_URL; ?>/contacto" rel="nofollow" target="_blank">
                                        <i class="fa fa-shield fa-fw" aria-hidden="true"></i> Soporte oficial
                                    </a>
                                </li>
                                <li class="divider"></li>
                                <li>
                                    <a href="#" id="b_feedback">
                                        <i class="fa fa-edit fa-fw" aria-hidden="true"></i> Informar de error...
                                    </a>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </div>
                -->
                            </div>
                        </nav>
                        <div class="container">
                        <?php } ?>
                        <!-- Modal de feedback deshabilitado temporalmente (enlaces no disponibles)
        <form name="f_feedback" action="<?php echo FS_COMMUNITY_URL; ?>/feedback" method="post" target="_blank" class="form" role="form">
                            <input type="hidden" name="feedback_info" value="<?php echo $system_info_attr; ?>"/>
            <input type="hidden" name="feedback_type" value="error"/>
            <div class="modal" id="modal_feedback">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <div class="modal-header">
                            <button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button>
                            <h4 class="modal-title">
                                <i class="fa fa-edit" aria-hidden="true"></i> Informar de error...
                            </h4>
                            <p class="help-block">
                                Usa este formulario para informarnos de cualquier error o duda que hayas encontrado.
                                Para facilitarnos el trabajo este formulario también nos informa de la versión de
                                FSFramework que usas, versión de php, etc...
                            </p>
                        </div>
                        <div class="modal-body">
                            <div class="form-group">
                                <textarea class="form-control" name="feedback_text" rows="6" placeholder="Detalla tu duda o problema..."></textarea>
                            </div>
                            <div class="form-group">
                                <div class="input-group">
                                    <span class="input-group-addon">
                                        <i class="fa fa-envelope" aria-hidden="true"></i>
                                    </span>
                                    <input type="email" class="form-control" name="feedback_email" placeholder="Introduce tu email"/>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="submit" class="btn btn-sm btn-primary">
                                <i class="fa fa-send" aria-hidden="true"></i>&nbsp; Enviar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
        -->
                        <script type="text/javascript">
                            function change_db_type() {
                                if (document.f_configuracion_inicial.db_type.value == 'POSTGRESQL') {
                                    document.f_configuracion_inicial.db_port.value = '5432';
                                    if (document.f_configuracion_inicial.db_user.value == '') {
                                        document.f_configuracion_inicial.db_user.value = 'postgres';
                                    }
                                    $("#mysql_socket").hide();
                                } else {
                                    document.f_configuracion_inicial.db_port.value = '3306';
                                    $("#mysql_socket").show();
                                }
                            }
                            $(document).ready(function () {
                                $("#f_configuracion_inicial").validate({
                                    rules: {
                                        db_type: { required: false },
                                        db_host: { required: true, minlength: 2 },
                                        db_port: { required: true, minlength: 2 },
                                        db_name: { required: true, minlength: 2 },
                                        db_user: { required: true, minlength: 2 },
                                        db_pass: { required: false },
                                        cache_host: { required: true, minlength: 2 },
                                        cache_port: { required: true, minlength: 2 },
                                        cache_prefix: { required: false, minlength: 2 }
                                    },
                                    messages: {
                                        db_host: {
                                            required: "El campo es obligatorio.",
                                            minlength: $.validator.format("Requiere mínimo {0} carácteres!")
                                        },
                                        db_port: {
                                            required: "El campo es obligatorio.",
                                            minlength: $.validator.format("Requiere mínimo {0} carácteres!")
                                        },
                                        db_name: {
                                            required: "El campo es obligatorio.",
                                            minlength: $.validator.format("Requiere mínimo {0} carácteres!")
                                        },
                                        db_user: {
                                            required: "El campo es obligatorio.",
                                            minlength: $.validator.format("Requiere mínimo {0} carácteres!")
                                        },
                                        cache_host: {
                                            required: "El campo es obligatorio.",
                                            minlength: $.validator.format("Requiere mínimo {0} carácteres!")
                                        },
                                        cache_port: {
                                            required: "El campo es obligatorio.",
                                            minlength: $.validator.format("Requiere mínimo {0} carácteres!")
                                        }
                                    }
                                });
                            });
                        </script>
                        <div class="row">
                            <div class="col-sm-12">
                                <?php if ($theme_available) { ?>
                                    <section class="content-header">
                                        <h1>
                                            <i class="fa fa-cloud-upload" aria-hidden="true"></i>
                                            Instalador de FSFramework
                                            <small><?php echo file_get_contents('VERSION'); ?></small>
                                        </h1>
                                        <ol class="breadcrumb">
                                            <li><a href="#"><i class="fa fa-dashboard"></i> Inicio</a></li>
                                            <li class="active">Instalación</li>
                                        </ol>
                                    </section>
                                <?php } else { ?>
                                    <div class="page-header">
                                        <h1>
                                            <i class="fa fa-cloud-upload" aria-hidden="true"></i>
                                            Bienvenido al instalador de FSFramework
                                            <small><?php echo file_get_contents('VERSION'); ?></small>
                                        </h1>
                                    </div>
                                <?php } ?>
                            </div>
                        </div>
                        <?php
                        // Mostrar información sobre el tema que se instalará
                        if ($theme_available) {
                            echo '<div class="row">' . "\n";
                            echo '    <div class="col-sm-12">' . "\n";
                            echo '        <div class="alert alert-info">' . "\n";
                            echo '            <i class="fa fa-paint-brush" aria-hidden="true"></i> ';
                            echo '            <strong>Tema AdminLTE detectado:</strong> ';
                            echo '            Se instalará automáticamente el tema <strong>' . $default_theme . '</strong> ';
                            echo '            para proporcionar una interfaz moderna y profesional.' . "\n";
                            echo '        </div>' . "\n";
                            echo '    </div>' . "\n";
                            echo '</div>' . "\n";
                        } else {
                            echo '<div class="row">' . "\n";
                            echo '    <div class="col-sm-12">' . "\n";
                            echo '        <div class="alert alert-warning">' . "\n";
                            echo '            <i class="fa fa-exclamation-triangle" aria-hidden="true"></i> ';
                            echo '            <strong>Tema no encontrado:</strong> ';
                            echo '            No se encontró el tema <strong>' . $default_theme . '</strong>. ';
                            echo '            El sistema usará las vistas básicas del core. ';
                            echo '            Puedes instalar el tema más tarde desde el panel de administración.' . "\n";
                            echo '        </div>' . "\n";
                            echo '    </div>' . "\n";
                            echo '</div>' . "\n";
                        }
                        ?>
                        <div class="row">
                            <div class="col-sm-12">
                                <?php
                                foreach ($errors as $err) {
                                    if ($err == 'permisos') {

                                        ?>
                                        <div class="panel panel-danger">
                                            <div class="panel-heading">
                                                Permisos de escritura:
                                            </div>
                                            <div class="panel-body">
                                                <p>
                                                    La carpeta de FSFramework no tiene permisos de escritura.
                                                    Estos permisos son necesarios para el sistema de plantillas,
                                                    instalar plugins, actualizaciones, etc...
                                                </p>
                                                <h3>
                                                    <i class="fa fa-linux" aria-hidden="true"></i> Linux
                                                </h3>
                                                <?php
                                                $web_user = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data') : 'www-data';
                                                $web_dir = escapeshellarg(__DIR__);
                                                ?>
                                                <pre><?php echo htmlspecialchars("sudo chown -R $web_user $web_dir\nsudo chmod -R u+rwX,o-w $web_dir", ENT_QUOTES, 'UTF-8'); ?></pre>
                                                <p class="help-block">
                                                    La carpeta pasa a ser del usuario con el que se ejecuta PHP, el único
                                                    que necesita escribir en ella. No des permisos de escritura a todos los
                                                    usuarios: la carpeta contiene código PHP y credenciales.
                                                </p>
                                                <h3>
                                                    <i class="fa fa-lock" aria-hidden="true"></i> Fedora / CentOS / Red Hat
                                                </h3>
                                                <p class="help-block">
                                                    La configuración por defecto de estas distribuciones, en concreto SELinux,
                                                    bloquea cualquier intento de comprobar si la carpeta tiene permisos de
                                                    escritura.
                                                    Desactiva o modifica la configuración de SELinux para el correcto
                                                    funcionamiento
                                                    de FSFramework.
                                                </p>
                                                <h3>
                                                    <i class="fa fa-globe" aria-hidden="true"></i> Hosting
                                                </h3>
                                                <p class="help-block">
                                                    Intenta dar permisos de escritura desde el cliente <b>FTP</b> o desde el
                                                    <b>cPanel</b>.
                                                </p>
                                            </div>
                                        </div>
                                        <?php
                                    } else if ($err == 'php') {

                                        ?>
                                            <div class="panel panel-danger">
                                                <div class="panel-heading">
                                                    Versión de PHP obsoleta:
                                                </div>
                                                <div class="panel-body">
                                                    <p>
                                                        FSFramework necesita PHP <b>8.2</b> o superior.
                                                        Tú estás usando la versión <b><?php echo phpversion() ?></b>.
                                                    </p>
                                                    <h3>Soluciones:</h3>
                                                    <ul>
                                                        <li>
                                                            <p class="help-block">
                                                                Muchos hostings ofrecen <b>varias versiones de PHP</b>. Ve al panel
                                                                de control
                                                                de tu hosting y selecciona la versión de PHP más alta.
                                                            </p>
                                                        </li>
                                                        <li>
                                                            <p class="help-block">
                                                                Busca un proveedor de hosting más completo, que son la mayoría. Mira
                                                                en nuestra sección de
                                                                <a href="<?php echo FS_COMMUNITY_URL; ?>/descargar" rel="nofollow"
                                                                    target="_blank">Hostings recomendados</a>.
                                                            </p>
                                                        </li>
                                                    </ul>
                                                </div>
                                            </div>
                                        <?php
                                    } else if ($err == 'mb_substr') {

                                        ?>
                                                <div class="panel panel-danger">
                                                    <div class="panel-heading">
                                                        No se encuentra la función mb_substr():
                                                    </div>
                                                    <div class="panel-body">
                                                        <p>
                                                            FSFramework necesita la extensión mbstring para poder trabajar con
                                                            caracteres
                                                            no europeos (chinos, coreanos, japonenes y rusos).
                                                        </p>
                                                        <h3>
                                                            <i class="fa fa-linux" aria-hidden="true"></i> Linux
                                                        </h3>
                                                        <p class="help-block">
                                                            Instala el paquete <b>php-mbstring</b> y reinicia el Apache.
                                                        </p>
                                                        <h3>
                                                            <i class="fa fa-globe" aria-hidden="true"></i> Hosting
                                                        </h3>
                                                        <p class="help-block">
                                                            Algunos proveedores de hosting ofrecen versiones de PHP demasiado
                                                            recortadas.
                                                            Es mejor que busques un proveedor de hosting más completo, que son la
                                                            mayoría.
                                                            Mira en nuestra sección de
                                                            <a href="<?php echo FS_COMMUNITY_URL; ?>/descargar" rel="nofollow"
                                                                target="_blank">Hostings recomendados</a>.
                                                        </p>
                                                    </div>
                                                </div>
                                        <?php
                                    } else if ($err == 'openssl') {

                                        ?>
                                                    <div class="panel panel-danger">
                                                        <div class="panel-heading">
                                                            No se encuentra la extensión OpenSSL:
                                                        </div>
                                                        <div class="panel-body">
                                                            <p>
                                                                FSFramework necesita la extensión OpenSSL para poder descargar plugins,
                                                                actualizaciones y enviar emails.
                                                            </p>
                                                            <h3>
                                                                <i class="fa fa-globe" aria-hidden="true"></i> Hosting
                                                            </h3>
                                                            <p class="help-block">
                                                                Algunos proveedores de hosting ofrecen versiones de PHP demasiado
                                                                recortadas.
                                                                Es mejor que busques un proveedor de hosting más completo, que son la
                                                                mayoría.
                                                                Mira en nuestra sección de
                                                                <a href="<?php echo FS_COMMUNITY_URL; ?>/descargar" rel="nofollow"
                                                                    target="_blank">Hostings recomendados</a>.
                                                            </p>
                                                            <h3>
                                                                <i class="fa fa-windows" aria-hidden="true"></i> Windows
                                                            </h3>
                                                            <p class="help-block">
                                                                Ofrecemos una versión de FSFramework para Windows <b>con todo</b> el
                                                                software necesario
                                                                (como OpenSSL) ya incluido de serie. Puedes encontrala en nuestra sección de
                                                                <a href="<?php echo FS_COMMUNITY_URL; ?>/descargar" rel="nofollow"
                                                                    target="_blank">descargas</a>.
                                                                Si decides utilizar <b>un empaquetado distinto</b>, y este no incluye lo
                                                                necesario, deberás
                                                                buscar ayuda en los foros o el soporte de los creadores de ese empaquetado.
                                                            </p>
                                                            <h3>
                                                                <i class="fa fa-linux" aria-hidden="true"></i> Linux
                                                            </h3>
                                                            <p class="help-block">
                                                                Es muy raro que una instalación propia de PHP en Linux no incluya OpenSSL.
                                                                Intenta instalar el paquete <b>php-openssl</b> con tu gestor de paquetes
                                                                y reinicia el Apache. Para más información consulta la ayuda o los foros
                                                                de la distribución Linux que utilices.
                                                            </p>
                                                            <h3>
                                                                <i class="fa fa-apple" aria-hidden="true"></i> Mac
                                                            </h3>
                                                            <p class="help-block">
                                                                Es raro que un empaquetado Apache+PHP+MySQL para Mac no incluya OpenSSL.
                                                                Nosotros ofrecemos varios empaquetados con todo lo necesario en nuestra
                                                                sección de
                                                                <a href="<?php echo FS_COMMUNITY_URL; ?>/descargar" rel="nofollow"
                                                                    target="_blank">descargas</a>.
                                                            </p>
                                                        </div>
                                                    </div>
                                        <?php
                                    } else if ($err == 'ziparchive') {

                                        ?>
                                                        <div class="panel panel-danger">
                                                            <div class="panel-heading">
                                                                No se encuentra la extensión ZipArchive:
                                                            </div>
                                                            <div class="panel-body">
                                                                <p>
                                                                    FSFramework necesita la extensión ZipArchive para poder
                                                                    descomprimir plugins y actualizaciones.
                                                                </p>
                                                                <h3>
                                                                    <i class="fa fa-linux" aria-hidden="true"></i> Linux
                                                                </h3>
                                                                <p class="help-block">Instala el paquete <b>php-zip</b> y reinicia el Apache.
                                                                </p>
                                                                <h3>
                                                                    <i class="fa fa-globe" aria-hidden="true"></i> Hosting
                                                                </h3>
                                                                <p class="help-block">
                                                                    Algunos proveedores de hosting ofrecen versiones de PHP demasiado
                                                                    recortadas.
                                                                    Es mejor que busques un proveedor de hosting más completo, que son la
                                                                    mayoría.
                                                                    Mira en nuestra sección de
                                                                    <a href="<?php echo FS_COMMUNITY_URL; ?>/descargar" rel="nofollow"
                                                                        target="_blank">Hostings recomendados</a>.
                                                                </p>
                                                            </div>
                                                        </div>
                                        <?php
                                    } else if ($err == 'admin_user') {

                                        ?>
                                                                <div class="panel panel-danger">
                                                                    <div class="panel-heading">
                                                                        Usuario administrador:
                                                                    </div>
                                                                    <div class="panel-body">
                                                                        <ul>
                                                        <?php
                                                        foreach ($errors2 as $err2) {
                                                            echo '<li>' . htmlspecialchars($err2, ENT_QUOTES, 'UTF-8') . '</li>';
                                                        }

                                                        ?>
                                                                        </ul>
                                                                    </div>
                                                                </div>
                                        <?php
                                    } else if ($err == 'db_mysql') {

                                        ?>
                                                            <div class="panel panel-danger">
                                                                <div class="panel-heading">
                                                                    Acceso a base de datos MySQL:
                                                                </div>
                                                                <div class="panel-body">
                                                                    <ul>
                                                        <?php
                                                        foreach ($errors2 as $err2)
                                                            echo "<li>" . htmlspecialchars($err2, ENT_QUOTES, 'UTF-8') . "</li>";

                                                        ?>
                                                                    </ul>
                                                                </div>
                                                            </div>
                                        <?php
                                    } else if ($err == 'db_postgresql') {

                                        ?>
                                                                <div class="panel panel-danger">
                                                                    <div class="panel-heading">
                                                                        Acceso a base de datos PostgreSQL:
                                                                    </div>
                                                                    <div class="panel-body">
                                                                        <ul>
                                                        <?php
                                                        foreach ($errors2 as $err2)
                                                            echo "<li>" . htmlspecialchars($err2, ENT_QUOTES, 'UTF-8') . "</li>";

                                                        ?>
                                                                        </ul>
                                                                    </div>
                                                                </div>
                                        <?php
                                    } else {

                                        ?>
                                                                <div class="panel panel-danger">
                                                                    <div class="panel-heading">
                                                                        Error:
                                                                    </div>
                                                                    <div class="panel-body">
                                                                        <ul>
                                                        <?php
                                                        if (!empty($errors2)) {
                                                            foreach ($errors2 as $err2) {
                                                                echo "<li>" . htmlspecialchars($err2, ENT_QUOTES, 'UTF-8') . "</li>";
                                                            }
                                                        } else {
                                                            echo "<li>Error desconocido.</li>";
                                                        }

                                                        ?>
                                                                        </ul>
                                                                    </div>
                                                                </div>
                                        <?php
                                    }
                                }

                                ?>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-sm-12">
                                <b>Antes de empezar...</b>
                                <p class="help-block">
                                    Recuerda que tienes el <b>menú de ayuda</b> arriba a la derecha. Si encuentras
                                    cualquier problema,
                                    haz clic en <b>informar de error...</b> y describe tu duda, sugerencia o el error
                                    que has encontrado.
                                    No sabemos hacer software perfecto, pero con tu ayuda nos podemos acercar cada vez
                                    más ;-)
                                    <br /><br />
                                    Y recuerda que tienes una sección especialmente dedicada a la <b>instalación</b> en
                                    nuestra
                                    documentación oficial:
                                </p>
                                <a href="<?php echo FS_COMMUNITY_URL; ?>/ayuda" rel="nofollow" target="_blank"
                                    class="btn btn-sm btn-info">
                                    <i class="fa fa-book"></i>&nbsp; Ayuda
                                </a>
                                <?php if ($theme_available) { ?>
                                    <button type="button" class="btn btn-sm btn-default" data-toggle="modal"
                                        data-target="#modal_theme_info">
                                        <i class="fa fa-paint-brush"></i>&nbsp; Info del Tema
                                    </button>
                                <?php } ?>
                                <br />
                                <br />
                            </div>
                        </div>

                        <!-- Modal con información del tema -->
                        <?php if ($theme_available) { ?>
                            <div class="modal fade" id="modal_theme_info" tabindex="-1" role="dialog">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <div class="modal-header">
                                            <button type="button" class="close" data-dismiss="modal">&times;</button>
                                            <h4 class="modal-title">
                                                <i class="fa fa-paint-brush"></i> Sistema de Temas -
                                                <?php echo $default_theme; ?>
                                            </h4>
                                        </div>
                                        <div class="modal-body">
                                            <p>
                                                <strong>FSFramework</strong> incluye un sistema de temas basado en plugins
                                                que permite
                                                personalizar completamente la interfaz de usuario.
                                            </p>
                                            <h5><i class="fa fa-check-circle"></i> Características de AdminLTE</h5>
                                            <ul>
                                                <li>Interfaz moderna y profesional</li>
                                                <li>Menú lateral responsive</li>
                                                <li>Múltiples skins de color</li>
                                                <li>Iconos mejorados con Font Awesome</li>
                                                <li>Optimizado para dispositivos móviles</li>
                                            </ul>
                                            <h5><i class="fa fa-cog"></i> Cómo funciona</h5>
                                            <p class="help-block">
                                                El tema se activa automáticamente después de la instalación mediante el
                                                sistema de plugins.
                                                Las vistas del tema sobrescriben las vistas básicas del sistema,
                                                proporcionando una
                                                experiencia visual mejorada sin modificar el código del core.
                                            </p>
                                            <p class="help-block">
                                                Puedes cambiar de tema en cualquier momento desde el panel de
                                                administración, en la
                                                sección de <strong>Plugins</strong>.
                                            </p>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-sm btn-default"
                                                data-dismiss="modal">Cerrar</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php } ?>
                        <form name="f_configuracion_inicial" id="f_configuracion_inicial" action="install.php"
                            class="form" role="form" method="post">
                            <input type="hidden" name="_csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>" />
                            <div class="row">
                                <div class="col-sm-12">
                                    <ul class="nav nav-tabs" role="tablist">
                                        <li role="presentation" class="active">
                                            <a href="#db" aria-controls="db" role="tab" data-toggle="tab">
                                                <i class="fa fa-database"></i>&nbsp;
                                                Base de datos
                                            </a>
                                        </li>
                                        <li role="presentation">
                                            <a href="#cache" aria-controls="cache" role="tab" data-toggle="tab">
                                                <i class="fa fa-wrench"></i>&nbsp;
                                                Avanzado
                                            </a>
                                        </li>
                                        <li role="presentation">
                                            <a href="#licencia" aria-controls="licencia" role="tab" data-toggle="tab">
                                                <i class="fa fa-file-text-o"></i>&nbsp;
                                                Licencia
                                            </a>
                                        </li>
                                    </ul>
                                    <br />
                                </div>
                            </div>
                            <div class="tab-content">
                                <div role="tabpanel" class="tab-pane active" id="db">
                                    <div class="panel panel-default">
                                        <div class="panel-heading">
                                            <h3 class="panel-title">Administrador</h3>
                                        </div>
                                        <div class="panel-body">
                                            <p class="help-block">
                                                Define el usuario administrador inicial. Usuario: 3-12 caracteres
                                                (letras sin acentos, números, <code>. + - _</code>).
                                                Contraseña: 12-32 caracteres.
                                            </p>
                                            <div class="row">
                                                <div class="col-sm-6">
                                                    <div class="form-group">
                                                        Usuario:
                                                        <div class="input-group">
                                                            <span class="input-group-addon">
                                                                <i class="fa fa-user fa-fw"></i>
                                                            </span>
                                                            <label for="admin_nick" class="sr-only">Usuario</label>
                                                            <input class="form-control" type="text" id="admin_nick" name="admin_nick"
                                                                value="<?php echo htmlspecialchars($admin_nick, ENT_QUOTES, 'UTF-8'); ?>"
                                                                required minlength="3" maxlength="12" pattern="[A-Za-z0-9_+.\-]{3,12}"
                                                                title="3-12 caracteres: letras sin acentos, números, . + - _"
                                                                autocomplete="off" />
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-sm-6">
                                                    <div class="form-group">
                                                        Contraseña:
                                                        <div class="input-group">
                                                            <span class="input-group-addon">
                                                                <i class="fa fa-lock fa-fw"></i>
                                                            </span>
                                                            <label for="admin_password" class="sr-only">Contraseña</label>
                                                            <input class="form-control" type="password" id="admin_password" name="admin_password"
                                                                required minlength="12" maxlength="32" autocomplete="new-password" />
                                                            <span class="input-group-btn">
                                                                <button class="btn btn-default" type="button" title="Mostrar/ocultar"
                                                                    aria-label="Mostrar u ocultar contraseña"
                                                                    onclick="var i=document.getElementById('admin_password');i.type=i.type==='password'?'text':'password';">
                                                                    <i class="fa fa-eye"></i>
                                                                </button>
                                                                <button class="btn btn-default" type="button" onclick="fs_install_generate_password()">
                                                                    <i class="fa fa-key"></i> Generar
                                                                </button>
                                                            </span>
                                                        </div>
                                                        <p class="help-block">Si la generas, cópiala antes de instalar: no se volverá a mostrar.</p>
                                                        <script>
                                                            function fs_install_generate_password() {
                                                                // No ambiguous chars (0/O, 1/l/I); 20 chars from crypto RNG, rejection sampling avoids modulo bias.
                                                                var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!#$%&*+-=?@_';
                                                                var limit = 256 - (256 % chars.length), out = '', buf = new Uint8Array(1);
                                                                while (out.length < 20) {
                                                                    window.crypto.getRandomValues(buf);
                                                                    if (buf[0] < limit) out += chars[buf[0] % chars.length];
                                                                }
                                                                var i = document.getElementById('admin_password');
                                                                i.value = out;
                                                                i.type = 'text';
                                                                i.select();
                                                            }
                                                        </script>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                Tipo de servidor SQL:
                                                <label for="db_type" class="sr-only">Tipo de servidor SQL</label>
                                                <select id="db_type" name="db_type" class="form-control" onchange="change_db_type()">
                                                    <option value="MYSQL" <?php echo ($db_type == 'MYSQL') ? ' selected=""' : ''; ?>>MySQL</option>
                                                    <option value="POSTGRESQL" <?php echo ($db_type == 'POSTGRESQL') ? ' selected=""' : ''; ?>>PostgreSQL</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                Servidor:
                                                <label for="db_host" class="sr-only">Servidor</label>
                                                <input class="form-control" type="text" id="db_host" name="db_host"
                                                    value="<?php echo htmlspecialchars($db_host, ENT_QUOTES, 'UTF-8'); ?>"
                                                    autocomplete="off" />
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                Puerto:
                                                <label for="db_port" class="sr-only">Puerto</label>
                                                <input class="form-control" type="number" id="db_port" name="db_port"
                                                    value="<?php echo htmlspecialchars($db_port, ENT_QUOTES, 'UTF-8'); ?>"
                                                    autocomplete="off" />
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                Nombre base de datos:
                                                <div class="input-group">
                                                    <span class="input-group-addon">
                                                        <i class="fa fa-database fa-fw"></i>
                                                    </span>
                                                    <label for="db_name" class="sr-only">Nombre base de datos</label>
                                                    <input class="form-control" type="text" id="db_name" name="db_name"
                                                        value="<?php echo htmlspecialchars($db_name, ENT_QUOTES, 'UTF-8'); ?>"
                                                        autocomplete="off" />
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                Usuario:
                                                <div class="input-group">
                                                    <span class="input-group-addon">
                                                        <i class="fa fa-user fa-fw"></i>
                                                    </span>
                                                    <label for="db_user" class="sr-only">Usuario</label>
                                                    <input class="form-control" type="text" id="db_user" name="db_user"
                                                        value="<?php echo htmlspecialchars($db_user, ENT_QUOTES, 'UTF-8'); ?>"
                                                        autocomplete="off" />
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                Contraseña:
                                                <div class="input-group">
                                                    <span class="input-group-addon">
                                                        <i class="fa fa-key fa-fw"></i>
                                                    </span>
                                                    <label for="db_pass" class="sr-only">Contraseña</label>
                                                    <input class="form-control" type="password" id="db_pass" name="db_pass" value=""
                                                        autocomplete="off" />
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-sm-4">
                                            <div id="mysql_socket" class="form-group">
                                                Socket:
                                                <label for="mysql_socket" class="sr-only">Socket</label>
                                                <input class="form-control" type="text" id="mysql_socket" name="mysql_socket" value=""
                                                    placeholder="opcional" autocomplete="off" />
                                                <p class="help-block">
                                                    Solamente en algunos hostings es necesario especificar el socket de
                                                    MySQL.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div role="tabpanel" class="tab-pane" id="cache">
                                    <div class="row">
                                        <div class="col-sm-12">
                                            <div class="panel panel-default">
                                                <div class="panel-heading">
                                                    <h3 class="panel-title">Mencached</h3>
                                                </div>
                                                <div class="panel-body">
                                                    <p class="help-block">
                                                        Este apartado es totalmente <b>opcional</b>. Si tienes instalado
                                                        memcached,
                                                        puedes especificar aquí la ruta, puerto y prefijo a utilizar. Si
                                                        no,
                                                        déjalo como está.
                                                    </p>
                                                    <div class="row">
                                                        <div class="col-sm-4">
                                                            <div class="form-group">
                                                                Servidor:
                                                                <label for="cache_host" class="sr-only">Servidor</label>
                                                                <input class="form-control" type="text"
                                                                    id="cache_host" name="cache_host" value="localhost"
                                                                    autocomplete="off" />
                                                            </div>
                                                        </div>
                                                        <div class="col-sm-4">
                                                            <div class="form-group">
                                                                Puerto:
                                                                <label for="cache_port" class="sr-only">Puerto</label>
                                                                <input class="form-control" type="number"
                                                                    id="cache_port" name="cache_port" value="11211"
                                                                    autocomplete="off" />
                                                            </div>
                                                        </div>
                                                        <div class="col-sm-4">
                                                            <div class="form-group">
                                                                Prefijo:
                                                                <label for="cache_prefix" class="sr-only">Prefijo</label>
                                                                <input class="form-control" type="text"
                                                                    id="cache_prefix" name="cache_prefix"
                                                                    value="<?php echo random_string(8); ?>_"
                                                                    autocomplete="off" />
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="panel panel-default">
                                                <div class="panel-heading">
                                                    <h3 class="panel-title">Proxy</h3>
                                                </div>
                                                <div class="panel-body">
                                                    <div class="row">
                                                        <div class="col-sm-4">
                                                            <div class="form-group">
                                                                Tipo de Proxy:
                                                                <label for="proxy_type" class="sr-only">Tipo de Proxy</label>
                                                                <select class='form-control' id="proxy_type" name="proxy_type">
                                                                    <option value="">Sin proxy</option>
                                                                    <option value="">------</option>
                                                                    <option value="HTTP">HTTP</option>
                                                                    <option value="HTTPS">HTTPS</option>
                                                                    <option value="SOCKS5">SOCKS5</option>
                                                                </select>
                                                            </div>
                                                        </div>
                                                        <div class="col-sm-4">
                                                            <div class="form-group">
                                                                Servidor:
                                                                <label for="proxy_host" class="sr-only">Servidor</label>
                                                                <input class="form-control" type="text"
                                                                    id="proxy_host" name="proxy_host" placeholder="192.168.1.1"
                                                                    autocomplete="off" />
                                                            </div>
                                                        </div>
                                                        <div class="col-sm-4">
                                                            <div class="form-group">
                                                                Puerto:
                                                                <label for="proxy_port" class="sr-only">Puerto</label>
                                                                <input class="form-control" type="number"
                                                                    id="proxy_port" name="proxy_port" placeholder="8080"
                                                                    autocomplete="off" />
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div role="tabpanel" class="tab-pane" id="licencia">
                                    <div class="row">
                                        <div class="col-sm-12">
                                            <div class="form-group">
                                                <pre><?php echo file_get_contents('COPYING'); ?></pre>
                                                <p>
                                                    <a href="https://github.com/PHPMailer/PHPMailer/">phpmailer</a> con
                                                    la misma licencia
                                                    <a href="https://github.com/PHPMailer/PHPMailer/blob/master/LICENSE">LGPL</a>.
                                                    <br />
                                                    Para la parte gráfica se incluye el framewrowk <a
                                                        href="http://getbootstrap.com">Bootstrap</a>, con licencia
                                                    <a
                                                        href="https://github.com/twbs/bootstrap/blob/master/LICENSE">MIT</a>
                                                    y
                                                    <a href="http://fontawesome.io">font-awesome</a> también con
                                                    licencia <a href="http://fontawesome.io/license">MIT</a>.
                                                    <br />
                                                    Y por último, pero no menos importante, también incluye <a
                                                        href="https://github.com/jquery/jquery">jQuery</a>,
                                                    con licencia <a
                                                        href="https://github.com/jquery/jquery/blob/master/LICENSE.txt">MIT</a>.
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-sm-12 text-right">
                                    <button id="submit_button" class="btn btn-sm btn-primary" type="submit">
                                        <i class="fa fa-check" aria-hidden="true"></i>&nbsp; Aceptar
                                    </button>
                                </div>
                            </div>
                        </form>
                        <div class="row" style="margin-bottom: 20px;">
                            <div class="col-sm-12 text-center">
                                <hr />
                                <small>
                                    &COPY; 2013-<?php echo date('Y'); ?>
                                    <a target="_blank" href="<?php echo FS_COMMUNITY_URL; ?>"
                                        rel="nofollow">FSFramework</a>
                                </small>
                            </div>
                        </div>
                        <?php if ($theme_available) { ?>
                        </div><!-- /.container -->
                </div><!-- /.content-wrapper -->
            </div><!-- /.wrapper -->
        <?php } else { ?>
        </div><!-- /.container -->
    <?php } ?>
</body>

</html>