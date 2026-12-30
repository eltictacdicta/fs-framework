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
require_once 'base/fs_file_manager.php';
require_once 'base/fs_plugin_downloader.php';

/**
 * Description of fs_plugin_manager
 *
 * @author Carlos García Gómez <neorazorx@gmail.com>
 */
class fs_plugin_manager
{
    private const PLUGINS_PATH = '/plugins/';
    private const ERR_NO_WRITE_PERMS = 'No tienes permisos de escritura sobre la carpeta plugins/';
    private const CONTROLLER_PATH = '/controller/';
    private const TMP_PLUGIN_UPLOAD_PATH = '/tmp/plugin_upload_temp/';
    private const TMP_PLUGIN_DETECT_PATH = '/tmp/plugin_detect_temp/';
    private const AUDIT_LOG_DIR = '/tmp/audit/';
    private const AUDIT_LOG_FILE = 'plugin_audit.log';

    /**
     *
     * @var fs_cache
     */
    private $cache;

    /**
     *
     * @var fs_core_log
     */
    private $core_log;

    /**
     * Wizard page name from the last successful enableWithoutDependencyResolution() call.
     * Null when the last activation had no wizard or has not been called yet.
     */
    private ?string $lastEnableWizard = null;

    /**
     *
     * @var bool
     */
    public $disable_mod_plugins = false;

    /**
     *
     * @var bool
     */
    public $disable_add_plugins = false;

    /**
     *
     * @var bool
     */
    public $disable_rm_plugins = false;

    /**
     * Versión de FSFramework (archivo VERSION)
     * @var string
     */
    public $version = '2025.101';

    public function __construct()
    {
        $this->cache = new fs_cache();
        $this->core_log = new fs_core_log();

        if (defined('FS_DISABLE_MOD_PLUGINS')) {
            $this->disable_mod_plugins = FS_DISABLE_MOD_PLUGINS;
            $this->disable_add_plugins = FS_DISABLE_MOD_PLUGINS;
            $this->disable_rm_plugins = FS_DISABLE_MOD_PLUGINS;
        }

        if (!$this->disable_mod_plugins) {
            if (defined('FS_DISABLE_ADD_PLUGINS')) {
                $this->disable_add_plugins = FS_DISABLE_ADD_PLUGINS;
            }

            if (defined('FS_DISABLE_RM_PLUGINS')) {
                $this->disable_rm_plugins = FS_DISABLE_RM_PLUGINS;
            }
        }

        if (file_exists(FS_FOLDER . '/VERSION')) {
            $raw_version = file_get_contents(FS_FOLDER . '/VERSION');
            $this->version = trim($raw_version);
            if (defined('FS_DEBUG') && FS_DEBUG) {
                error_log("Debug fs_plugin_manager: Read VERSION file. Content: '$raw_version', Result: '{$this->version}'");
            }
        } elseif (class_exists('FSFramework\\Core\\Kernel')) {
            $this->version = (string) \FSFramework\Core\Kernel::version();
        }
    }

    /**
     * Log plugin operations for security auditing.
     *
     * @param string $action Action performed (enable, disable, install, remove, download, etc.)
     * @param string $pluginName Name of the plugin
     * @param array $context Additional context data
     */
    protected function auditLog(string $action, string $pluginName, array $context = []): void
    {
        $logEntry = [
            'timestamp' => date('c'),
            'action' => $action,
            'plugin' => $pluginName,
            'user' => $_SESSION['user']['nick'] ?? 'system',
            'ip' => $_SERVER['REMOTE_ADDR'] ?? 'cli',
            'framework_version' => $this->version,
            'context' => $context,
        ];

        // Audit log always lands in a stable, gitignored location under tmp/audit/.
        // Do NOT use FS_TMP_NAME here: that constant holds a per-session random
        // token, and writing the audit under it scatters plugin_audit.log across
        // sibling folders of tmp/ (e.g. the project root) on every rotation.
        $logDir = FS_FOLDER . self::AUDIT_LOG_DIR;
        if (!is_dir($logDir) && !mkdir($logDir, 0750, true) && !is_dir($logDir)) {
            error_log('fs_plugin_manager: Cannot create audit log directory: ' . $logDir);
            return;
        }

        $logFile = $logDir . DIRECTORY_SEPARATOR . self::AUDIT_LOG_FILE;
        $payload = json_encode($logEntry);
        if ($payload === false || json_last_error() !== JSON_ERROR_NONE) {
            error_log(
                'fs_plugin_manager: JSON encode failed for audit log: '
                . json_last_error_msg()
            );

            return;
        }

        if (file_put_contents($logFile, $payload . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log('fs_plugin_manager: Cannot write audit log file: ' . $logFile);
            return;
        }

        if (defined('FS_DEBUG') && FS_DEBUG) {
            // The plugin name can come from an uploaded ZIP: escape control
            // characters so it cannot forge extra log entries.
            error_log('Plugin audit: ' . addcslashes($action . ' on ' . $pluginName, "\0..\37\177"));
        }
    }

    private function pluginsPath($pluginName = '')
    {
        return FS_FOLDER . self::PLUGINS_PATH . $pluginName;
    }

    public function disable($plugin_name)
    {
        if (!in_array($plugin_name, $this->enabled())) {
            return true;
        }

        foreach ($GLOBALS['plugins'] as $i => $value) {
            if ($value == $plugin_name) {
                unset($GLOBALS['plugins'][$i]);
                break;
            }
        }

        if ($this->save()) {
            $this->core_log->new_message('Plugin <b>' . $plugin_name . '</b> desactivado correctamente.');
            $this->core_log->save('Plugin ' . $plugin_name . ' desactivado correctamente.', 'msg');
            $this->auditLog('disable', $plugin_name, ['success' => true]);
        } else {
            $this->core_log->new_error('Imposible desactivar el plugin <b>' . $plugin_name . '</b>.');
            $this->auditLog('disable', $plugin_name, ['success' => false, 'reason' => 'save_failed']);
            return false;
        }

        $this->disable_unused_pages();

        foreach ($this->installed() as $plug) {
            if (in_array($plug['name'], $GLOBALS['plugins']) && in_array($plugin_name, $plug['require'])) {
                $this->disable($plug['name']);
            }
        }

        $this->disable_support_dependents($plugin_name);

        $this->clean_cache();
        return true;
    }

    private function disable_support_dependents($plugin_name)
    {
        $validator_class = null;

        if ($plugin_name === 'legacy_support') {
            $validator_class = 'FSFramework\\Plugins\\legacy_support\\VersionValidator';
            $validator_file = $this->pluginsPath('legacy_support/VersionValidator.php');
        } elseif ($plugin_name === 'facturascripts_support') {
            $validator_class = 'FSFramework\\Plugins\\facturascripts_support\\VersionValidator';
            $validator_file = $this->pluginsPath('facturascripts_support/VersionValidator.php');
        } else {
            return;
        }

        if (!class_exists($validator_class) && file_exists($validator_file)) {
            require_once $validator_file;
        }

        if (!class_exists($validator_class) || !method_exists($validator_class, 'getDependentPlugins')) {
            return;
        }

        $dependents = $validator_class::getDependentPlugins();

        foreach ($dependents as $dependent_plugin) {
            if (in_array($dependent_plugin, $GLOBALS['plugins'])) {
                $this->core_log->new_message('Desactivando <b>' . $dependent_plugin . '</b> porque depende de <b>' . $plugin_name . '</b>.');
                $this->disable($dependent_plugin);
            }
        }
    }

    public function disabled()
    {
        $disabled = [];
        if (defined('FS_DISABLED_PLUGINS')) {
            foreach (explode(',', FS_DISABLED_PLUGINS) as $aux) {
                $disabled[] = $aux;
            }
        }

        return $disabled;
    }

    public function enable($plugin_name)
    {
        return $this->getEnableOrchestrator()->enable((string) $plugin_name);
    }

    /**
     * @return array{
     *     success: bool,
     *     target: string,
     *     plan: list<string>,
     *     missing: list<string>,
     *     pending_activation: list<string>,
     *     errors: list<string>
     * }
     */
    public function inspectPluginActivation(string $plugin_name): array
    {
        return $this->getEnableOrchestrator()->inspectActivation((string) $plugin_name);
    }

    public function downloadPluginFromCatalog(string $plugin_name): bool
    {
        return $this->getEnableOrchestrator()->downloadPlugin((string) $plugin_name);
    }

    public function enablePluginCascadeStep(string $target_plugin, string $plugin_to_enable): bool
    {
        return $this->getEnableOrchestrator()->enablePluginStep((string) $target_plugin, (string) $plugin_to_enable);
    }

    /**
     * @return list<string>
     */
    public function getPluginActivationErrors(): array
    {
        return $this->core_log->get_errors();
    }

    /**
     * Activa un plugin sin resolver dependencias (uso interno del orquestador).
     */
    public function enableWithoutDependencyResolution($plugin_name, $runWizard = true)
    {
        $this->lastEnableWizard = null;

        if (in_array($plugin_name, $GLOBALS['plugins'])) {
            $this->core_log->new_message('Plugin <b>' . $plugin_name . '</b> ya activado.');
            return true;
        }

        $name = $this->rename_plugin($plugin_name);

        $wizard = FALSE;
        foreach ($this->installed() as $pitem) {
            if ($pitem['name'] != $name) {
                continue;
            }

            $wizard = $pitem['wizard'];
            break;
        }

        /// Añadimos el plugin al final de la lista para respetar el orden de dependencias
        /// Los plugins dependientes deben cargarse después de sus dependencias
        $GLOBALS['plugins'][] = $name;
        if (!$this->save()) {
            $this->core_log->new_error('Imposible activar el plugin <b>' . $name . '</b>.');
            $this->auditLog('enable', $name, ['success' => false, 'reason' => 'save_failed']);
            return false;
        }

        if (class_exists('fs_model_autoloader', false)) {
            fs_model_autoloader::refreshModelDirs();
        }

        require_all_models();

        $schemaResult = $this->applyPluginSchemaUpdates($name);
        if (!$schemaResult['success']) {
            $this->rollbackPluginActivation($name, $schemaResult['errors']);

            return false;
        }

        if ($wizard && $runWizard) {
            $this->lastEnableWizard = $wizard;
            $this->core_log->new_advice('Ya puedes <a href="index.php?page=' . $wizard . '">configurar el plugin</a>.');

            if (!$this->isAjaxRequest()) {
                $this->emitRedirect('index.php?page=' . $wizard);
            }

            $this->auditLog('enable', $name, ['success' => true, 'wizard' => $wizard]);
            $this->clean_cache();

            return true;
        } elseif ($wizard) {
            $this->core_log->new_advice('Ya puedes <a href="index.php?page=' . $wizard . '">configurar el plugin</a>.');
        }

        $this->core_log->new_message('Plugin <b>' . $name . '</b> activado correctamente.');
        $this->core_log->save('Plugin ' . $name . ' activado correctamente.', 'msg');
        $this->auditLog('enable', $name, ['success' => true]);
        $this->clean_cache();
        return true;
    }

    /**
     * Returns the wizard page name from the last successful activation,
     * or null when the plugin had no wizard or runWizard was false.
     */
    public function getLastEnableWizard(): ?string
    {
        return $this->lastEnableWizard;
    }

    /**
     * Detects whether the current request is AJAX.
     * Checks X-Requested-With header and/or ajax parameter,
     * without coupling to jQuery or any specific JS framework.
     */
    protected function isAjaxRequest(): bool
    {
        try {
            $request = \FSFramework\Core\Kernel::request();

            return $request->isXmlHttpRequest()
                || $request->query->has('ajax')
                || $request->request->has('ajax');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Sends a Location header. Extracted for testability — tests override
     * this to capture redirect calls without emitting real headers.
     */
    protected function emitRedirect(string $url): void
    {
        header('Location: ' . $url);
    }

    public function resolvePluginName($plugin_name): string
    {
        return $this->rename_plugin($plugin_name);
    }

    public function logPluginError(string $message): void
    {
        $this->core_log->new_error($message);
    }

    private function getEnableOrchestrator(): \FSFramework\Core\Plugin\PluginEnableOrchestrator
    {
        static $orchestrator = null;
        if ($orchestrator === null) {
            $orchestrator = new \FSFramework\Core\Plugin\PluginEnableOrchestrator($this);
        }

        return $orchestrator;
    }

    public function enabled()
    {
        return $GLOBALS['plugins'];
    }

    /**
     * Check if a specific plugin is enabled.
     * 
     * @param string $pluginName The plugin name to check.
     * @return bool True if the plugin is enabled, false otherwise.
     */
    public function is_plugin_enabled($pluginName)
    {
        return in_array($pluginName, $this->enabled());
    }

    public function install($path, $name, $create_backup = false)
    {
        if ($this->disable_add_plugins) {
            $this->core_log->new_error('La subida de plugins está desactivada. Contacta con tu proveedor de hosting.');
            $this->auditLog('install', $name ?? 'unknown', ['success' => false, 'reason' => 'plugins_disabled']);
            return false;
        }

        $extracted = $this->extractUploadedPluginArchive($path, $name);
        if ($extracted === null) {
            return false;
        }

        ['temp_dir' => $temp_dir, 'plugin_folder_name' => $plugin_folder_name, 'plugin_name' => $plugin_name] = $extracted;
        $was_update = file_exists(FS_FOLDER . self::PLUGINS_PATH . $plugin_name);

        if ($create_backup && $was_update && !$this->create_backup($plugin_name)) {
            fs_file_manager::del_tree($temp_dir);
            $this->auditLog('install', $plugin_name, ['success' => false, 'reason' => 'backup_failed']);
            return false;
        }

        if (!$this->moveExtractedPlugin($temp_dir, $plugin_folder_name, $plugin_name)) {
            return false;
        }

        if ($was_update && !$this->applySchemaUpdatesOrRollback($plugin_name, $create_backup)) {
            return false;
        }

        $this->core_log->new_message('Plugin <b>' . $plugin_name . '</b> añadido correctamente. Ya puede activarlo.');
        $this->auditLog('install', $plugin_name, [
            'success' => true,
            'was_update' => $was_update,
            'backup_created' => $create_backup && $was_update,
        ]);
        $this->clean_cache();

        return $plugin_name;
    }

    /**
     * @return array{temp_dir: string, plugin_folder_name: string, plugin_name: string}|null
     */
    private function extractUploadedPluginArchive(string $path, ?string $name): ?array
    {
        $temp_dir = FS_FOLDER . self::TMP_PLUGIN_UPLOAD_PATH;
        if (!$this->clearAndEnsureDirectory($temp_dir)) {
            $this->auditLog('install', $name ?? 'unknown', ['success' => false, 'reason' => 'temp_dir_failed']);
            return null;
        }

        if (!fs_file_manager::extract_zip_safe($path, $temp_dir)) {
            $this->core_log->new_error('Error al extraer el archivo ZIP.');
            $this->auditLog('install', $name ?? 'unknown', ['success' => false, 'reason' => 'zip_extraction_failed']);
            return null;
        }

        $plugin_folder_name = $this->getFirstDirectoryFromPath($temp_dir);
        if (empty($plugin_folder_name)) {
            fs_file_manager::del_tree($temp_dir);
            $this->core_log->new_error('El archivo ZIP no contiene ninguna carpeta de plugin válida.');
            $this->auditLog('install', $name ?? 'unknown', ['success' => false, 'reason' => 'invalid_zip_structure']);
            return null;
        }

        return [
            'temp_dir' => $temp_dir,
            'plugin_folder_name' => $plugin_folder_name,
            'plugin_name' => $this->rename_plugin($plugin_folder_name, $temp_dir),
        ];
    }

    private function moveExtractedPlugin(string $temp_dir, string $plugin_folder_name, string $plugin_name): bool
    {
        $source = $temp_dir . $plugin_folder_name;
        $destination = FS_FOLDER . self::PLUGINS_PATH . $plugin_name;
        $backup = null;

        if (file_exists($destination)) {
            $backup = $destination . '_move_' . bin2hex(random_bytes(4));
            if (!rename($destination, $backup)) {
                fs_file_manager::del_tree($temp_dir);
                $this->core_log->new_error('Error al respaldar el plugin existente.');
                $this->auditLog('install', $plugin_name, ['success' => false, 'reason' => 'backup_move_failed']);

                return false;
            }
        }

        if (rename($source, $destination)) {
            if ($backup !== null && file_exists($backup)) {
                fs_file_manager::del_tree($backup);
            }
            fs_file_manager::del_tree($temp_dir);

            return true;
        }

        if ($backup !== null && file_exists($backup)) {
            if (file_exists($destination)) {
                fs_file_manager::del_tree($destination);
            }
            rename($backup, $destination);
        }

        fs_file_manager::del_tree($temp_dir);
        $this->core_log->new_error('Error al mover el plugin a la carpeta de plugins.');
        $this->auditLog('install', $plugin_name, ['success' => false, 'reason' => 'move_failed']);

        return false;
    }

    private function applySchemaUpdatesOrRollback(string $plugin_name, bool $create_backup): bool
    {
        $schemaResult = $this->applyPluginSchemaUpdates($plugin_name);
        if ($schemaResult['success']) {
            return true;
        }

        if ($create_backup) {
            $this->restore_backup($plugin_name);
        }

        foreach ($schemaResult['errors'] as $error) {
            $this->core_log->new_error('Error de esquema en <b>' . $plugin_name . '</b>: ' . $error);
        }

        $this->core_log->new_error(
            'La actualización del plugin <b>' . $plugin_name . '</b> falló al sincronizar el esquema.'
        );
        $this->auditLog('install', $plugin_name, [
            'success' => false,
            'reason' => 'schema_sync_failed',
            'errors' => $schemaResult['errors'],
        ]);
        $this->clean_cache();

        return false;
    }

    public function installed()
    {
        $plugins = [];
        $disabled = $this->disabled();

        foreach (fs_file_manager::scan_folder(FS_FOLDER . '/plugins') as $file_name) {
            // Filtrar carpetas que terminen en _back
            if (
                !is_dir(FS_FOLDER . self::PLUGINS_PATH . $file_name) ||
                in_array($file_name, $disabled) ||
                substr($file_name, -5) === '_back'
            ) {
                continue;
            }

            $plugin_data = $this->get_plugin_data($file_name);
            // Agregar flag has_backup si existe versión backup
            $plugin_data['has_backup'] = $this->has_backup($file_name);
            $plugins[] = $plugin_data;
        }

        return $plugins;
    }

    public function remove($plugin_name)
    {
        if ($this->disable_rm_plugins) {
            $this->core_log->new_error('No tienes permiso para eliminar plugins.');
            $this->auditLog('remove', $plugin_name, ['success' => false, 'reason' => 'removal_disabled']);
            return false;
        }

        // '', '.' y '..' harían que del_tree() borrara plugins/ o la instalación entera.
        if (in_array($plugin_name, ['', '.', '..'], true) || strpbrk($plugin_name, "/\\\0") !== false) {
            $this->core_log->new_error('Nombre de plugin no válido.');
            $this->auditLog('remove', $plugin_name, ['success' => false, 'reason' => 'invalid_name']);
            return false;
        }

        if (!is_writable(FS_FOLDER . self::PLUGINS_PATH . $plugin_name)) {
            $this->core_log->new_error(self::ERR_NO_WRITE_PERMS . $plugin_name);
            $this->auditLog('remove', $plugin_name, ['success' => false, 'reason' => 'no_write_permission']);
            return false;
        }

        if (fs_file_manager::del_tree(FS_FOLDER . self::PLUGINS_PATH . $plugin_name)) {
            $this->core_log->new_message('Plugin ' . $plugin_name . ' eliminado correctamente.');
            $this->core_log->save('Plugin ' . $plugin_name . ' eliminado correctamente.');
            $this->auditLog('remove', $plugin_name, ['success' => true]);
            $this->clean_cache();
            return true;
        }

        $this->core_log->new_error('Imposible eliminar el plugin ' . $plugin_name);
        $this->auditLog('remove', $plugin_name, ['success' => false, 'reason' => 'del_tree_failed']);
        return false;
    }

    /**
     * Ejecuta migraciones del plugin y sincroniza tablas XML con la BD.
     * Seguro llamar tras instalar/actualizar un plugin, incluso si ya está activo.
     *
     * @return array{success: bool, changes: list<string>, errors: list<string>}
     */
    public function applyPluginSchemaUpdates(string $plugin_name): array
    {
        $name = $this->rename_plugin($plugin_name);

        $synchronizer = new \FSFramework\Core\Plugin\PluginSchemaSynchronizer();
        $result = $synchronizer->synchronize($name, FS_FOLDER . self::PLUGINS_PATH);

        if (class_exists('fs_model_autoloader', false)) {
            fs_model_autoloader::refreshModelDirs();
        }

        if ($result['success'] && $this->is_plugin_enabled($name)) {
            $this->enable_plugin_controllers($name);
        }

        $this->clean_cache();

        return $result;
    }

    /**
     * @param list<string> $errors
     */
    private function rollbackPluginActivation(string $name, array $errors): void
    {
        $key = array_search($name, $GLOBALS['plugins'], true);
        if ($key !== false) {
            unset($GLOBALS['plugins'][$key]);
            $GLOBALS['plugins'] = array_values($GLOBALS['plugins']);
        }

        if (!$this->save()) {
            $this->core_log->new_error('Imposible revertir la activación del plugin <b>' . $name . '</b>.');
        }

        if (class_exists('fs_model_autoloader', false)) {
            fs_model_autoloader::refreshModelDirs();
        }

        foreach ($errors as $error) {
            $this->core_log->new_error('Error de esquema en <b>' . $name . '</b>: ' . $error);
        }

        $this->core_log->new_error(
            'Imposible activar el plugin <b>' . $name . '</b>: falló la sincronización del esquema.'
        );
        $this->auditLog('enable', $name, [
            'success' => false,
            'reason' => 'schema_sync_failed',
            'errors' => $errors,
        ]);
        $this->clean_cache();
    }

    protected function clean_cache()
    {
        $this->cache->clean();
        // Twig también: con FS_TWIG_AUTO_RELOAD=false la caché compilada no
        // detecta por sí sola las plantillas del plugin activado o actualizado.
        fs_file_manager::clear_all_template_cache();
    }

    /**
     * Elimina entradas de fs_pages cuyo controlador ya no existe
     * (plugin desactivado, fichero eliminado, etc.).
     */
    public function cleanupOrphanPages(): void
    {
        if (!function_exists('fs_page_has_controller')) {
            require_once FS_FOLDER . '/base/fs_functions.php';
        }

        $eliminadas = [];
        $page_model = new fs_page();
        foreach ($page_model->all() as $page) {
            if (!is_string($page->name) || $page->name === '') {
                continue;
            }

            if (fs_page_has_controller($page->name)) {
                continue;
            }

            if ($page->delete()) {
                $eliminadas[] = $page->name;
            }
        }

        if (!empty($eliminadas)) {
            $this->core_log->new_message('Se han eliminado automáticamente las siguientes páginas: ' . implode(', ', $eliminadas));
        }
    }

    private function disable_unused_pages()
    {
        $this->cleanupOrphanPages();
    }

    private function saveControllerPage($controller, $pageName, $errorPrefix)
    {
        if (isset($controller->page) && $controller->page instanceof fs_page) {
            if (!$controller->page->save()) {
                $this->core_log->new_error($errorPrefix . $pageName);
            }

            return;
        }

        $page = new fs_page();
        $page->name = $pageName;
        $page->title = $pageName;
        $page->folder = 'new';
        if (!$page->save()) {
            $this->core_log->new_error('Imposible guardar la página moderna básica ' . $pageName);
        }
    }

    private function enableLegacyControllers($plugin_name, array &$page_list)
    {
        if (!file_exists($this->pluginsPath($plugin_name . '/controller'))) {
            return;
        }

        \fs_controller::setRegisteringPluginPages(true);
        try {
            foreach (fs_file_manager::scan_files($this->pluginsPath($plugin_name . '/controller'), 'php') as $f) {
                $page_name = substr($f, 0, -4);
                require_once $this->pluginsPath($plugin_name . self::CONTROLLER_PATH . $f);

                if (!class_exists($page_name)) {
                    continue;
                }

                $page_list[] = $page_name;
                $new_fsc = new $page_name();
                if (!$new_fsc->page->save()) {
                    $this->core_log->new_error('Imposible guardar la página ' . $page_name);
                }
                unset($new_fsc);
            }
        } finally {
            \fs_controller::setRegisteringPluginPages(false);
        }
    }

    private function enableModernControllers($plugin_name, array &$page_list)
    {
        if (!file_exists($this->pluginsPath($plugin_name . '/Controller'))) {
            return;
        }

        foreach (fs_file_manager::scan_files($this->pluginsPath($plugin_name . '/Controller'), 'php') as $f) {
            $this->registerModernControllerPage($plugin_name, $f, $page_list);
        }
    }

    private function registerModernControllerPage(string $plugin_name, string $controllerFile, array &$page_list): void
    {
        $short_name = substr($controllerFile, 0, -4);
        if (!fs_is_modern_controller_basename($short_name)) {
            return;
        }

        $full_class = "FSFramework\\Plugins\\$plugin_name\\Controller\\$short_name";

        if (fs_is_route_controller($full_class)) {
            $this->deleteStalePage($short_name);

            return;
        }

        if (!fs_is_modern_page_controller($full_class)) {
            return;
        }

        $page_name = fs_detect_controller_page_name($full_class, $short_name);
        if ($page_name === null) {
            $this->deleteStalePage($short_name);

            return;
        }

        $page_list[] = $page_name;
        \fs_controller::setRegisteringPluginPages(true);
        try {
            $new_fsc = new $full_class();
            $this->saveControllerPage($new_fsc, $page_name, 'Imposible guardar la página moderna ');
            unset($new_fsc);
        } finally {
            \fs_controller::setRegisteringPluginPages(false);
        }
    }

    private function deleteStalePage(string $pageName): void
    {
        $stalePage = new fs_page();
        $stale = $stalePage->get($pageName);
        if ($stale) {
            $stale->delete();
        }
    }

    private function enable_plugin_controllers($plugin_name)
    {
        /// cargamos el archivo functions.php
        if (file_exists($this->pluginsPath($plugin_name . '/functions.php'))) {
            require_once $this->pluginsPath($plugin_name . '/functions.php');
        }

        $page_list = [];
        $this->enableLegacyControllers($plugin_name, $page_list);
        $this->enableModernControllers($plugin_name, $page_list);

        if (!empty($page_list)) {
            $this->core_log->new_message('Se han activado automáticamente las siguientes páginas: ' . implode(', ', $page_list) . '.');
        }
    }

    private function loadPluginIni($plugin_name, &$isFsFrameworkIni)
    {
        $isFsFrameworkIni = false;
        $fsframework_ini = $this->pluginsPath($plugin_name . '/fsframework.ini');
        $facturascripts_ini = $this->pluginsPath($plugin_name . '/facturascripts.ini');

        if (file_exists($fsframework_ini)) {
            $isFsFrameworkIni = true;
            return parse_ini_file($fsframework_ini);
        }

        if (file_exists($facturascripts_ini)) {
            return parse_ini_file($facturascripts_ini);
        }

        return false;
    }

    private function applyFs2025PluginCompatibility(array &$plugin)
    {
        if (!in_array('facturascripts_support', $GLOBALS['plugins'])) {
            $plugin['compatible'] = false;
            $plugin['requires_support'] = ['facturascripts_support'];
            $plugin['error_msg'] = 'Plugin de FacturaScripts 2025. Requiere activar el plugin <b>facturascripts_support</b> primero.';
            return;
        }

        $plugin['compatible'] = $this->validate_fs2025_compatibility($plugin['min_version']);
        $plugin['legacy_warning'] = true;
        if ($plugin['compatible']) {
            $plugin['error_msg'] = 'Plugin de FacturaScripts 2025. Aunque se ha mantenido la compatibilidad, no se garantiza al 100%. Se recomienda probarlo en un entorno de pruebas antes de usarlo en producción.';
            return;
        }

        $plugin['error_msg'] = 'Requiere FacturaScripts ' . htmlspecialchars((string) $plugin['min_version'], ENT_QUOTES, 'UTF-8') . '. Versión soportada insuficiente.';
    }

    private function applyFs2017PluginCompatibility(array &$plugin)
    {
        $has_legacy_support = in_array('legacy_support', $GLOBALS['plugins']);
        $has_business_data = in_array('business_data', $GLOBALS['plugins']);

        if (!$has_legacy_support || !$has_business_data) {
            $plugin['compatible'] = false;
            $missing_plugins = [];
            if (!$has_legacy_support) {
                $missing_plugins[] = 'legacy_support';
            }
            if (!$has_business_data) {
                $missing_plugins[] = 'business_data';
            }
            $plugin['requires_support'] = $missing_plugins;
            $plugin['error_msg'] = 'Plugin de FacturaScripts 2017. Requiere activar los plugins <b>legacy_support</b> y <b>business_data</b> (en ese orden) primero.';
            return;
        }

        $plugin['compatible'] = $this->validate_fs2017_compatibility($plugin['min_version']);
        $plugin['legacy_warning'] = true;

        if ($plugin['compatible']) {
            $plugin['error_msg'] = 'Plugin de FacturaScripts 2017 (arquitectura antigua). Aunque se ha mantenido la compatibilidad, no se garantiza al 100%. Se recomienda probarlo en un entorno de pruebas antes de usarlo en producción.';
            return;
        }

        $plugin['error_msg'] = 'Requiere FacturaScripts ' . htmlspecialchars((string) $plugin['min_version'], ENT_QUOTES, 'UTF-8') . '. Versión soportada insuficiente.';
    }

    private function applyPluginCompatibility(array &$plugin, $isFsFrameworkIni)
    {
        if ($isFsFrameworkIni) {
            $compatible = version_compare($this->version, $plugin['min_version'], '>=');
            if ($compatible && !empty($plugin['max_version'])) {
                $compatible = version_compare($this->version, (string) $plugin['max_version'], '<=');
                if (!$compatible) {
                    $plugin['error_msg'] = 'Compatible hasta FSFramework ' . htmlspecialchars((string) $plugin['max_version'], ENT_QUOTES, 'UTF-8');
                }
            } elseif (!$compatible) {
                $plugin['error_msg'] = 'Requiere FSFramework ' . htmlspecialchars((string) $plugin['min_version'], ENT_QUOTES, 'UTF-8');
            }

            $plugin['compatible'] = $compatible;

            return;
        }

        if (version_compare($plugin['min_version'], '2025', '>=')) {
            $this->applyFs2025PluginCompatibility($plugin);
            return;
        }

        $this->applyFs2017PluginCompatibility($plugin);
    }

    private function get_plugin_data($plugin_name)
    {
        $plugin = [
            'compatible' => FALSE,
            'description' => 'Sin descripción.',
            'download2_url' => '',
            'enabled' => FALSE,
            'error_msg' => 'Falta archivo de configuración del plugin',
            'idplugin' => NULL,
            'min_version' => $this->version,
            'max_version' => '',
            'name' => $plugin_name,
            'prioridad' => '-',
            'require' => [],
            'update_url' => '',
            'version' => 1,
            'version_url' => '',
            'wizard' => FALSE,
            'legacy_warning' => FALSE,
        ];

        $isFsFrameworkIni = false;
        $ini_file = $this->loadPluginIni($plugin_name, $isFsFrameworkIni);
        if (false === $ini_file) {
            return $plugin;
        }

        $plugin['error_msg'] = '';

        foreach (['description', 'idplugin', 'min_version', 'max_version', 'update_url', 'version', 'version_url', 'wizard'] as $field) {
            if (isset($ini_file[$field])) {
                $plugin[$field] = $ini_file[$field];
            }
        }

        $plugin['enabled'] = in_array($plugin_name, $this->enabled());
        $plugin['version'] = fs_normalize_plugin_version((string) $plugin['version']);
        $plugin['min_version'] = (string) $plugin['min_version'];
        $plugin['max_version'] = (string) $plugin['max_version'];

        $this->applyPluginCompatibility($plugin, $isFsFrameworkIni);

        if (file_exists($this->pluginsPath($plugin_name . '/description'))) {
            $plugin['description'] = file_get_contents($this->pluginsPath($plugin_name . '/description'));
        }

        $plugin['description'] = self::descriptionToText((string) $plugin['description']);

        if (isset($ini_file['require']) && $ini_file['require'] != '') {
            $plugin['require'] = array_map('trim', explode(',', $ini_file['require']));
        }

        if ($plugin['enabled']) {
            foreach (array_reverse($this->enabled()) as $i => $value) {
                if ($value == $plugin_name) {
                    $plugin['prioridad'] = $i;
                    break;
                }
            }
        }

        return $plugin;
    }

    /**
     * Las descripciones de plugins antiguos traen HTML (<br/>, <b>, &gt;).
     * Se devuelven como texto plano con saltos de línea: las vistas lo escapan.
     */
    private static function descriptionToText(string $description): string
    {
        $text = preg_replace('/\s+/', ' ', $description) ?? $description;
        $text = preg_replace('#\s*(?:<br\s*/?>|</p>)\s*#i', "\n", $text) ?? $text;

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function rename_plugin($name, $base_path = null)
    {
        $current_name = basename((string) $name);
        $new_name = $this->normalize_plugin_name($current_name);

        if ($new_name === $current_name) {
            return $new_name;
        }

        $target_base = $base_path !== null
            ? rtrim((string) $base_path, '/') . '/'
            : FS_FOLDER . self::PLUGINS_PATH;

        if (is_dir($target_base . $current_name) && !rename($target_base . $current_name, $target_base . $new_name)) {
            $this->core_log->new_error('Error al renombrar el plugin.');
            return $current_name;
        }

        return $new_name;
    }

    private function normalize_plugin_name($name)
    {
        $normalized = basename((string) $name);
        $normalized = preg_replace('/-(master|main)$/i', '', $normalized);

        return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $normalized);
    }

    protected function save()
    {
        if (empty($GLOBALS['plugins'])) {
            return unlink(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'enabled_plugins.list');
        }

        $string = implode(',', $GLOBALS['plugins']);
        if (false === file_put_contents(FS_FOLDER . '/tmp/' . FS_TMP_NAME . 'enabled_plugins.list', $string)) {
            return false;
        }

        return true;
    }

    /**
     * Verifica si existe un backup para un plugin
     *
     * @param string $plugin_name
     * @return bool
     */
    public function has_backup($plugin_name)
    {
        return file_exists(FS_FOLDER . self::PLUGINS_PATH . $plugin_name . '_back') &&
            is_dir(FS_FOLDER . self::PLUGINS_PATH . $plugin_name . '_back');
    }

    /**
     * Crea un backup del plugin actual
     *
     * @param string $plugin_name
     * @return bool
     */
    public function create_backup($plugin_name)
    {
        $plugin_name = $this->normalize_plugin_name($plugin_name);
        $plugin_path = FS_FOLDER . self::PLUGINS_PATH . $plugin_name;
        $backup_path = FS_FOLDER . self::PLUGINS_PATH . $plugin_name . '_back';

        if (!file_exists($plugin_path) || !is_dir($plugin_path)) {
            $this->core_log->new_error('El plugin ' . $plugin_name . ' no existe.');
            return false;
        }

        if (!is_writable(FS_FOLDER . self::PLUGINS_PATH)) {
            $this->core_log->new_error(self::ERR_NO_WRITE_PERMS);
            return false;
        }

        // Si ya existe un backup, eliminarlo
        if ($this->has_backup($plugin_name)) {
            if (!fs_file_manager::del_tree($backup_path)) {
                $this->core_log->new_error('Error al eliminar el backup anterior de ' . $plugin_name);
                return false;
            }
        }

        // Crear el backup copiando la carpeta
        if (!fs_file_manager::recurse_copy($plugin_path, $backup_path)) {
            $this->core_log->new_error('Error al crear el backup de ' . $plugin_name);
            return false;
        }

        $this->core_log->new_message('Backup del plugin <b>' . $plugin_name . '</b> creado correctamente.');
        return true;
    }

    /**
     * Restaura un plugin desde su backup
     *
     * @param string $plugin_name
     * @return bool
     */
    public function restore_backup($plugin_name)
    {
        $plugin_path = FS_FOLDER . self::PLUGINS_PATH . $plugin_name;
        $backup_path = FS_FOLDER . self::PLUGINS_PATH . $plugin_name . '_back';

        if (!$this->has_backup($plugin_name)) {
            $this->core_log->new_error('No existe backup para el plugin ' . $plugin_name);
            return false;
        }

        if (!is_writable(FS_FOLDER . self::PLUGINS_PATH)) {
            $this->core_log->new_error(self::ERR_NO_WRITE_PERMS);
            return false;
        }

        // Eliminar el plugin actual
        if (file_exists($plugin_path)) {
            if (!fs_file_manager::del_tree($plugin_path)) {
                $this->core_log->new_error('Error al eliminar el plugin actual ' . $plugin_name);
                return false;
            }
        }

        // Renombrar el backup como el plugin principal
        if (!rename($backup_path, $plugin_path)) {
            $this->core_log->new_error('Error al restaurar el backup de ' . $plugin_name);
            return false;
        }

        $this->core_log->new_message('Plugin <b>' . $plugin_name . '</b> restaurado correctamente desde el backup.');
        $this->clean_cache();
        return true;
    }

    /**
     * Verifica si un plugin existe y obtiene su información
     *
     * @param string $plugin_name
     * @return array|false Array con info del plugin o false si no existe
     */
    public function check_plugin_exists($plugin_name)
    {
        $plugin_path = FS_FOLDER . self::PLUGINS_PATH . $plugin_name;

        if (!file_exists($plugin_path) || !is_dir($plugin_path)) {
            return false;
        }

        $plugin_data = $this->get_plugin_data($plugin_name);
        $plugin_data['has_backup'] = $this->has_backup($plugin_name);

        return $plugin_data;
    }

    /**
     * Detecta el nombre del plugin desde un archivo ZIP
     *
     * @param string $zip_path Ruta al archivo ZIP
     * @return array|false Array con 'name' y 'version' o false si hay error
     */
    public function detect_plugin_from_zip($zip_path)
    {
        // Crear carpeta temporal
        $temp_dir = FS_FOLDER . self::TMP_PLUGIN_DETECT_PATH;
        $this->clearAndEnsureDirectory($temp_dir);

        if (!fs_file_manager::extract_zip_safe($zip_path, $temp_dir)) {
            return false;
        }

        // Detectar carpeta del plugin
        $plugin_folder = $this->getFirstDirectoryFromPath($temp_dir);

        if (!$plugin_folder) {
            fs_file_manager::del_tree($temp_dir);
            return false;
        }

        $plugin_name = $this->normalize_plugin_name($plugin_folder);

        // Intentar leer la versión del archivo ini
        $version = '1.0.0';
        $fsframework_ini = $temp_dir . $plugin_folder . '/fsframework.ini';
        $facturascripts_ini = $temp_dir . $plugin_folder . '/facturascripts.ini';

        if (file_exists($fsframework_ini)) {
            $ini_data = parse_ini_file($fsframework_ini);
            if (isset($ini_data['version'])) {
                $version = fs_normalize_plugin_version($ini_data['version']);
            }
        } elseif (file_exists($facturascripts_ini)) {
            $ini_data = parse_ini_file($facturascripts_ini);
            if (isset($ini_data['version'])) {
                $version = fs_normalize_plugin_version($ini_data['version']);
            }
        }

        // Limpiar carpeta temporal
        fs_file_manager::del_tree($temp_dir);

        return [
            'name' => $plugin_name,
            'version' => $version
        ];
    }

    /**
     * Valida la compatibilidad de un plugin FS2017 delegando al plugin legacy_support.
     * 
     * @param string $min_version Versión mínima requerida por el plugin
     * @return bool True si es compatible, false en caso contrario
     */
    private function validate_fs2017_compatibility($min_version)
    {
        // Intentar usar el validador del plugin legacy_support
        $validator_class = 'FSFramework\\Plugins\\legacy_support\\VersionValidator';
        if (class_exists($validator_class)) {
            return $validator_class::isCompatible((float) $min_version);
        }

        // Fallback: cargar el archivo directamente si el autoloader no lo ha cargado
        $validator_file = FS_FOLDER . '/plugins/legacy_support/VersionValidator.php';
        if (file_exists($validator_file)) {
            require_once $validator_file;
            if (class_exists($validator_class)) {
                return $validator_class::isCompatible((float) $min_version);
            }
        }

        // Si no existe el validador, intentar leer VERSION-FS2017 del plugin
        $version_file = FS_FOLDER . '/plugins/legacy_support/VERSION-FS2017';
        if (file_exists($version_file)) {
            $version = trim(file_get_contents($version_file));
            return version_compare($version, $min_version, '>=');
        }

        // Fallback final: asumir compatible si el plugin de soporte está activo
        return true;
    }

    /**
     * Valida la compatibilidad de un plugin FS2025 delegando al plugin facturascripts_support.
     * 
     * @param string $min_version Versión mínima requerida por el plugin
     * @return bool True si es compatible, false en caso contrario
     */
    private function validate_fs2025_compatibility($min_version)
    {
        // Intentar usar el validador del plugin facturascripts_support
        $validator_class = 'FSFramework\\Plugins\\facturascripts_support\\VersionValidator';
        if (class_exists($validator_class)) {
            return $validator_class::isCompatible($min_version);
        }

        // Fallback: cargar el archivo directamente si el autoloader no lo ha cargado
        $validator_file = FS_FOLDER . '/plugins/facturascripts_support/VersionValidator.php';
        if (file_exists($validator_file)) {
            require_once $validator_file;
            if (class_exists($validator_class)) {
                return $validator_class::isCompatible($min_version);
            }
        }

        // Si no existe el validador, intentar leer VERSION-FS2025 del plugin
        $version_file = FS_FOLDER . '/plugins/facturascripts_support/VERSION-FS2025';
        if (file_exists($version_file)) {
            $version = trim(file_get_contents($version_file));
            return version_compare($version, $min_version, '>=');
        }

        // Fallback final: asumir compatible si el plugin de soporte está activo
        return true;
    }

    /**
     * Ensure a directory exists.
     *
     * @param string $path
     * @return bool
     */
    private function ensureDirectory($path)
    {
        if (is_dir($path)) {
            return true;
        }

        if (mkdir($path, 0755, true) || is_dir($path)) {
            return true;
        }

        $this->core_log->new_error('No se pudo preparar el directorio temporal: ' . $path);
        return false;
    }

    /**
     * Returns the first direct child directory name from a path.
     *
     * @param string $path
     * @return string|false
     */
    private function getFirstDirectoryFromPath($path)
    {
        $normalizedPath = rtrim($path, '/\\');
        foreach (fs_file_manager::scan_folder($normalizedPath) as $item) {
            if (is_dir($normalizedPath . DIRECTORY_SEPARATOR . $item)) {
                return $item;
            }
        }

        return false;
    }

    /**
     * Recreate a directory from scratch.
     *
     * @param string $path
     * @return bool
     */
    private function clearAndEnsureDirectory($path)
    {
        if (file_exists($path) && !fs_file_manager::del_tree($path)) {
            $this->core_log->new_error('No se pudo limpiar el directorio temporal: ' . $path);
            return false;
        }

        return $this->ensureDirectory($path);
    }
}
