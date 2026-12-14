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
require_once 'base/fs_app.php';
require_once 'base/fs_auth_request.php';
require_once 'base/fs_db2.php';
require_once 'base/fs_default_items.php';
require_once 'base/fs_extended_model.php';
require_once 'base/fs_login.php';

// fs_divisa_tools lives in catalogo_core; load when that plugin is active.
if (in_array('catalogo_core', $GLOBALS['plugins'] ?? [], true)
    && file_exists(FS_FOLDER . '/plugins/catalogo_core/extras/fs_divisa_tools.php')) {
    require_once FS_FOLDER . '/plugins/catalogo_core/extras/fs_divisa_tools.php';
}

// OPTIMIZACIÓN: Usar autoloader de modelos en lugar de cargar todos
// Esto reduce el tiempo de carga de ~7ms a ~0.5ms y memoria de ~856KB a ~10KB
// Los modelos se cargan bajo demanda cuando se instancian
if (defined('FS_LAZY_MODELS') && FS_LAZY_MODELS) {
    require_once 'base/fs_model_autoloader.php';
    fs_model_autoloader::register();
} else {
    // Modo legacy: cargar todos los modelos al inicio
    require_all_models();

    // Los modelos namespaced de model/core (p. ej. catalogo_core) se referencian
    // por su nombre corto legacy (`new \articulo()`). Ese alias global solo lo
    // crea el autoloader de modelos, que en este modo no se registraba y
    // provocaba "Class articulo not found". Se registra como fallback: solo
    // actua ante clases que ningun otro autoloader ni require ha resuelto.
    require_once 'base/fs_model_autoloader.php';
    fs_model_autoloader::register();
}

/**
 * La clase principal de la que deben heredar todos los controladores
 * (las páginas) de FSFramework.
 * 
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
#[AllowDynamicProperties]
class fs_controller extends fs_app
{
    private const STEALTH_MODE_CLASS = \FSFramework\Core\StealthMode::class;
    private const STEALTH_MODE_FILE = '/src/Core/StealthMode.php';

    /**
     * Modo registro de páginas al activar un plugin: evita ejecutar
     * private_core() (p. ej. stubs con header Location) durante new Controller().
     */
    private static bool $registeringPluginPages = false;

    public static function setRegisteringPluginPages(bool $registering): void
    {
        self::$registeringPluginPages = $registering;
    }

    public static function isRegisteringPluginPages(): bool
    {
        return self::$registeringPluginPages;
    }

    /**
     * Objeto Request de Symfony HttpFoundation para acceso a parámetros
     * de la petición de forma moderna y segura.
     * @var \Symfony\Component\HttpFoundation\Request
     */
    protected $request;

    /**
     * Indica si la validación CSRF pasó para peticiones POST.
     * @var bool
     */
    protected $csrf_valid = true;

    /**
     * Indica si validateCsrf() ya evaluó la petición actual.
     *
     * Distingue "todavía no se validó" de "se validó y pasó". Sin esta marca,
     * requireCsrf() devolvía TRUE sin validar nada cuando nadie había llamado
     * a validateCsrf() todavía (por ejemplo desde public_core o un endpoint AJAX).
     * @var bool
     */
    protected $csrf_checked = false;

    /**
     * Indica si es una petición AJAX.
     * @var bool
     */
    protected $is_ajax = false;

    /**
     * Indica si el controlador permite cambiar de base de datos desde la petición.
     * Algunos flujos legacy de login lo rellenan dinámicamente.
     * @var bool
     */
    protected $multi_db = false;

    /**
     * Indica si log_in() ya entregó el POST de credenciales a fs_login::log_in().
     *
     * El veredicto CSRF es autoritativo y una submission de credenciales se
     * evalúa como máximo una vez por petición: login::process_login_logic()
     * consulta esta marca para no volver a evaluar el mismo POST (LC-06,
     * VULN-0003).
     * @var bool
     */
    protected $credentialLoginEvaluated = false;

    /**
     * Nombre del controlador (lo utilizamos en lugar de __CLASS__ porque __CLASS__
     * en las funciones de la clase padre es el nombre de la clase padre).
     * @var string 
     */
    protected $class_name;

    /**
     * Este objeto permite acceso directo a la base de datos.
     * @var fs_db2
     */
    protected $db;

    /**
     * Currency tools instance (provided by catalogo_core plugin)
     * @var fs_divisa_tools|null
     */
    protected $divisa_tools = null;

    /**
     * Permite consultar los parámetros predeterminados para series, divisas, forma de pago, etc...
     * @var fs_default_items 
     */
    public $default_items;

    /**
     * La empresa
     * @var empresa
     */
    public $empresa;

    /**
     * Listado de extensiones de la página
     * @var array 
     */
    public $extensions;

    /**
     * Indica si FacturaScripts está actualizado o no.
     * @var boolean 
     */
    private $fs_updated;

    /**
     * Listado con los últimos cambios en documentos.
     * @var array 
     */
    private $last_changes;

    /**
     *
     * @var fs_login
     */
    private $login_tools;

    /**
     * Contiene el menú de FSFramework
     * @var array
     */
    protected $menu;

    /**
     * El elemento del menú de esta página
     * @var fs_page
     */
    public $page;

    /**
     * Esta variable contiene el texto enviado como parámetro query por cualquier formulario,
     * es decir, se corresponde con $_REQUEST['query']
     * @var string|boolean
     */
    public $query;

    /**
     * Indica que archivo HTML hay que cargar
     * @var string|false 
     */
    public $template;

    /**
     * El usuario que ha hecho login
     * @var fs_user
     */
    public $user;

    /**
     * @param string $name sustituir por __CLASS__
     * @param string $title es el título de la página, y el texto que aparecerá en el menú
     * @param string $folder es el menú dónde quieres colocar el acceso directo
     * @param boolean $admin OBSOLETO
     * @param boolean $shmenu debe ser TRUE si quieres añadir el acceso directo en el menú
     * @param boolean $important debe ser TRUE si quieres que aparezca en el menú de destacado
     */
    public function __construct($name = __CLASS__, $title = 'home', $folder = '', $admin = FALSE, $shmenu = TRUE, $important = FALSE)
    {
        parent::__construct($name);
        $this->class_name = $name;
        $this->request = \FSFramework\Core\Kernel::request();
        $this->db = new fs_db2();
        $this->extensions = [];
        
        // Detect AJAX requests
        $this->is_ajax = $this->request->isXmlHttpRequest() 
            || $this->request->query->has('ajax') 
            || $this->request->request->has('ajax');

        if ($this->db->connect()) {
            // Ensure fs_vars table exists before fs_user (needed for initial setup flag)
            if (class_exists('fs_var')) {
                // The constructor runs the lazy table check (creates fs_vars).
                $varsTable = new fs_var();
                unset($varsTable);
            }
            $this->user = new fs_user();
            $this->check_fs_page($name, $title, $folder, $shmenu, $important);

            if (self::$registeringPluginPages) {
                return;
            }

            $this->default_items = new fs_default_items();
            $this->login_tools = new fs_login();

            $this->load_extensions();

            if (class_exists('empresa')) {
                $this->empresa = new empresa();
                $empresa_data = $this->empresa->get();
                if ($empresa_data) {
                    $this->empresa = $empresa_data;
                }
            }

            /// Inicializamos las herramientas de divisa con la divisa de la empresa
            /// (solo si catalogo_core está activo y fs_divisa_tools está cargado)
            if (class_exists('fs_divisa_tools')) {
                $coddivisa = ($this->empresa && isset($this->empresa->coddivisa) && $this->empresa->coddivisa)
                    ? $this->empresa->coddivisa
                    : 'EUR';
                $this->divisa_tools = new fs_divisa_tools($coddivisa);
            }

            if ($this->request->query->has('logout')) {
                // Tras cerrar sesión se vuelve al inicio, nunca al formulario
                // local: el visitante ya es anónimo y, en modo stealth, el
                // formulario del framework no debe quedar expuesto. El destino
                // final lo decide PublicAccessGate en la petición siguiente,
                // que es quien conoce el modo stealth y los redirects de login
                // público que registren los plugins.
                $this->login_tools->log_out();
                header('Location: index.php');
                exit();
            } else if (!$this->log_in()) {
                $this->template = 'login/default';
                $this->public_core();
            } else if ($this->shouldForcePasswordChange() && $name !== 'force_password_change') {
                header('Location: index.php?page=force_password_change');
                exit();
            } else if ($name === 'force_password_change' && $this->shouldForcePasswordChange()) {
                $this->template = $name;
                $this->set_default_items();
                if ($this->pre_private_core()) {
                    $this->private_core();
                }
            } else if ($this->isAccessAllowed()) {
                if ($name == __CLASS__) {
                    $this->template = 'index';
                } else {
                    $this->template = $name;
                    $this->set_default_items();
                    if ($this->pre_private_core()) {
                        $this->private_core();
                    }
                }
            } else if ($name == '') {
                $this->template = 'index';
            } else if ($name === 'login') {
                /// La página de login es pública: con sesión iniciada se
                /// redirige al usuario a su página de inicio (no es una página
                /// del menú/roles, por eso no pasa por have_access_to()).
                $this->select_default_page();
            } else {
                $this->template = 'access_denied';
                $this->user->clean_cache(TRUE);
            }
        } else {
            $this->template = 'no_db';
            $this->new_error_msg('¡Imposible conectar con la base de datos <b>' . FS_DB_NAME . '</b>!');
        }
    }

    /**
     * Devuelve TRUE si hay actualizaciones pendientes (sólo si eres admin).
     * @return boolean
     */
    public function check_for_updates()
    {
        if (isset($this->fs_updated)) {
            return $this->fs_updated;
        }

        $this->fs_updated = FALSE;
        if ($this->user->admin) {
            $desactivado = defined('FS_DISABLE_MOD_PLUGINS') ? FS_DISABLE_MOD_PLUGINS : false;
            if ($desactivado) {
                $this->fs_updated = FALSE;
            } else {
                $fsvar = new fs_var();
                $this->fs_updated = (bool) $fsvar->simple_get('updates');
            }
        }

        return $this->fs_updated;
    }

    /**
     * Transforma una variable en una cadena válida para consultas SQL.
     *
     * @param mixed $val
     * @return string
     */
    public function var2str($val)
    {
        return $this->db->var2str($val);
    }

    /**
     * Elimina la lista con los últimos cambios del usuario.
     */
    public function clean_last_changes()
    {
        $this->last_changes = [];
        $this->cache->delete('last_changes_' . $this->user->nick);
    }

    /**
     * Cierra la conexión con la base de datos.
     */
    public function close()
    {
        $this->db->close();
    }

    /**
     * Devuelve el objeto Request de Symfony HttpFoundation.
     * Permite acceso moderno a parámetros de la petición.
     * 
     * Uso:
     *   $this->getRequest()->query->get('id');     // GET parameter
     *   $this->getRequest()->request->get('name'); // POST parameter
     *   $this->getRequest()->get('field');         // GET o POST
     * 
     * @return \Symfony\Component\HttpFoundation\Request
     */
    public function getRequest(): \Symfony\Component\HttpFoundation\Request
    {
        return $this->request;
    }

    /**
     * Escapa texto para mensajes y vistas legacy.
     * Mantiene compatibilidad con controladores que históricamente llamaban a $this->no_html().
     *
     * @param mixed $txt
     * @return string
     */
    public function no_html($txt)
    {
        if ($this->empresa && method_exists($this->empresa, 'no_html')) {
            return $this->empresa->no_html($txt);
        }

        if ($txt === null) {
            return '';
        }

        return trim(str_replace(
            ['&', '"', "'", '<', '>'],
            ['&amp;', '&quot;', '&#39;', '&lt;', '&gt;'],
            (string) $txt
        ));
    }

    /**
     * Valida el token CSRF para peticiones POST.
     *
     * Usa la validación estándar de Symfony CsrfTokenManager (token por sesión).
     * El token es obligatorio: todo POST sin token válido se bloquea.
     * FS_CSRF_SOFT se conserva sólo como aviso: ya NO permite continuar.
     *
     * @param string|null $tokenId ID del token (por defecto 'fs_form')
     * @return bool True si la validación pasa
     */
    protected function validateCsrf(?string $tokenId = null): bool
    {
        if ($this->request->getMethod() !== 'POST') {
            return true;
        }

        $this->csrf_checked = true;

        // FS_CSRF_SOFT ya NO desactiva la validación. Antes un solo define en
        // config.php devolvía TRUE con token ausente o inválido, y desactivaba
        // CSRF en toda la aplicación. Se conserva el nombre sólo para avisar.
        if (defined('FS_CSRF_SOFT') && FS_CSRF_SOFT) {
            error_log('FSFramework: FS_CSRF_SOFT ya no desactiva la validación CSRF. Corregí los formularios y quitá el define.');
        }

        $token = $this->request->request->get(\FSFramework\Security\CsrfManager::FIELD_NAME);
        if (empty($token)) {
            $token = $this->request->request->get('_token');
        }
        if (empty($token)) {
            $token = $this->request->headers->get(\FSFramework\Security\CsrfManager::HEADER_NAME);
        }

        if (empty($token)) {
            error_log("CSRF: Token ausente en formulario POST ({$this->class_name})");
            $this->csrf_valid = false;

            $this->new_error_msg('Sesión expirada o token de seguridad faltante. Por favor, recarga la página.');
            return false;
        }

        if (!\FSFramework\Security\CsrfManager::isValid($token, $tokenId)) {
            error_log("CSRF: Token inválido en ({$this->class_name})");
            $this->csrf_valid = false;

            $this->new_error_msg('Token de seguridad inválido. Por favor, recarga la página.');
            return false;
        }

        $this->csrf_valid = true;
        return true;
    }

    /**
     * Indica si el último POST tenía un token CSRF válido.
     *
     * @return bool
     */
    public function isCsrfValid(): bool
    {
        return $this->csrf_valid;
    }

    /**
     * Guard CSRF: rechaza siempre tokens inválidos, incluso en modo soft.
     *
     * Usar este método en operaciones mutantes (POST que crean, actualizan
     * o eliminan datos) para garantizar que un token CSRF inválido nunca
     * permita ejecutar la acción, sin importar el valor de FS_CSRF_SOFT.
     *
     * Para peticiones no-POST devuelve true (no aplica CSRF).
     *
     * @param string|null $tokenId ID del token (por defecto 'fs_form')
     * @return bool True si la validación pasa, false si el token es inválido
     */
    protected function requireCsrf(?string $tokenId = null): bool
    {
        if ($this->request->getMethod() !== 'POST') {
            return true;
        }

        // Un fallo de validación ya registrado nunca se convierte en éxito por
        // volver a llamar al guard.
        if ($this->csrf_valid === false) {
            if (empty($this->get_errors())) {
                $this->new_error_msg('Token de seguridad inválido. Por favor, recarga la página.');
            }

            return false;
        }

        // Si nadie validó todavía, validamos acá, porque `$csrf_valid` arranca
        // en TRUE y devolverlo a secas era fail-open.
        if (!$this->csrf_checked) {
            return $this->validateCsrf($tokenId);
        }

        return true;
    }

    /**
     * Indica si la petición actual es AJAX.
     * Detecta via X-Requested-With header o parámetro ajax=1.
     * 
     * @return bool
     */
    public function isAjax(): bool
    {
        return $this->is_ajax;
    }

    /**
     * Indica si la petición actual es htmx.
     * Detecta via header HX-Request (presencia: el valor es irrelevante,
     * htmx siempre lo envía en peticiones que originó).
     *
     * @return bool
     */
    public function isHtmxRequest(): bool
    {
        return $this->request->headers->get('HX-Request') !== null;
    }

    /**
     * Devuelve la lista de menús
     * @return array lista de menús
     */
    public function folders()
    {
        $folders = [];
        foreach ($this->menu as $m) {
            if ($m->folder != '' && $m->show_on_menu && !in_array($m->folder, $folders)) {
                $folders[] = $m->folder;
            }
        }
        return $folders;
    }

    /**
     * Devuelve la lista con los últimos cambios del usuario.
     * @return array
     */
    public function get_last_changes()
    {
        if (!isset($this->last_changes)) {
            $this->last_changes = $this->cache->get_array('last_changes_' . $this->user->nick);
        }

        return $this->last_changes;
    }

    /**
     * Muestra un consejo al usuario
     * @param string $msg el consejo a mostrar
     */
    public function new_advice($msg)
    {
        if ($this->class_name == $this->core_log->controller_name()) {
            /// solamente nos interesa mostrar los mensajes del controlador que inicia todo
            $this->core_log->new_advice($msg);
        }
    }

    /**
     * Añade un elemento a la lista de cambios del usuario.
     * @param string $txt texto descriptivo.
     * @param string $url URL del elemento (albarán, factura, artículos...).
     * @param boolean $nuevo TRUE si el elemento es nuevo, FALSE si se ha modificado.
     */
    public function new_change($txt, $url, $nuevo = FALSE)
    {
        $this->get_last_changes();
        if (count($this->last_changes) > 0) {
            if ($this->last_changes[0]['url'] == $url) {
                $this->last_changes[0]['nuevo'] = $nuevo;
            } else {
                array_unshift($this->last_changes, array('texto' => ucfirst($txt), 'url' => $url, 'nuevo' => $nuevo, 'cambio' => date('d-m-Y H:i:s')));
            }
        } else {
            array_unshift($this->last_changes, array('texto' => ucfirst($txt), 'url' => $url, 'nuevo' => $nuevo, 'cambio' => date('d-m-Y H:i:s')));
        }

        /// sólo queremos 10 elementos
        $num = 10;
        foreach ($this->last_changes as $i => $value) {
            if ($num > 0) {
                $num--;
            } else {
                unset($this->last_changes[$i]);
            }
        }

        $this->cache->set('last_changes_' . $this->user->nick, $this->last_changes);
    }

    /**
     * Muestra al usuario un mensaje de error
     * @param string $msg el mensaje a mostrar
     */
    public function new_error_msg($msg, $tipo = 'error', $alerta = FALSE, $guardar = TRUE)
    {
        if ($this->class_name == $this->core_log->controller_name()) {
            /// solamente nos interesa mostrar los mensajes del controlador que inicia todo
            $this->core_log->new_error($msg);
        }

        if ($guardar) {
            $this->core_log->save($msg, $tipo, $alerta);
        }
    }

    /**
     * Muestra un mensaje al usuario
     * @param string $msg
     * @param boolean $save
     * @param string $tipo
     * @param boolean $alerta
     */
    public function new_message($msg, $save = FALSE, $tipo = 'msg', $alerta = FALSE)
    {
        if ($this->class_name == $this->core_log->controller_name()) {
            /// solamente nos interesa mostrar los mensajes del controlador que inicia todo
            $this->core_log->new_message($msg);
        }

        if ($save) {
            $this->core_log->save($msg, $tipo, $alerta);
        }
    }

    /**
     * Devuelve la lista de elementos de un menú seleccionado
     * @param string $folder el menú seleccionado
     * @return array lista de elementos del menú
     */
    public function pages($folder = '')
    {
        $pages = [];
        foreach ($this->menu as $page) {
            if ($folder == $page->folder && $page->show_on_menu && !in_array($page, $pages)) {
                $pages[] = $page;
            }
        }
        return $pages;
    }

    /**
     * Esta es la función principal que se ejecuta cuando el usuario ha hecho login
     */
    protected function private_core()
    {

    }

    /**
     * Función que se ejecuta si el usuario no ha hecho login
     */
    protected function public_core()
    {

    }

    /**
     * Devuelve el número de consultas SQL (SELECT) que se han ejecutado
     * @return integer
     */
    public function selects()
    {
        return $this->db->get_selects();
    }

    /**
     * Redirecciona a la página predeterminada para el usuario
     */
    public function select_default_page()
    {
        if (!$this->db->connected() || !$this->user->logged_on) {
            return;
        }

        $homePage = is_string($this->user->fs_page) ? trim($this->user->fs_page) : '';
        if ($homePage !== '' && $this->user->have_access_to($homePage)) {
            header('Location: index.php?page=' . rawurlencode($homePage));
            exit;
        }

        /*
         * Cuando un usuario no tiene asignada una página por defecto,
         * se selecciona la primera página del menú.
         */
        $page = 'admin_home';
        foreach ($this->menu as $p) {
            if (!$p->show_on_menu) {
                continue;
            }

            $page = $p->name;
            if ($p->important) {
                break;
            }
        }
        header('Location: index.php?page=' . $page);
        exit;
    }

    /**
     * Devuelve información del sistema para el informe de errores
     * @return string la información del sistema
     */
    public function system_info()
    {
        $txt = 'facturascripts: ' . $this->version() . "\n";

        if ($this->db->connected()) {
            if ($this->user->logged_on) {
                $txt .= 'os: ' . php_uname() . "\n";
                $txt .= 'php: ' . phpversion() . "\n";
                $txt .= 'database type: ' . FS_DB_TYPE . "\n";
                $txt .= 'database version: ' . $this->db->version() . "\n";

                if (defined('FS_FOREIGN_KEYS') && FS_FOREIGN_KEYS == 0) {
                    $txt .= "foreign keys: NO\n";
                }

                if ($this->cache->connected()) {
                    $txt .= "memcache: YES\n";
                    $txt .= 'memcache version: ' . $this->cache->version() . "\n";
                } else {
                    $txt .= "memcache: NO\n";
                }

                if (function_exists('curl_init')) {
                    $txt .= "curl: YES\n";
                } else {
                    $txt .= "curl: NO\n";
                }

                $txt .= "max input vars: " . ini_get('max_input_vars') . "\n";

                $txt .= 'plugins: ' . join(',', $GLOBALS['plugins']) . "\n";

                if ($this->check_for_updates()) {
                    $txt .= "updated: NO\n";
                }

                if (filter_input(INPUT_SERVER, 'REQUEST_URI')) {
                    $txt .= 'url: ' . filter_input(INPUT_SERVER, 'REQUEST_URI') . "\n------";
                }
            }
        } else {
            $txt .= 'os: ' . php_uname() . "\n";
            $txt .= 'php: ' . phpversion() . "\n";
            $txt .= 'database type: ' . FS_DB_TYPE . "\n";
        }

        foreach ($this->get_errors() as $e) {
            $txt .= "\n" . $e;
        }

        return str_replace('"', "'", $txt);
    }

    /**
     * Devuleve el número de transacciones SQL que se han ejecutado
     * @return integer
     */
    public function transactions()
    {
        return $this->db->get_transactions();
    }

    /**
     * Devuelve la URL de esta página (index.php?page=LO-QUE-SEA)
     * @return string
     */
    public function url()
    {
        return $this->page->url();
    }

    /**
     * URL de acción del formulario de login.
     * Garantiza que el parámetro logout se elimina para evitar loops.
     * El controlador login puede sobreescribir con lógica adicional.
     */
    public function loginActionUrl(): string
    {
        $query = $this->request->query->all();
        unset($query['logout']);
        $query['nlogin'] = $query['nlogin'] ?? '';

        return 'index.php?' . http_build_query($query);
    }

    /**
     * Indica si se debe mostrar el enlace de recuperación de contraseña.
     * El controlador login puede sobreescribir con lógica de StealthMode.
     */
    public function shouldShowPasswordResetLink(): bool
    {
        if (!class_exists(self::STEALTH_MODE_CLASS)) {
            $stealthPath = FS_FOLDER . self::STEALTH_MODE_FILE;
            if (file_exists($stealthPath)) {
                require_once $stealthPath;
            }
        }

        if (!class_exists(self::STEALTH_MODE_CLASS)) {
            return true;
        }

        try {
            return !(new (self::STEALTH_MODE_CLASS)())->isEnabled();
        } catch (\Throwable) {
            return true;
        }
    }

    public function logoutUrl()
    {
        $pluginLogoutUrl = \FSFramework\Core\Plugins::pluginLogoutUrl();
        if ($pluginLogoutUrl !== null) {
            return $pluginLogoutUrl;
        }

        $fallback = $this->url() . '&logout=TRUE';

        if (!class_exists(self::STEALTH_MODE_CLASS)) {
            $stealthPath = FS_FOLDER . self::STEALTH_MODE_FILE;
            if (file_exists($stealthPath)) {
                require_once $stealthPath;
            }
        }

        if (!class_exists(self::STEALTH_MODE_CLASS)) {
            return $fallback;
        }

        try {
            $stealth = new (self::STEALTH_MODE_CLASS)();
            if (!$stealth->isEnabled()) {
                return $fallback;
            }

            return $stealth->getHiddenLoginUrl() . '&logout=TRUE';
        } catch (\Throwable $exception) {
            return $fallback;
        }
    }

    /**
     * Procesa los datos de la página o entrada en el menú
     * @param string $name
     * @param string $title
     * @param string $folder
     * @param boolean $shmenu
     * @param boolean $important
     */
    private function check_fs_page($name, $title, $folder, $shmenu, $important)
    {
        /// El atributo #[AdminOnly] del controlador concreto declara la página
        /// como solo-administrador. Se persiste en fs_pages para poder
        /// consultarlo sin instanciar ningún controlador.
        $adminOnly = fs_page::is_admin_only_class(get_class($this));

        $this->page = new fs_page(
            array(
                'name' => $name,
                'title' => $title,
                'folder' => $folder,
                'version' => $this->version(),
                'show_on_menu' => $shmenu,
                'important' => $important,
                'orden' => 100,
                'admin_only' => $adminOnly
            )
        );

        if ($name === 'fs_controller') {
            return;
        }

        $page = $this->page->get($name);
        if (!$page) {
            $this->createNewPage($name, $shmenu);
            return;
        }

        $this->updateExistingPage($page, $name, $title, $folder, $shmenu, $important, $adminOnly);
    }

    private function createNewPage($name, $shmenu)
    {
        if (defined('FS_DEBUG') && FS_DEBUG) {
            error_log("Creating new page $name with show_on_menu = " . ($shmenu ? 'TRUE' : 'FALSE'));
        }
        $this->page->save();
    }

    private function updateExistingPage($page, $name, $title, $folder, $shmenu, $important, $adminOnly)
    {
        if ($this->mustUpdatePage($page, $title, $folder, $shmenu, $important, $adminOnly)) {
            if (defined('FS_DEBUG') && FS_DEBUG) {
                error_log("Updating page $name: show_on_menu from " . ($page->show_on_menu ? 'TRUE' : 'FALSE') . " to " . ($shmenu ? 'TRUE' : 'FALSE'));
            }
            $page->title = $title;
            $page->folder = $folder;
            $page->show_on_menu = $shmenu;
            $page->important = $important;
            $page->admin_only = $adminOnly;
            $page->save();
        }

        $this->page = $page;
    }

    private function mustUpdatePage($page, $title, $folder, $shmenu, $important, $adminOnly)
    {
        return $page->title != $title
            || $page->folder != $folder
            || $page->show_on_menu != $shmenu
            || $page->important != $important
            || $page->admin_only != $adminOnly;
    }

    private function load_extensions()
    {
        $fsext = new fs_extension();
        foreach ($fsext->all() as $ext) {
            /// Cargamos las extensiones para este controlador o para todos
            if (in_array($ext->to, [NULL, $this->class_name])) {
                $this->extensions[] = $ext;
            }
        }
    }

    /**
     * Carga el menú de FSFramework
     * @param boolean $reload TRUE si quieres recargar
     */
    protected function load_menu($reload = FALSE)
    {
        $this->menu = $this->user->get_menu($reload);
    }

    /**
     * Devuelve TRUE si el usuario realmente tiene acceso a esta página.
     *
     * El código es la fuente de verdad: el controlador concreto ya está
     * instanciado aquí, así que si declara #[AdminOnly] la página se niega a
     * cualquier no-administrador aunque la fila de fs_pages no esté marcada
     * todavía (por ejemplo si la migración no llegó a correr). El índice en
     * base de datos es lo que permite que el listado de roles sepa qué páginas
     * ocultar, no una frontera de seguridad.
     *
     * @return boolean
     */
    private function isAccessAllowed(): bool
    {
        if ($this->user->admin) {
            return TRUE;
        }

        if (\fs_page::is_admin_only_class(\get_class($this))) {
            return FALSE;
        }

        // Páginas que solo actúan sobre el propio usuario (p. ej. sus sesiones): sin concesión de rol.
        if (\fs_page::is_admin_only_class(\get_class($this), \FSFramework\Attribute\SelfService::class)) {
            return TRUE;
        }

        return $this->user->have_access_to($this->page->name);
    }

    /**
     * Devuelve TRUE si el usuario realmente tiene acceso a esta página
     * @return boolean
     */
    private function log_in()
    {
        // Un POST con credenciales es el formulario de login, que ya envía el
        // token. Validarlo acá cierra el login-CSRF: sin esto un tercero puede
        // autenticar la sesión de la víctima contra su propia cuenta.
        // El guard vive en este wrapper y no en fs_login::log_in(), porque ese
        // método también lo usan el upload chunked y los controllers modernos,
        // que no envían token.
        if ($this->request->isMethod('POST') && $this->requestHasCredentials()) {
            if (!$this->validateCsrf()) {
                // El false es definitivo: el veredicto no se reintenta y la
                // credencial no se evalúa por ninguna ruta posterior de la
                // misma petición (LC-06).
                return false;
            }

            // Registro de la entrega: process_login_logic() lo consulta para no
            // entregar el mismo POST a fs_login una segunda vez.
            $this->credentialLoginEvaluated = true;
        }

        $this->login_tools->log_in($this->user);
        if ($this->user->logged_on) {
            $this->core_log->set_user_nick($this->user->nick);
            $this->load_menu();
        }

        return $this->user->logged_on;
    }

    /**
     * TRUE si el POST trae un par usuario/contraseña, que es la firma del
     * formulario de login: fs_login lee 'user' (o 'nick') más 'password'.
     *
     * Delegado a fs_auth_request para que "submission con credenciales" tenga
     * una sola definición, compartida con el guard de la ruta moderna
     * (LC-06/LC-07).
     */
    protected function requestHasCredentials(): bool
    {
        return \fs_auth_request::hasCredentialSubmission(
            $this->request->getMethod(),
            $this->request->request->all()
        );
    }

    /**
     * TRUE cuando log_in() ya entregó el POST de credenciales a fs_login.
     */
    protected function credentialLoginEvaluated(): bool
    {
        return $this->credentialLoginEvaluated;
    }

    /**
     * Verifica si el usuario debe cambiar su contraseña de forma obligatoria.
     * Esto ocurre cuando la contraseña actual es insegura (menor a 8 caracteres)
     * o cuando es el primer login tras la instalación inicial.
     * @return bool
     */
    private function shouldForcePasswordChange(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        // Leer directamente de SessionManager (misma instancia que usa fs_login)
        if (class_exists('\FSFramework\Security\SessionManager')) {
            try {
                $sessionManager = \FSFramework\Security\SessionManager::getInstance();
                if ($sessionManager->get('force_password_change', false) === true) {
                    return true;
                }
            } catch (\Throwable $e) {
                error_log('FSFramework fs_controller: error checking force_password_change via SessionManager: ' . $e->getMessage());
            }
        }

        // Fallback: verificar $_SESSION nativo (compatibilidad legacy)
        if (isset($_SESSION['force_password_change']) && $_SESSION['force_password_change'] === true) {
            return true;
        }

        return false;
    }

    private function pre_private_core(): bool
    {
        $this->query = fs_filter_input_req('query');

        if ($this->user->logged_on && class_exists('\FSFramework\Security\SessionManager')) {
            \FSFramework\Security\SessionManager::getInstance()->touch();
        }

        // Validar CSRF para peticiones POST.
        $csrfOk = $this->validateCsrf();

        /// quitamos extensiones de páginas a las que el usuario no tenga acceso
        foreach ($this->extensions as $i => $value) {
            if ($value->type != 'config' && !$this->user->have_access_to($value->from)) {
                unset($this->extensions[$i]);
            }
        }

        return $csrfOk;
    }

    /**
     * Establece un almacén como predeterminado para este usuario.
     * @param string $cod el código del almacén
     */
    protected function save_codalmacen($cod)
    {
        $this->setPreferenceCookie('default_almacen', $cod);
        $this->default_items->set_codalmacen($cod);
    }

    /**
     * Establece un impuesto (IVA) como predeterminado para este usuario.
     * @param string $cod el código del impuesto
     */
    protected function save_codimpuesto($cod)
    {
        $this->setPreferenceCookie('default_impuesto', $cod);
        $this->default_items->set_codimpuesto($cod);
    }

    /**
     * Establece una forma de pago como predeterminada para este usuario.
     * @param string $cod el código de la forma de pago
     */
    protected function save_codpago($cod)
    {
        $this->setPreferenceCookie('default_formapago', $cod);
        $this->default_items->set_codpago($cod);
    }

    /**
     * Establece una divisa como predeterminada para este usuario.
     *
     * @param string $cod el código de la divisa
     */
    protected function save_coddivisa($cod)
    {
        $this->setPreferenceCookie('default_divisa', $cod);
        $this->default_items->set_coddivisa($cod);
    }

    protected function setPreferenceCookie(string $name, string $value): void
    {
        $expire = time() + FS_COOKIES_EXPIRE;
        // Proxy-aware: detrás de un TLS terminado en proxy, $_SERVER['HTTPS']
        // no está seteado y la cookie de preferencia viajaba sin Secure.
        $secure = \FSFramework\Security\SecureRequestDetector::isSecure();

        if (PHP_VERSION_ID >= 70300) {
            setcookie($name, $value, [
                'expires' => $expire,
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            return;
        }

        setcookie($name, $value, $expire, '/; SameSite=Lax', '', $secure, true);
    }

    /**
     * Establecemos los elementos por defecto, pero no se guardan.
     * Para guardarlos hay que usar las funciones fs_controller::save_lo_que_sea().
     * La clase fs_default_items sólo se usa para indicar valores
     * por defecto a los modelos.
     */
    private function set_default_items()
    {
        /// gestionamos la página de inicio
        if (filter_input(INPUT_GET, 'default_page')) {
            if (filter_input(INPUT_GET, 'default_page') == 'FALSE') {
                $this->default_items->set_default_page(NULL);
                $this->user->fs_page = NULL;
            } else {
                $this->default_items->set_default_page($this->page->name);
                $this->user->fs_page = $this->page->name;
            }

            $this->user->save();
        } else if (is_null($this->default_items->default_page())) {
            $this->default_items->set_default_page($this->user->fs_page);
        }

        if (is_null($this->default_items->showing_page())) {
            $this->default_items->set_showing_page($this->page->name);
        }

        $this->bootstrapDefaultItemsFromPreferences();
    }

    /**
     * Hydrate session defaults from cookies and, when still unset, from empresa.
     */
    private function bootstrapDefaultItemsFromPreferences(): void
    {
        if (is_null($this->default_items->codalmacen())) {
            $cookieAlmacen = filter_input(INPUT_COOKIE, 'default_almacen');
            if (is_string($cookieAlmacen) && $cookieAlmacen !== '') {
                $this->default_items->set_codalmacen($cookieAlmacen);
            } elseif ($this->empresa && !empty($this->empresa->codalmacen)) {
                $this->default_items->set_codalmacen((string) $this->empresa->codalmacen);
            }
        }

        if (is_null($this->default_items->codserie())) {
            if ($this->empresa && !empty($this->empresa->codserie)) {
                $this->default_items->set_codserie((string) $this->empresa->codserie);
            }
        }

        if (is_null($this->default_items->coddivisa())) {
            $cookieDivisa = filter_input(INPUT_COOKIE, 'default_divisa');
            if (is_string($cookieDivisa) && $cookieDivisa !== '') {
                $this->default_items->set_coddivisa($cookieDivisa);
            } elseif ($this->empresa && !empty($this->empresa->coddivisa)) {
                $this->default_items->set_coddivisa((string) $this->empresa->coddivisa);
            } else {
                $this->default_items->set_coddivisa('EUR');
            }
        }

        if (is_null($this->default_items->codpago())) {
            $cookiePago = filter_input(INPUT_COOKIE, 'default_formapago');
            if (is_string($cookiePago) && $cookiePago !== '') {
                $this->default_items->set_codpago($cookiePago);
            } elseif ($this->empresa && !empty($this->empresa->codpago)) {
                $this->default_items->set_codpago((string) $this->empresa->codpago);
            }
        }

        if (is_null($this->default_items->codimpuesto())) {
            $cookieImpuesto = filter_input(INPUT_COOKIE, 'default_impuesto');
            if (is_string($cookieImpuesto) && $cookieImpuesto !== '') {
                $this->default_items->set_codimpuesto($cookieImpuesto);
            }
        }
    }

    /**
     * Convierte un precio de la divisa_desde a la divisa especificada.
     * Requires catalogo_core plugin for full functionality.
     * 
     * @param float $precio
     * @param string $coddivisa_desde
     * @param string $coddivisa
     * @return float
     */
    public function divisa_convert($precio, $coddivisa_desde, $coddivisa)
    {
        if ($this->divisa_tools !== null) {
            return $this->divisa_tools->divisa_convert($precio, $coddivisa_desde, $coddivisa);
        }
        // Fallback: return price unchanged if catalogo_core plugin not available
        return $precio;
    }

    /**
     * Convierte el precio en euros a la divisa preterminada de la empresa.
     * Por defecto usa las tasas de conversión actuales, pero si se especifica
     * coddivisa y tasaconv las usará.
     * Requires catalogo_core plugin for full functionality.
     * 
     * @param float $precio
     * @param string $coddivisa
     * @param float $tasaconv
     * @return float
     */
    public function euro_convert($precio, $coddivisa = NULL, $tasaconv = NULL)
    {
        if ($this->divisa_tools !== null) {
            return $this->divisa_tools->euro_convert($precio, $coddivisa, $tasaconv);
        }
        // Fallback: return price unchanged if catalogo_core plugin not available
        return $precio;
    }

    /**
     * Devuelve un string con el número en el formato de número predeterminado.
     * Requires catalogo_core plugin for full functionality.
     * 
     * @param float $num
     * @param integer $decimales
     * @param boolean $js
     * @return string
     */
    public function show_numero($num = 0, $decimales = FS_NF0, $js = FALSE)
    {
        if ($this->divisa_tools !== null) {
            return $this->divisa_tools->show_numero($num, $decimales, $js);
        }
        // Fallback: basic number formatting
        $num = $num ?? 0;
        $decimales = $decimales ?? 2;
        if ($js) {
            return number_format($num, $decimales, '.', '');
        }
        return number_format($num, $decimales, ',', '.');
    }

    /**
     * Devuelve un string con el precio en el formato predefinido y con la
     * divisa seleccionada (o la predeterminada).
     * Requires catalogo_core plugin for full functionality.
     * 
     * @param float $precio
     * @param string $coddivisa
     * @param string $simbolo
     * @param integer $dec nº de decimales
     * @return string
     */
    public function show_precio($precio = 0, $coddivisa = FALSE, $simbolo = TRUE, $dec = FS_NF0)
    {
        if ($this->divisa_tools !== null) {
            return $this->divisa_tools->show_precio($precio, $coddivisa, $simbolo, $dec);
        }
        // Fallback: basic price formatting with EUR symbol
        $precio = $precio ?? 0;
        $dec = $dec ?? 2;
        $formatted = number_format($precio, $dec, ',', '.');
        return $simbolo ? $formatted . ' €' : $formatted;
    }

    /**
     * Devuelve el símbolo de divisa predeterminado
     * o bien el símbolo de la divisa seleccionada.
     * Requires catalogo_core plugin for full functionality.
     * 
     * @param string $coddivisa
     * @return string
     */
    public function simbolo_divisa($coddivisa = FALSE)
    {
        if ($this->divisa_tools !== null) {
            return $this->divisa_tools->simbolo_divisa($coddivisa);
        }
        // Fallback: return EUR symbol if catalogo_core plugin not available
        return '€';
    }
}
