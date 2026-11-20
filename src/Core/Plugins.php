<?php

namespace FSFramework\Core;

use Symfony\Component\HttpFoundation\Request;

// The canonical requested page is defined once, in the dependency-free
// base/fs_auth_request.php, so the browser-probe short-circuit and index.php's
// dispatcher agree on which page a request names (AAG-05).
require_once dirname(__DIR__, 2) . '/base/fs_auth_request.php';

/**
 * Plugin management for FSFramework.
 */
class Plugins
{
    /**
     * Rutas GET exactas que deben saltar PublicAccessGate (stealth / login legacy) sin depender
     * de plugins. Evita que probes del navegador (/favicon.ico, etc.) abran sesión PHP por defecto
     * ni provoquen redirecciones; no mezcla lógica con el panel.
     *
     * @var list<string>
     */
    private const FRAMEWORK_EXACT_PUBLIC_PATHS = [
        '/favicon.ico',
        '/apple-touch-icon.png',
        '/apple-touch-icon-precomposed.png',
    ];

    /**
     * @var array<string, list<string>>
     */
    private static array $publicPathPrefixes = [];

    /**
     * @var array<string, callable>
     */
    private static array $routeConfigurators = [];

    /**
     * @var array<string, bool>
     */
    private static array $automaticRouteLoadingDisabled = [];

    /**
     * Stealth home overrides: plugins can register a redirect URL to use instead
     * of the default stealth homepage when stealth mode is enabled.
     *
     * @var array<string, array{url: string, priority: int}>
     */
    private static array $stealthHomeOverrides = [];

    /**
     * Public login redirects: plugins can register a redirect URL to use instead
     * of the default legacy login route for anonymous users.
     *
     * @var array<string, array{url: string, priority: int}>
     */
    private static array $publicLoginRedirects = [];

    /**
     * Logout redirects: plugins can replace the local logout link (e.g. to also
     * end the session at an identity provider).
     *
     * @var array<string, array{url: string, priority: int}>
     */
    private static array $logoutRedirects = [];

    public static function init(): void
    {
        foreach (self::enabled() as $pluginName) {
            $initClass = '\\FSFramework\\Plugins\\' . $pluginName . '\\Init';

            if (!class_exists($initClass)) {
                continue;
            }

            $init = new $initClass();
            if (method_exists($init, 'init')) {
                $init->init();
            }
        }
    }

    public static function enabled(): array
    {
        return $GLOBALS['plugins'] ?? [];
    }

    public static function isEnabled(string $pluginName): bool
    {
        return in_array($pluginName, self::enabled(), true);
    }

    /**
     * @param list<string> $prefixes
     */
    public static function registerPublicPathPrefixes(string $pluginName, array $prefixes): void
    {
        $normalized = [];
        foreach ($prefixes as $prefix) {
            $candidate = trim((string) $prefix);
            if ($candidate === '') {
                continue;
            }

            $normalized[] = $candidate === '/' ? '/' : rtrim($candidate, '/');
        }

        self::$publicPathPrefixes[$pluginName] = array_values(array_unique($normalized));
    }

    public static function isPublicPath(string $path): bool
    {
        if (self::isFrameworkExactPublicPath($path)) {
            return true;
        }

        $normalizedPath = self::normalizePath($path);

        foreach (self::enabled() as $pluginName) {
            if (self::pathMatchesPluginPublicPrefixes($normalizedPath, self::$publicPathPrefixes[$pluginName] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the path is one of the framework's own exact public paths
     * (/favicon.ico and the apple-touch-icon pair).
     *
     * Single definition of that test: isPublicPath() and
     * shouldRespondNoContentForBrowserProbe() both consume it, so the allowlist
     * literal is not duplicated at a second call site.
     */
    public static function isFrameworkExactPublicPath(string $path): bool
    {
        return in_array(self::normalizePath($path), self::FRAMEWORK_EXACT_PUBLIC_PATHS, true);
    }

    private static function normalizePath(string $path): string
    {
        $normalizedPath = $path === '/' ? '/' : rtrim($path, '/');

        return $normalizedPath === '' ? '/' : $normalizedPath;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function pathMatchesPluginPublicPrefixes(string $normalizedPath, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($prefix === '/') {
                if ($normalizedPath === '/') {
                    return true;
                }

                continue;
            }

            if ($normalizedPath === $prefix || str_starts_with($normalizedPath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Peticiones GET/HEAD a probes estáticos sin ruta Symfony: responder vacío y no caer en index.php?page=…
     */
    public static function shouldRespondNoContentForBrowserProbe(Request $request): bool
    {
        if (!in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true)) {
            return false;
        }

        // A 204 short-circuit must not swallow a request that names a controller
        // page: index.php dispatches on `page=`, so an allowlisted path carrying
        // a private page has to fall through to the gate instead (AAG-05).
        if (\fs_auth_request::requestedPage($request->query->all()) !== '') {
            return false;
        }

        return self::isFrameworkExactPublicPath($request->getPathInfo());
    }

    public static function registerRouteConfigurator(string $pluginName, callable $configurator): void
    {
        self::$routeConfigurators[$pluginName] = $configurator;
    }

    /**
     * @return array<string, callable>
     */
    public static function routeConfigurators(): array
    {
        $activeConfigurators = [];
        foreach (self::enabled() as $pluginName) {
            if (isset(self::$routeConfigurators[$pluginName])) {
                $activeConfigurators[$pluginName] = self::$routeConfigurators[$pluginName];
            }
        }

        return $activeConfigurators;
    }

    public static function disableAutomaticRouteLoading(string $pluginName): void
    {
        self::$automaticRouteLoadingDisabled[$pluginName] = true;
    }

    public static function shouldLoadAutomaticRoutes(string $pluginName): bool
    {
        return !isset(self::$automaticRouteLoadingDisabled[$pluginName]);
    }

    /**
     * Register a stealth home override for a plugin.
     *
     * When stealth mode is active and would normally show the public homepage,
     * the system will instead redirect to the override URL registered by the
     * highest-priority active plugin.
     *
     * @param string $pluginName The plugin registering the override
     * @param string $redirectUrl The URL to redirect to (e.g., '/oauth/login')
     * @param int $priority Higher priority overrides take precedence (default: 0)
     */
    public static function registerStealthHomeOverride(string $pluginName, string $redirectUrl, int $priority = 0): void
    {
        self::registerStealthRedirect($pluginName, $redirectUrl, $priority, self::$stealthHomeOverrides);
    }

    /**
     * Register a public login redirect for a plugin.
     *
     * When anonymous users would normally reach the legacy login route,
     * the system will instead redirect to the URL registered by the
     * highest-priority active plugin.
     *
     * @param string $pluginName The plugin registering the redirect
     * @param string $redirectUrl The URL to redirect to (e.g., '/oauth/login')
     * @param int $priority Higher priority redirects take precedence (default: 0)
     */
    public static function registerPublicLoginRedirect(string $pluginName, string $redirectUrl, int $priority = 0): void
    {
        self::registerStealthRedirect($pluginName, $redirectUrl, $priority, self::$publicLoginRedirects);
    }

    /**
     * Register a logout URL for a plugin.
     *
     * The logout link of the panel points to the URL registered by the
     * highest-priority active plugin instead of `&logout=TRUE`. The plugin's
     * route owns the local logout (and anything else, e.g. an IdP logout).
     *
     * @param string $pluginName The plugin registering the URL
     * @param string $redirectUrl Local path (e.g. '/oidc-sso/logout')
     * @param int $priority Higher priority URLs take precedence (default: 0)
     */
    public static function registerLogoutRedirect(string $pluginName, string $redirectUrl, int $priority = 0): void
    {
        self::registerStealthRedirect($pluginName, $redirectUrl, $priority, self::$logoutRedirects);
    }

    /**
     * Get the logout URL from the highest-priority active plugin.
     *
     * @return string|null The local path, or null if no plugin registered one
     */
    public static function getLogoutRedirect(): ?string
    {
        return self::pickHighestPriorityUrl(self::$logoutRedirects);
    }

    /**
     * Logout link of a plugin with the CSRF token appended, or null if no
     * plugin registered one. The token lets the plugin route tell a real click
     * from a cross-site GET (logout CSRF).
     */
    public static function pluginLogoutUrl(): ?string
    {
        $path = self::getLogoutRedirect();
        if ($path === null) {
            return null;
        }

        $base = defined('FS_PATH') ? rtrim((string) FS_PATH, '/') : '';
        $url = $base . '/' . ltrim($path, '/');

        try {
            $token = \FSFramework\Security\CsrfManager::generateToken();
        } catch (\Throwable) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'token=' . rawurlencode($token);
    }

    /**
     * @param array<string, array{url: string, priority: int}> $target
     */
    private static function registerStealthRedirect(
        string $pluginName,
        string $redirectUrl,
        int $priority,
        array &$target
    ): void {
        $url = trim($redirectUrl);
        if ($url === '') {
            return;
        }

        if (!self::isValidStealthRedirectUrl($url)) {
            return;
        }

        $target[$pluginName] = [
            'url' => $url,
            'priority' => $priority,
        ];
    }

    private static function isValidStealthRedirectUrl(string $url): bool
    {
        $decodedUrl = strtolower(rawurldecode($url));

        if (strpbrk($url, "\r\n") !== false || strpbrk($decodedUrl, "\r\n") !== false) {
            return false;
        }

        $unsafeSchemes = ['javascript:', 'data:', 'vbscript:', 'file:', 'blob:'];
        foreach ($unsafeSchemes as $scheme) {
            if (str_starts_with($decodedUrl, $scheme)) {
                return false;
            }
        }

        if (str_starts_with($url, '//')) {
            return false;
        }

        $parsedScheme = parse_url($url, PHP_URL_SCHEME);
        $parsedHost = parse_url($url, PHP_URL_HOST);

        if ($parsedScheme !== null || $parsedHost !== null) {
            return false;
        }

        if (!str_starts_with($url, '/')) {
            return false;
        }

        return true;
    }

    /**
     * Get the stealth home override URL from the highest-priority active plugin.
     *
     * @return string|null The redirect URL, or null if no override is registered
     */
    public static function getStealthHomeOverride(): ?string
    {
        return self::pickHighestPriorityUrl(self::$stealthHomeOverrides);
    }

    /**
     * Get the public login redirect URL from the highest-priority active plugin.
     *
     * @return string|null The redirect URL, or null if no redirect is registered
     */
    public static function getPublicLoginRedirect(): ?string
    {
        return self::pickHighestPriorityUrl(self::$publicLoginRedirects);
    }

    /**
     * @param array<string, array{url: string, priority: int}> $entries
     */
    private static function pickHighestPriorityUrl(array $entries): ?string
    {
        $bestUrl = null;
        $bestPriority = PHP_INT_MIN;

        foreach (self::enabled() as $pluginName) {
            if (!isset($entries[$pluginName])) {
                continue;
            }

            $entry = $entries[$pluginName];
            if ($entry['priority'] > $bestPriority) {
                $bestPriority = $entry['priority'];
                $bestUrl = $entry['url'];
            }
        }

        return $bestUrl;
    }

    public static function resetRuntimeState(): void
    {
        self::$publicPathPrefixes = [];
        self::$routeConfigurators = [];
        self::$automaticRouteLoadingDisabled = [];
        self::$stealthHomeOverrides = [];
        self::$publicLoginRedirects = [];
        self::$logoutRedirects = [];
    }
}
