<?php

namespace FSFramework\Core\Base;

use FSFramework\Core\Html;
use FSFramework\Core\Plugins;
use FSFramework\Security\CsrfManager;
use FSFramework\Security\SafeRedirect;

// The request facts this base controller authorises on (whether the POST is a
// credential submission) live in exactly one place: base/fs_auth_request.php,
// the dependency-free definition the legacy login wrapper and the anonymous
// access gate also consume. Keeping a local copy here is what allowed the two
// login doors to disagree about the same request (LC-06/LC-07).
require_once dirname(__DIR__, 3) . '/base/fs_auth_request.php';

/**
 * Modern Controller base class for FSFramework.
 * Bridge for FacturaScripts 2025 plugins to work with FSFramework.
 * Mimics fs_controller for template compatibility.
 */
class Controller
{
    /**
     * Title of the page.
     * @var string
     */
    public $title = '';

    /**
     * Template to render (without extension).
    * @var string|false|null
     */
    protected $template = null;

    /**
     * Database connection (for direct queries).
     * @var \fs_db2
     */
    protected $dataBase;
    /**
     * Legacy page object for compatibility.
     * @var \fs_page
     */
    public $page;

    /**
     * @var \Symfony\Component\HttpFoundation\Request
     */
    public $request;

    public $response;

    /**
     * User object - use fs_user directly for full compatibility
     * @var \fs_user
     */
    public $user;

    public $permissions;
    public $className;

    /**
     * Menu items
     * @var array
     */
    public $menu = [];

    /**
     * Extensions
     * @var array
     */
    public $extensions = [];

    /**
     * Empresa object
     * @var object|null
     */
    public $empresa;

    /**
     * Base path for assets (FS_PATH constant or empty string)
     * @var string
     */
    public $fs_path = '';

    /**
     * @var \fs_db2
     */
    public $db;

    /**
     * @var \fs_cache
     */
    public $cache;

    /**
     * @var \fs_login
     */
    private $login_tools;

    private $fs_updated;
    private $last_changes;
    protected $core_log;
    private $uptime;
    protected string $uri = '';

    public function __construct(string $className = '', string $uri = '')
    {
        $tiempo = explode(' ', microtime());
        $this->uptime = (float) $tiempo[1] + (float) $tiempo[0];

        $this->className = $className ?: (new \ReflectionClass($this))->getShortName();
        $this->request = \FSFramework\Core\Kernel::request();
        $this->uri = $uri !== '' ? $uri : $this->request->getPathInfo();

        // Initialize Core tools
        $this->db = new \fs_db2();
        $this->dataBase = $this->db; // Alias for FS2025 compatibility
        $this->cache = new \fs_cache();
        $this->core_log = new \fs_core_log($this->className);
        $this->login_tools = new \fs_login();
        
        // Set fs_path for templates
        $this->fs_path = defined('FS_PATH') ? FS_PATH : '';

        if ($this->db->connect()) {
            $this->initializeConnectedSession();
        }
    }

    private function initializeConnectedSession(): void
    {
        $this->user = new \fs_user();

        $pageData = $this->getPageData();
        $this->page = $this->resolveOrCreatePage($pageData);

        $this->response = new \FSFramework\Core\Response();
        $this->permissions = new \FSFramework\Core\Base\ControllerPermissions();

        $this->deliverSessionLogin();

        if ($this->request->query->has('logout')) {
            $this->login_tools->log_out();
            header('Location: index.php');
            exit;
        }

        if (!$this->user->logged_on) {
            echo \FSFramework\Core\Html::render('login/default', [
                'fsc' => $this,
                'user' => $this->user,
                'empresa' => $this->empresa
            ]);
            exit;
        }

        $this->enforcePageAccessOrExit();
        $this->loadSessionMenuAndEmpresa();
    }

    /**
     * Hand the request to fs_login::log_in() — unless it must be rejected.
     *
     * LC-07: a POST that carries credentials (`password` plus `user` or `nick`)
     * without a valid CSRF token must never reach fs_login::log_in(). Without
     * this guard an AUTHENTICATED victim that posts the attacker's
     * `user`/`password` to any FS2025 route switches its own session to the
     * attacker's account with no token: the same login CSRF the legacy wrapper
     * closes, on a second door. The anonymous shape is already gated, which is
     * why no unauthenticated test could reach it.
     *
     * Extracted from initializeConnectedSession() as the test seam: the full
     * path ends in exit() right after rendering the login form for a visitor
     * that is not logged on, and exit() terminates the PHPUnit runner (see
     * tests/Base/FsControllerLogoutRedirectTest.php for the same limitation).
     */
    protected function deliverSessionLogin(): void
    {
        if ($this->shouldSkipCredentialLogin()) {
            return;
        }

        $this->login_tools->log_in($this->user);
    }

    /**
     * LC-07: TRUE when the POST must not be handed to fs_login::log_in().
     *
     * Only a credential submission is guarded — any other POST keeps its
     * current behaviour. The credential shape is the shared definition
     * (fs_auth_request::hasCredentialSubmission) and the verdict is the
     * controller's own CSRF helper (validateFormToken), so the modern door
     * cannot drift away from the legacy one.
     */
    protected function shouldSkipCredentialLogin(): bool
    {
        if (!$this->request->isMethod('POST')) {
            return false;
        }

        if (!\fs_auth_request::hasCredentialSubmission($this->request->getMethod(), $this->request->request->all())) {
            return false;
        }

        return !$this->validateFormToken();
    }

    /**
     * @param array<string, mixed> $pageData
     */
    private function resolveOrCreatePage(array $pageData): \fs_page
    {
        $adminOnly = \fs_page::resolve_admin_only(
            \fs_page::is_admin_only_class(static::class),
            $pageData['admin_only'] ?? null
        );

        $tempPage = new \fs_page();
        $existingPage = $tempPage->get($pageData['name']);

        if ($existingPage) {
            $existingPage->title = $pageData['title'];
            $existingPage->folder = $pageData['menu'];
            $existingPage->show_on_menu = $pageData['showonmenu'] ?? true;
            $existingPage->orden = $pageData['ordernum'] ?? 100;
            $existingPage->admin_only = $adminOnly;
            $existingPage->save();

            return $existingPage;
        }

        $page = new \fs_page([
            'name' => $pageData['name'],
            'title' => $pageData['title'],
            'folder' => $pageData['menu'],
            'show_on_menu' => $pageData['showonmenu'] ?? true,
            'important' => false,
            'orden' => $pageData['ordernum'] ?? 100,
            'admin_only' => $adminOnly
        ]);
        $page->save();
        $this->cache->delete('m_fs_page_all');

        return $page;
    }

    private function enforcePageAccessOrExit(): void
    {
        // El código manda: el controlador ya está instanciado, así que el
        // atributo #[AdminOnly] basta para negar el acceso aunque la fila de
        // fs_pages todavía no esté marcada (migración sin correr).
        $adminOnly = \fs_page::is_admin_only_class(static::class);

        $hasAccess = $this->user->admin
            ? true
            : (!$adminOnly && $this->user->have_access_to($this->page->name));

        if (!$hasAccess) {
            echo \FSFramework\Core\Html::render('access_denied', ['fsc' => $this]);
            exit;
        }
    }

    private function loadSessionMenuAndEmpresa(): void
    {
        $this->menu = $this->user->get_menu();

        if (!class_exists('empresa')) {
            return;
        }

        $emp = new \empresa();
        $empresa_data = $emp->get();
        $this->empresa = $empresa_data ?: $emp;
    }

    /**
     * Return the basic data for this page.
     * To be overridden by subclasses.
     *
     * @return array
     */
    public function getPageData(): array
    {
        $className = (new \ReflectionClass($this))->getShortName();
        return [
            'name' => $className,
            'title' => $className,
            'icon' => 'fa-solid fa-circle',
            'menu' => 'new',
            'submenu' => null,
            'showonmenu' => true,
            'ordernum' => 100
        ];
    }

    /**
     * Placeholder for the main logic.
     */
    public function privateCore(&$response, $user, $permissions)
    {
    }

    /**
     * @return string
     */
    public function url()
    {
        return $this->page->url();
    }

    public function logoutUrl(): string
    {
        $pluginLogoutUrl = \FSFramework\Core\Plugins::pluginLogoutUrl();
        if ($pluginLogoutUrl !== null) {
            return $pluginLogoutUrl;
        }

        $fallback = $this->url() . '&logout=TRUE';

        try {
            $stealth = new \FSFramework\Core\StealthMode();
            if (!$stealth->isEnabled()) {
                return $fallback;
            }

            return $stealth->getHiddenLoginUrl() . '&logout=TRUE';
        } catch (\Throwable $exception) {
            return $fallback;
        }
    }

    public function folders()
    {
        $folders = [];
        if (empty($this->menu)) {
            return $folders;
        }

        foreach ($this->menu as $m) {
            $folder = is_object($m) ? $m->folder : ($m['folder'] ?? '');
            $show = is_object($m) ? $m->show_on_menu : ($m['show_on_menu'] ?? false);

            if ($folder != '' && $show && !in_array($folder, $folders)) {
                $folders[] = $folder;
            }
        }
        return $folders;
    }

    public function pages($folder = '')
    {
        $pages = [];
        if (empty($this->menu)) {
            return $pages;
        }

        foreach ($this->menu as $p) {
            $pFolder = is_object($p) ? $p->folder : ($p['folder'] ?? '');
            $pShow = is_object($p) ? $p->show_on_menu : ($p['show_on_menu'] ?? false);

            if ($folder == $pFolder && $pShow) {
                $pages[] = $p;
            }
        }
        return $pages;
    }

    /**
     * Returns TRUE if there are pending updates (only if you are admin).
     * @return boolean
     */
    public function check_for_updates()
    {
        if (isset($this->fs_updated)) {
            return $this->fs_updated;
        }

        $this->fs_updated = false;
        if ($this->user->admin) {
            $canCheckUpdates = true;
            if (defined('FS_DISABLE_MOD_PLUGINS')) {
                $canCheckUpdates = !constant('FS_DISABLE_MOD_PLUGINS');
            }
            if ($canCheckUpdates) {
                $fsvar = new \fs_var();
                $this->fs_updated = (bool) $fsvar->simple_get('updates');
            }
        }

        return $this->fs_updated;
    }

    /**
     * Returns the list with the latest changes of the user.
     * @return array
     */
    public function get_last_changes()
    {
        if (!isset($this->last_changes)) {
            $this->last_changes = $this->cache->get_array('last_changes_' . $this->user->nick);
        }

        return $this->last_changes;
    }

    public function get_errors()
    {
        return $this->core_log->get_errors();
    }

    public function get_messages()
    {
        return $this->core_log->get_messages();
    }

    public function get_advices()
    {
        return $this->core_log->get_advices();
    }


    public function get_js_location($js)
    {
        return 'view/js/' . $js;
    }

    /**
     * Returns today's date for cache busting in templates
     * @return string
     */
    public function today()
    {
        return date('Y-m-d');
    }

    /**
     * Returns the version string
     * @return string
     */
    public function version()
    {
        if (file_exists(FS_FOLDER . '/VERSION')) {
            return trim(file_get_contents(FS_FOLDER . '/VERSION'));
        }
        return '2024';
    }

    public function system_info()
    {
        return 'FS MÓDERN';
    }

    public function duration()
    {
        $tiempo = explode(" ", microtime());
        return number_format(((float) $tiempo[1] + (float) $tiempo[0]) - $this->uptime, 3) . ' s';
    }

    public function get_db_history()
    {
        return $this->core_log->get_sql_history();
    }

    public function selects()
    {
        return $this->db->get_selects();
    }

    /**
     * Returns the number of SQL transactions executed
     * @return integer
     */
    public function transactions()
    {
        return $this->db->get_transactions();
    }

    /**
     * Run the controller and render the template.
     */
    public function run(): void
    {
        // Set title from page data
        $pageData = $this->getPageData();
        $this->title = $pageData['title'] ?? $this->className;

        // Execute main logic
        $this->privateCore($this->response, $this->user, $this->permissions);

        // Render template if set
        if ($this->template !== false) {
            $templateName = $this->template ?? $this->className;
            echo Html::render($templateName, [
                'fsc' => $this,
                'user' => $this->user,
                'empresa' => $this->empresa,
                'i18n' => new \FSFramework\Translation\FSTranslator(),
            ]);
        }
    }

    /**
     * Set the template to render (or false to disable rendering).
     * @param string|false $template
     */
    public function setTemplate($template): void
    {
        $this->template = $template;
    }

    /**
     * Get the current template.
     * @return string|false|null
     */
    public function getTemplate()
    {
        return $this->template;
    }

    /**
     * Validate the CSRF form token.
     *
     * @deprecated multireqtoken support has been removed; submit CsrfManager tokens via _csrf_token or _token.
     * @return bool
     */
    protected function validateFormToken(): bool
    {
        $token = $this->request->request->get(CsrfManager::FIELD_NAME)
            ?? $this->request->request->get('_token')
            ?? '';

        if (empty($token)) {
            error_log("CSRF: Token missing in form submission ({$this->className})");
            return false;
        }

        if (!CsrfManager::isValid($token)) {
            error_log("CSRF: Invalid token in ({$this->className})");
            return false;
        }

        return true;
    }

    /**
     * Redirect to another page.
     * @param string $url
     */
    public function redirect(string $url): void
    {
        header('Location: ' . $this->resolveRedirectUrl($url));
        exit;
    }

    protected function resolveRedirectUrl(string $url): string
    {
        $candidateUrl = $url;
        if (
            !str_contains($candidateUrl, '://')
            && !str_starts_with($candidateUrl, '/')
            && !str_starts_with($candidateUrl, 'index.php')
            && preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $candidateUrl) !== 1
        ) {
            $candidateUrl = 'index.php?page=' . $candidateUrl;
        }

        $validatedUrl = SafeRedirect::validate($candidateUrl, $this->resolvePublicHomeFallback());
        if ($validatedUrl !== $candidateUrl) {
            $this->logBlockedRedirectAttempt($candidateUrl);
        }

        return $validatedUrl;
    }

    protected function resolvePublicHomeFallback(): string
    {
        $overrideUrl = Plugins::getStealthHomeOverride();
        if (is_string($overrideUrl) && $this->isValidLocalPath($overrideUrl)) {
            return $overrideUrl;
        }

        return 'index.php';
    }

    protected function isValidLocalPath(string $url): bool
    {
        $candidate = trim($url);
        if ($candidate === '' || str_starts_with($candidate, '//')) {
            return false;
        }

        if (parse_url($candidate, PHP_URL_SCHEME) !== null || parse_url($candidate, PHP_URL_HOST) !== null) {
            return false;
        }

        return true;
    }

    protected function logBlockedRedirectAttempt(string $url): void
    {
        $controllerName = is_string($this->className) && $this->className !== '' ? $this->className : static::class;
        error_log(sprintf(
            'SafeRedirect: blocked redirect attempt [%s] %s',
            $controllerName,
            $this->sanitizeRedirectUrlForLog($url)
        ));
    }

    protected function sanitizeRedirectUrlForLog(string $url): string
    {
        $candidate = trim($url);
        if ($candidate === '') {
            return '[empty]';
        }

        $parts = parse_url($candidate);
        if ($parts === false) {
            return substr($candidate, 0, 512);
        }

        $sanitized = '';
        if (isset($parts['scheme'])) {
            $sanitized .= $parts['scheme'] . ':';
        }

        if (isset($parts['host'])) {
            $sanitized .= '//'.$parts['host'];
            if (isset($parts['port'])) {
                $sanitized .= ':' . $parts['port'];
            }
        }

        if (isset($parts['path'])) {
            $sanitized .= $parts['path'];
        }

        if (isset($parts['query'])) {
            $sanitized .= '?' . $parts['query'];
        }

        if (isset($parts['fragment'])) {
            $sanitized .= '#' . $parts['fragment'];
        }

        if ($sanitized === '') {
            $sanitized = $candidate;
        }

        return substr($sanitized, 0, 512);
    }

    /**
     * Add an error message to the log.
     * @param string $msg
     */
    public function new_error_msg(string $msg): void
    {
        $this->core_log->new_error($msg);
    }

    /**
     * Add a message to the log.
     * @param string $msg
     */
    public function new_message(string $msg): void
    {
        $this->core_log->new_message($msg);
    }

    /**
     * Add an advice message to the log.
     * @param string $msg
     */
    public function new_advice(string $msg): void
    {
        $this->core_log->new_advice($msg);
    }
}
