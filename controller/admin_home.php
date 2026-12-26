<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2015-2020 Carlos Garcia Gomez <neorazorx@gmail.com>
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
require_once dirname(__DIR__) . '/base/fs_plugin_manager.php';
require_once dirname(__DIR__) . '/base/fs_settings.php';

/**
 * Panel de control de FSFramework.
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class admin_home extends fs_controller
{

    /**
     *
     * @var \fs_var
     */
    private $fs_var;

    /**
     *
     * @var \fs_page[]
     */
    public $paginas;

    /**
     *
     * @var \fs_plugin_manager
     */
    public $plugin_manager;

    /**
     *
     * @var \fs_settings
     */
    public $settings;

    /**
     *
     * @var string
     */
    public $step;

    /**
     * URL base guardada en BD (fs_vars.base_url), vacía si no hay.
     *
     * @var string
     */
    public $base_url_stored = '';

    /**
     * FS_BASE_URL vigente en esta petición y de dónde sale (config|database|request).
     *
     * @var string
     */
    public $base_url_effective = '';

    /**
     * @var string|null
     */
    public $base_url_source = null;

    /**
     * Carpeta y URL de imágenes guardadas en BD (vacías = valores por defecto) y las vigentes.
     *
     * @var array<string, string>
     */
    public $images = [];

    /**
     * Herramientas para trabajar con divisas
     * @var \fs_divisa_tools
     */
    protected $divisa_tools;

    /**
     * Plugin pendiente de instalación
     * @var array|null
     */
    public $pending_plugin;

    /**
     * @var bool
     */
    public $plugin_cascade_js_available = false;

    /**
     * Información del actualizador
     * @var array|null
     */
    public $updater_info;

    /**
     * Información de actualización disponible para el actualizador
     * @var array|false
     */
    public $updater_update;

    /**
     * Copias de seguridad recientes
     * @var array
     */
    public $recent_backups;

    /**
     * updater.php nos ha enviado aquí porque falta system_updater: la vista pide
     * confirmar la instalación.
     * @var bool
     */
    public $confirm_install_updater = false;

    public function __construct()
    {
        parent::__construct(__CLASS__, 'Panel de control', 'admin');
    }

    /**
     * Comprueba actualizaciones de los plugins y del núcleo.
     *
     * @return boolean
     */
    public function check_for_updates2()
    {
        if (!$this->user->admin) {
            return FALSE;
        }

        $updates = $this->installedPluginsHaveUpdates();

        if (!$updates) {
            $updates = $this->coreHasPendingUpdate();
        }

        if ($updates) {
            $this->fs_var->simple_save('updates', 'true');
            return TRUE;
        }

        $this->fs_var->name = 'updates';
        $this->fs_var->delete();
        return FALSE;
    }

    /**
     * @param array<string, mixed> $plugin
     */
    protected function pluginEntryHasRemoteUpdate(array $plugin): bool
    {
        if ($plugin['version_url'] != '' && $plugin['update_url'] != '') {
            $internet_ini = @parse_ini_string(@fs_file_get_contents($plugin['version_url']));

            return is_array($internet_ini)
                && isset($internet_ini['version'])
                && version_compare((string) $plugin['version'], (string) $internet_ini['version'], '<');
        }

        if ($plugin['idplugin'] && $plugin['download2_url'] != '') {
            return true;
        }

        return false;
    }

    protected function installedPluginsHaveUpdates(): bool
    {
        foreach ($this->plugin_manager->installed() as $plugin) {
            if ($this->pluginEntryHasRemoteUpdate($plugin)) {
                return true;
            }
        }

        return false;
    }

    protected function coreHasPendingUpdate(): bool
    {
        $versionFile = (defined('FS_FOLDER') ? FS_FOLDER : __DIR__ . '/..') . '/VERSION';
        if (!is_file($versionFile)) {
            return false;
        }

        $version = trim((string) file_get_contents($versionFile));
        if ($version === '') {
            return false;
        }

        $internet_version = fs_github_latest_release_version();

        return $internet_version !== null && version_compare($version, $internet_version, '<');
    }

    public function plugin_advanced_list()
    {
        /**
         * Si se produce alguna llamada a esta función, desactivamos todos los plugins,
         * porque debe haber alguno que está desactualizado, y un problema al cargar
         * está página será muy difícil de resolver para un novato.
         */
        foreach ($this->plugin_manager->enabled() as $plug) {
            $this->plugin_manager->disable($plug);
        }

        return [];
    }

    protected function private_core()
    {
        $this->fs_var = new fs_var();
        $this->plugin_manager = new fs_plugin_manager();
        $this->plugin_cascade_js_available = is_file(
            FS_FOLDER . '/plugins/system_updater/view/js/plugin_cascade_ajax.js'
        );
        $this->settings = new fs_settings();
        $this->step = (string) $this->fs_var->simple_get('install_step');

        // Inicializar herramientas de divisas (solo si el plugin business_data está disponible)
        if (class_exists('fs_divisa_tools')) {
            $coddivisa = $this->default_items->coddivisa();
            $this->divisa_tools = new fs_divisa_tools($coddivisa);
        }

        // Inicializar variables para plugins pendientes
        $this->sync_pending_actions();

        // Inicializar información del actualizador
        $this->init_updater_info();

        // Auto-actualizar cacert.pem si tiene más de 90 días. Sólo administradores:
        // escribe base/cacert.pem y hace una petición saliente, así que no debe
        // dispararse desde la sesión de un usuario normal.
        if ($this->user->admin) {
            $this->check_ca_bundle_update();
        }

        $this->exec_actions();
        if ($this->user->admin) {
            $this->load_base_url_info();
        }

        $this->plugin_manager->cleanupOrphanPages();
        $this->paginas = $this->all_pages();
        $this->load_menu(TRUE);
    }

    private function sync_pending_actions()
    {
        $this->pending_plugin = isset($_SESSION['pending_plugin']) ? $_SESSION['pending_plugin'] : null;
    }

    /**
     * Inicializa la información del módulo actualizador
     */
    private function init_updater_info()
    {
        $this->updater_info = null;
        $this->updater_update = false;
        $this->recent_backups = [];

        $updaterManagerPath = FS_FOLDER . '/update-and-backup/updater_manager.php';
        $backupManagerPath = FS_FOLDER . '/update-and-backup/fs_backup_manager.php';

        if (file_exists($updaterManagerPath)) {
            require_once $updaterManagerPath;
            $updaterManager = new \updater_manager();
            $this->updater_info = $updaterManager->get_info();
            $this->updater_update = $updaterManager->check_for_updates();
        }

        if (file_exists($backupManagerPath)) {
            require_once $backupManagerPath;
            $backupManager = new \fs_backup_manager();
            $this->recent_backups = $backupManager->list_backups();
        }
    }

    /**
     * Descarga e instala automáticamente el plugin system_updater desde GitHub.
     * Se invoca cuando el usuario pulsa "Actualizador" y el plugin no está instalado.
     */
    private function install_system_updater()
    {
        $result = (new \FSFramework\Core\PluginInstaller($this->plugin_manager))->installSystemUpdater();
        $this->applyHandlerResult($result);

        if (!empty($result['redirect'])) {
            header('Location: ' . $result['redirect']);
            exit;
        }
    }

    private function exec_actions()
    {
        // Toda acción de esta página es administrativa. El guard va PRIMERO:
        // antes vivía después del bloque `updated`, así que un usuario normal
        // podía borrar `updates`, invertir check_db_types y limpiar la cache
        // con un simple GET sin token.
        if (!$this->user->admin) {
            $this->new_error_msg('Sólo un administrador puede hacer cambios en esta página.');
            return;
        }

        if (filter_input(INPUT_GET, 'check4updates')) {
            $this->template = FALSE;
            if ($this->check_for_updates2()) {
                echo 'Hay actualizaciones disponibles.';
            } else {
                echo 'No hay actualizaciones.';
            }
            return;
        }

        if (filter_input(INPUT_POST, 'updated')) {
            /// el sistema ya se ha actualizado
            $this->fs_var->simple_delete('updates');
            $this->activar_comprobacion_columnas();
            $this->clean_cache();
            return;
        }

        if ($this->isPluginAjaxRequest()) {
            $this->handlePluginAjaxRequest();
            return;
        }

        if (filter_input(INPUT_GET, 'install_system_updater')) {
            /// updater.php llega por GET: sólo mostramos el botón que lanza el POST
            $this->confirm_install_updater = true;
            return;
        }

        if (filter_input(INPUT_POST, 'install_system_updater')) {
            /// instalar automáticamente el plugin system_updater desde GitHub
            $this->install_system_updater();
            return;
        }

        if (filter_input(INPUT_GET, 'download_plugin')) {
            /// descargar plugin como archivo ZIP
            $handlerResult = (new \FSFramework\Core\PluginActionHandler($this->plugin_manager))->handle();
            if (!empty($handlerResult['errors'])) {
                $this->applyHandlerResult($handlerResult);
                return;
            }

            if (!empty($handlerResult['download_zip'])) {
                $this->template = FALSE;
                $zip = $handlerResult['download_zip'];
                $filename = $this->sanitizeDownloadFilename((string) ($zip['filename'] ?? 'plugin.zip'));
                $zipPath = (string) ($zip['path'] ?? '');
                $zipSize = is_file($zipPath) ? filesize($zipPath) : false;

                if ($zipPath === '' || !is_readable($zipPath) || $zipSize === false) {
                    $this->new_error_msg('No se pudo preparar la descarga del plugin.');
                    $this->applyHandlerResult($handlerResult);
                    return;
                }

                register_shutdown_function(static function () use ($zipPath): void {
                    if (is_file($zipPath) && !@unlink($zipPath)) {
                        error_log('FSFramework admin_home: no se pudo eliminar el ZIP temporal ' . $zipPath);
                    }
                });

                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
                header('Content-Length: ' . $zipSize);
                header('Cache-Control: no-cache, must-revalidate');
                header('Pragma: no-cache');

                if (readfile($zipPath) === false) {
                    error_log('FSFramework admin_home: fallo al enviar el ZIP temporal ' . $zipPath);
                }

                exit;
            }

            $this->applyHandlerResult($handlerResult);
            return;
        }

        if (filter_input(INPUT_POST, 'activate_theme')) {
            /// activar tema
            $themeName = filter_input(INPUT_POST, 'activate_theme');
            $themeManager = \FSFramework\Core\ThemeManager::getInstance();
            if ($themeManager->activateTheme($themeName)) {
                $this->new_message('Tema <b>' . htmlspecialchars($themeName) . '</b> activado correctamente.');
            } else {
                $this->new_error_msg('Error al activar el tema <b>' . htmlspecialchars($themeName) . '</b>.');
            }
            return;
        }

        if (filter_input(INPUT_POST, 'skip')) {
            if ($this->step == '1') {
                $this->step = '2';
                $this->fs_var->simple_save('install_step', $this->step);
            }
            return;
        }

        if (filter_input(INPUT_POST, 'restore_backup')) {
            $handlerResult = (new \FSFramework\Core\PluginActionHandler($this->plugin_manager))->handle();
            $this->applyHandlerResult($handlerResult);
            return;
        }

        if ($this->request->isMethod('POST') && !$this->isCsrfValid()) {
            return;
        }

        if (filter_input(INPUT_POST, 'cancel_pending_install')) {
            $handlerResult = (new \FSFramework\Core\PluginActionHandler($this->plugin_manager))->handle();
            $this->applyHandlerResult($handlerResult);
            $this->sync_pending_actions();
            return;
        }

        if (filter_input(INPUT_POST, 'modpages')) {
            /// activar/desactivas páginas del menú
            $this->enable_pages();
        } else if (filter_input(INPUT_POST, 'enable')) {
            /// activar plugin
            $this->enable_plugin(filter_input(INPUT_POST, 'enable'));
        } else if (filter_input(INPUT_POST, 'disable')) {
            /// desactivar plugin
            $this->disable_plugin(filter_input(INPUT_POST, 'disable'));
        } else if (filter_input(INPUT_POST, 'delete_plugin')) {
            /// eliminar plugin
            $this->delete_plugin(filter_input(INPUT_POST, 'delete_plugin'));
        } else if (filter_input(INPUT_POST, 'install')) {
            /// instalar plugin (copiarlo y descomprimirlo)
            $handlerResult = (new \FSFramework\Core\PluginActionHandler($this->plugin_manager))->handle();
            $this->pending_plugin = $_SESSION['pending_plugin'] ?? null;
            $this->applyHandlerResult($handlerResult);
        } else if (filter_input(INPUT_POST, 'reset')) {
            /// reseteamos la configuración avanzada
            $this->settings->reset();
            $this->new_message('Configuración reiniciada correctamente, pulsa <a href="' . $this->url() . '#avanzado">aquí</a> para continuar.', TRUE);
            return;
        }

        fs_file_manager::check_htaccess();

        /// ¿Guardamos las opciones de la pestaña avanzado?
        $this->save_avanzado();
        $this->save_base_url();
        $this->save_images_location();
    }

    /**
     * Guarda (o borra, si llegan vacías) la carpeta y la URL pública de las
     * imágenes subidas. No mueve las imágenes ya guardadas.
     */
    private function save_images_location()
    {
        $dir = filter_input(INPUT_POST, 'images_dir');
        $url = filter_input(INPUT_POST, 'images_url');
        if (!is_string($dir) || !is_string($url)) {
            return;
        }

        $values = [\FSFramework\Core\ImageStorage::VAR_DIR => NULL, \FSFramework\Core\ImageStorage::VAR_URL => NULL];
        if (trim($dir) !== '') {
            $values[\FSFramework\Core\ImageStorage::VAR_DIR] = \FSFramework\Core\ImageStorage::normalizeDir($dir);
            if ($values[\FSFramework\Core\ImageStorage::VAR_DIR] === NULL) {
                $this->new_error_msg('Carpeta de imágenes no válida: usa una ruta absoluta o relativa al core (solo se admite ../ al principio) y fuera de las carpetas del propio core (view, themes, plugins, tmp...), que se borran al actualizar.');
                return;
            }
        }
        if (trim($url) !== '') {
            $values[\FSFramework\Core\ImageStorage::VAR_URL] = \FSFramework\Core\ImageStorage::normalizeUrl($url);
            if ($values[\FSFramework\Core\ImageStorage::VAR_URL] === NULL) {
                $this->new_error_msg('URL de imágenes no válida: usa una URL http(s) o una ruta relativa, p. ej. imgs o https://cdn.ejemplo.com/imgs');
                return;
            }
        }

        foreach ($values as $name => $value) {
            $ok = $value === NULL ? $this->fs_var->simple_delete($name) : $this->fs_var->simple_save($name, $value);
            if (!$ok && $value !== NULL) {
                $this->new_error_msg('No se pudo guardar ' . $name . '.');
                return;
            }
        }
        \FSFramework\Core\ImageStorage::reset();

        $folder = \FSFramework\Core\ImageStorage::dir();
        if (!is_dir($folder) && !@mkdir($folder, 0755, true)) {
            $this->new_advice('La carpeta ' . $folder . ' no existe y no se pudo crear: créala con permisos de escritura para el servidor web.');
        } elseif (!is_writable($folder)) {
            $this->new_advice('El servidor web no puede escribir en ' . $folder . '.');
        }
        if ($values[\FSFramework\Core\ImageStorage::VAR_DIR] !== NULL && $values[\FSFramework\Core\ImageStorage::VAR_URL] === NULL
            && !\FSFramework\Core\ImageStorage::isInsideCore($values[\FSFramework\Core\ImageStorage::VAR_DIR])) {
            $this->new_advice('La carpeta está fuera del core: indica también la URL pública desde la que se sirve.');
        }
        $this->new_message('Ubicación de imágenes guardada. Las imágenes ya subidas no se mueven.');
    }

    /**
     * Guarda (o borra, si llega vacía) la URL base en fs_vars. Se aplica desde
     * la siguiente petición; FS_BASE_URL en config.php sigue prevaleciendo.
     */
    private function save_base_url()
    {
        $raw = filter_input(INPUT_POST, 'base_url');
        if ($raw === NULL || $raw === FALSE) {
            return;
        }

        if (trim((string) $raw) === '') {
            if ($this->fs_var->simple_delete(\FSFramework\Core\BaseUrl::VAR_NAME)) {
                \FSFramework\Core\BaseUrl::forgetCached();
                $this->new_message('URL base eliminada de la base de datos: se usará la de config.php o la de la petición.');
            } else {
                $this->new_error_msg('No se pudo eliminar la URL base.');
            }
            return;
        }

        $url = \FSFramework\Core\BaseUrl::normalize((string) $raw);
        if ($url === NULL) {
            $this->new_error_msg('URL base no válida: usa una URL absoluta http(s) sin parámetros, p. ej. https://erp.ejemplo.com');
            return;
        }

        if (!$this->fs_var->simple_save(\FSFramework\Core\BaseUrl::VAR_NAME, $url)) {
            $this->new_error_msg('No se pudo guardar la URL base.');
            return;
        }
        \FSFramework\Core\BaseUrl::forgetCached();

        $this->new_message('URL base guardada: ' . $url . '. Se aplica desde la próxima petición.');
        if (\FSFramework\Core\BaseUrl::source() === \FSFramework\Core\BaseUrl::SOURCE_CONFIG) {
            $this->new_advice('config.php define FS_BASE_URL y sigue prevaleciendo: quita esa línea para usar la de la base de datos.');
        }
    }

    private function load_base_url_info()
    {
        $this->base_url_stored = (string) \FSFramework\Core\BaseUrl::readStored($this->db);
        $this->base_url_effective = defined('FS_BASE_URL') ? (string) FS_BASE_URL : '';
        $this->base_url_source = \FSFramework\Core\BaseUrl::source();
        $this->images = [
            'dir_stored' => (string) \FSFramework\Core\ImageStorage::stored(\FSFramework\Core\ImageStorage::VAR_DIR),
            'url_stored' => (string) \FSFramework\Core\ImageStorage::stored(\FSFramework\Core\ImageStorage::VAR_URL),
            'dir' => realpath(\FSFramework\Core\ImageStorage::dir()) ?: \FSFramework\Core\ImageStorage::dir(),
            'url' => \FSFramework\Core\ImageStorage::url(),
        ];
    }

    /**
     * Activamos/desactivamos aleatoriamente la comprobación de tipos de las columnas
     * de las tablas. ¿Por qué? Porque la comprobación es lenta y no merece la pena hacerla
     * siempre, pero tras las actualizaciones puede haber cambios en las columnas de las tablas.
     */
    private function activar_comprobacion_columnas()
    {
        $GLOBALS['config2']['check_db_types'] = random_int(0, 1);
        $this->settings->save();
    }

    /**
     * Devuelve las páginas/controladore de los plugins activos.
     * Soporta tanto plugins legacy (controller/) como FS2025 (Controller/).
     *
     * @return \fs_page[]
     */
    private function all_pages()
    {
        $pages = [];
        $page_names = [];

        /// añadimos las páginas de los plugins
        foreach ($this->plugin_manager->enabled() as $plugin) {
            // Legacy plugins: controller/ folder (lowercase)
            $legacyPath = FS_FOLDER . '/plugins/' . $plugin . '/controller';
            if (file_exists($legacyPath)) {
                foreach (fs_file_manager::scan_files($legacyPath, 'php') as $file_name) {
                    $p = new fs_page();
                    $p->name = substr($file_name, 0, -4);
                    $p->exists = TRUE;
                    $p->show_on_menu = FALSE;
                    if (!in_array($p->name, $page_names)) {
                        $pages[] = $p;
                        $page_names[] = $p->name;
                    }
                }
            }

            // FS2025 plugins: Controller/ folder (PascalCase)
            // Only include page controllers, NOT route controllers (FSRoute)
            $modernPath = FS_FOLDER . '/plugins/' . $plugin . '/Controller';
            if (file_exists($modernPath)) {
                foreach (fs_file_manager::scan_files($modernPath, 'php') as $file_name) {
                    $className = substr($file_name, 0, -4);
                    if (!fs_is_modern_controller_basename($className)) {
                        continue;
                    }

                    $fullClass = "FSFramework\\Plugins\\$plugin\\Controller\\$className";

                    // Skip route controllers (they use #[FSRoute] and are not CMS pages)
                    if (fs_is_route_controller($fullClass)) {
                        continue;
                    }
                    
                    // Only include if it's a proper page controller
                    if (!fs_is_page_controller($fullClass)) {
                        continue;
                    }

                    // Resolve CMS page name (PAGE_NAME, getPageData(), or class basename)
                    $pageName = fs_detect_controller_page_name_from_class($fullClass) ?? $className;

                    if (!in_array($pageName, $page_names)) {
                        $p = new fs_page();
                        $p->name = $pageName;
                        $p->exists = TRUE;
                        $p->show_on_menu = FALSE;
                        $pages[] = $p;
                        $page_names[] = $pageName;
                    }
                }
            }
        }

        /// añadimos las páginas que están en el directorio controller
        foreach (fs_file_manager::scan_files(FS_FOLDER . '/controller', 'php') as $file_name) {
            $p = new fs_page();
            $p->name = substr($file_name, 0, -4);
            $p->exists = TRUE;
            $p->show_on_menu = FALSE;
            if (!in_array($p->name, $page_names)) {
                $pages[] = $p;
                $page_names[] = $p->name;
            }
        }

        /// completamos los datos de las páginas con los datos de la base de datos
        foreach ($this->page->all() as $p) {
            $encontrada = FALSE;
            foreach ($pages as $i => $value) {
                if ($p->name == $value->name) {
                    $pages[$i] = $p;
                    $pages[$i]->enabled = TRUE;
                    $pages[$i]->exists = TRUE;
                    $encontrada = TRUE;
                    break;
                }
            }
            if (!$encontrada) {
                /// Página en BD sin controlador (plugin desactivado u obsoleto): no mostrar.
                continue;
            }
        }

        /// ordenamos
        usort($pages, function ($a, $b) {
            if ($a->name == $b->name) {
                return 0;
            } else if ($a->name > $b->name) {
                return 1;
            }

            return -1;
        });

        return $pages;
    }

    /**
     * Comprueba si el CA bundle (cacert.pem) necesita actualizarse.
     * Se ejecuta silenciosamente una vez por sesión. Si se actualiza
     * correctamente, muestra un mensaje informativo al admin.
     */
    private function check_ca_bundle_update()
    {
        if (function_exists('fs_curl_update_ca_bundle') && fs_curl_update_ca_bundle()) {
            $this->new_message('El archivo de certificados SSL (cacert.pem) se actualizó automáticamente.');
        }
    }

    private function clean_cache()
    {
        $this->cache->clean();
        fs_file_manager::clear_raintpl_cache();
    }

    /**
     * Elimina el plugin del directorio.
     * 
     * @param string $name
     */
    private function delete_plugin($name)
    {
        $name = basename($name);
        $this->plugin_manager->remove($name);
    }

    /**
     * Desactiva una página/controlador.
     * 
     * @param fs_page $page
     */
    private function disable_page($page)
    {
        if ($page->name == $this->page->name) {
            $this->new_error_msg("No puedes desactivar esta página (" . $page->name . ").");
            return false;
        } else if (!$page->delete()) {
            $this->new_error_msg('Imposible eliminar la página ' . $page->name . '.');
            return false;
        }

        return true;
    }

    /**
     * Desactiva un plugin.
     *
     * @param string $name
     */
    private function disable_plugin($name)
    {
        $name = basename($name);
        $this->plugin_manager->disable($name);
    }

    /**
     * Restaura un plugin desde su backup
     *
     * @param string $plugin_name
     */
    private function applyHandlerResult(array $result): void
    {
        foreach ($result['messages'] ?? [] as $msg) {
            $this->new_message($msg);
        }
        foreach ($result['errors'] ?? [] as $err) {
            $this->new_error_msg($err);
        }
        foreach ($result['advices'] ?? [] as $adv) {
            $this->new_advice($adv);
        }
    }

    private function sanitizeDownloadFilename(string $filename): string
    {
        $filename = str_replace(["\r", "\n", '"', "'"], '', $filename);
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?? '';
        $filename = trim($filename, '._-');

        if ($filename === '') {
            return 'plugin.zip';
        }

        if (substr(strtolower($filename), -4) !== '.zip') {
            return $filename . '.zip';
        }

        return $filename;
    }

    /**
     * Activa una página/controlador.
     * Soporta tanto controladores legacy como FS2025.
     * 
     * @param \fs_page $page
     */
    private function enable_page($page)
    {
        // Registering a page must only build the controller to read its page
        // data: with the flag set, fs_controller stops before log-in and
        // private_core(). Without it a controller that answers on its own
        // (JSON, downloads: tarif_catalogo_import) printed its response into
        // this page. Same contract as fs_plugin_manager::enableLegacyControllers().
        \fs_controller::setRegisteringPluginPages(true);
        try {
            return $this->register_page($page);
        } finally {
            \fs_controller::setRegisteringPluginPages(false);
        }
    }

    /**
     * @param \fs_page $page
     */
    private function register_page($page)
    {
        // First, check for FS2025 modern controller
        $modernController = find_modern_controller($page->name);
        if ($modernController) {
            // FS2025 controller found - create/update page entry
            try {
                $fullClass = $modernController['class'];
                $controller = new $fullClass();

                // The constructor of FS2025 controllers already saves the page
                // Just verify it was saved correctly
                if (isset($controller->page) && $controller->page->exists()) {
                    return true;
                }

                // Fallback: manually get page data and save
                if (method_exists($controller, 'getPageData')) {
                    $pageData = $controller->getPageData();
                    $page->title = $pageData['title'] ?? $page->name;
                    $page->folder = $pageData['menu'] ?? 'admin';
                    $page->show_on_menu = $pageData['showonmenu'] ?? true;
                    $page->orden = $pageData['ordernum'] ?? 100;
                    return $page->save();
                }
            } catch (\Throwable $e) {
                $this->new_error_msg("Error al cargar controlador FS2025 <b>" . $page->name . "</b>: " . $e->getMessage());
                return false;
            }
        }

        // Legacy controller handling
        $class_name = find_controller($page->name);
        /// ¿No se ha encontrado el controlador?
        if ('base/fs_controller.php' === $class_name) {
            $this->new_error_msg('Controlador <b>' . $page->name . '</b> no encontrado.');
            return false;
        }

        $controllerPath = preg_match('#^/#', $class_name) === 1 ? $class_name : FS_FOLDER . '/' . $class_name;
        require_once $controllerPath;
        $new_fsc = new $page->name();
        if ($new_fsc instanceof login) {
            $new_fsc->skipLoginLogic();
        }
        if (!isset($new_fsc->page)) {
            $this->new_error_msg("Error al leer la página " . $page->name);
            return false;
        } elseif (!$new_fsc->page->save()) {
            $this->new_error_msg("Imposible guardar la página " . $page->name);
            return false;
        }

        unset($new_fsc);
        return true;
    }

    private function enable_pages()
    {
        if (!$this->step) {
            $this->step = '1';
            $this->fs_var->simple_save('install_step', $this->step);
        }

        $enabled = filter_input(INPUT_POST, 'enabled', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
        $this->plugin_manager->cleanupOrphanPages();
        foreach ($this->all_pages() as $p) {
            if (!$p->exists) { /// la página está en la base de datos pero ya no existe el controlador
                if ($p->delete()) {
                    $this->new_message('Se ha eliminado automáticamente la página ' . $p->name .
                        ' ya que no tiene un controlador asociado en la carpeta controller.');
                }
            } else if (!$enabled) { /// ninguna página marcada
                $this->disable_page($p);
            } else if (!$p->enabled && in_array($p->name, $enabled)) { /// página no activa marcada para activar
                $this->enable_page($p);
            } else if ($p->enabled && !in_array($p->name, $enabled)) { /// págine activa no marcada (desactivar)
                $this->disable_page($p);
            }
        }

        $this->new_message('Datos guardados correctamente.');
    }

    /**
     * Activa un plugin.
     *
     * @param string $name
     */
    private function enable_plugin($name)
    {
        $name = basename($name);
        if (!$this->plugin_manager->enable($name)) {
            return;
        }

        $this->load_menu(TRUE);

        if ($this->step == '1') {
            $this->step = '2';
            $this->fs_var->simple_save('install_step', $this->step);
        }
    }

    private function save_avanzado()
    {
        $guardar = FALSE;
        foreach ($GLOBALS['config2'] as $i => $value) {
            if (filter_input(INPUT_POST, $i) !== NULL) {
                $GLOBALS['config2'][$i] = filter_input(INPUT_POST, $i);
                $guardar = TRUE;
            }
        }

        if (!$guardar) {
            return;
        }

        if ($this->settings->save()) {
            $this->new_message('Datos guardados correctamente.');
        } else {
            $this->new_message('Error al guardar los datos.');
        }
    }

    /**
     * Descarga un plugin como archivo ZIP.
     * 
     * @param string $plugin_name
     */
    public function simbolo_divisa($coddivisa = FALSE)
    {
        if (!isset($this->divisa_tools)) {
            return '€'; // Valor por defecto si no está inicializado
        }
        return $this->divisa_tools->simbolo_divisa($coddivisa);
    }

    private function isPluginAjaxRequest(): bool
    {
        return filter_input(INPUT_GET, 'ajax') === '1'
            || filter_input(INPUT_POST, 'ajax') === '1';
    }

    private function handlePluginAjaxRequest(): void
    {
        $this->template = false;

        if (!$this->isCsrfValid()) {
            $this->sendPluginAjaxJson([
                'success' => false,
                'message' => 'Token CSRF inválido. Recarga la página e inténtalo de nuevo.',
            ], 403);
        }

        $action = (string) (filter_input(INPUT_POST, 'action') ?: filter_input(INPUT_GET, 'action'));

        switch ($action) {
            case 'plugin_disable':
                $pluginName = basename((string) filter_input(INPUT_POST, 'plugin_name'));
                if ($pluginName === '') {
                    $this->sendPluginAjaxJson(['success' => false, 'message' => 'Nombre de plugin no indicado.'], 400);
                }

                $this->plugin_manager->disable($pluginName);
                $this->sendPluginAjaxJson([
                    'success' => true,
                    'plugin' => $pluginName,
                    'enabled' => false,
                ]);
                return;

            case 'plugin_upload':
                $handlerResult = (new \FSFramework\Core\PluginActionHandler($this->plugin_manager))->handle();
                if ($handlerResult['errors'] !== []) {
                    $this->sendPluginAjaxJson([
                        'success' => false,
                        'message' => implode(' ', $handlerResult['errors']),
                        'errors' => $handlerResult['errors'],
                    ], 400);
                }

                if (isset($_SESSION['pending_plugin'])) {
                    $this->sendPluginAjaxJson([
                        'success' => true,
                        'pending_overwrite' => true,
                        'pending_plugin' => $_SESSION['pending_plugin'],
                        'messages' => $handlerResult['messages'],
                    ]);
                    return;
                }

                $this->sendPluginAjaxJson([
                    'success' => true,
                    'messages' => $handlerResult['messages'],
                    'advices' => $handlerResult['advices'],
                ]);
                return;
        }

        $this->sendPluginAjaxJson([
            'success' => false,
            'message' => 'Acción AJAX no reconocida.',
        ], 400);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendPluginAjaxJson(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

}
