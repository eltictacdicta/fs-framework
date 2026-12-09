<?php

namespace FSFramework\Core;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Loader\PhpFileLoader;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;

class Router
{
    private const PHP_GLOB_PATTERN = '/*.php';

    /** Bump when the layout of the compiled cache file changes. */
    private const CACHE_FORMAT_VERSION = 1;

    /**
     * Route collection, built lazily when the compiled cache serves matching
     * and URL generation (only getRoutes() needs the full objects then).
     */
    private ?RouteCollection $routes = null;
    private string $rootFolder;
    private ?RequestContext $context = null;
    private ?UrlGeneratorInterface $urlGenerator = null;
    /** @var array<int, mixed>|null compiled data for CompiledUrlMatcher */
    private ?array $compiledMatcher = null;
    /** @var array<string, array<int, mixed>>|null compiled data for CompiledUrlGenerator */
    private ?array $compiledGenerator = null;
    private static string $cacheFile = '';
    /** Pre-0.40 cache files: an executable unserialize() payload and its signature. */
    private static string $legacyCacheFile = '';
    private static string $legacyCacheSigFile = '';

    public function __construct(string $rootFolder)
    {
        $this->rootFolder = $rootFolder;
        self::$cacheFile = $rootFolder . '/tmp/routes_compiled.php';
        self::$legacyCacheFile = $rootFolder . '/tmp/routes_cache.php';
        self::$legacyCacheSigFile = $rootFolder . '/tmp/routes_cache.sig';
        $this->removeLegacyCacheFiles();
        $this->loadRoutes();
    }

    /**
     * Huella de los ficheros fuente de rutas (config + controladores con atributos).
     * Si cambia cualquier archivo, la caché serializada se invalida (evita rutas obsoletas).
     */
    private function getRoutesSourceFingerprint(): string
    {
        $parts = [];
        $routesFile = $this->rootFolder . '/config/routes.php';
        if (is_file($routesFile)) {
            $parts[] = $routesFile . ':' . (int) filemtime($routesFile);
        }

        $this->appendControllerDirectoryFingerprint($this->rootFolder . '/src/Controller', $parts);
        $this->appendPluginControllerFingerprints($parts);

        return hash('sha256', implode("\0", $parts));
    }

    /**
     * @param list<string> $parts
     */
    private function appendControllerDirectoryFingerprint(string $dir, array &$parts, bool $modernOnly = false): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = glob($dir . self::PHP_GLOB_PATTERN) ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $f) {
            if ($modernOnly && !$this->isModernControllerFile($f)) {
                continue;
            }

            $parts[] = $f . ':' . (int) filemtime($f);
        }
    }

    /**
     * @param list<string> $parts
     */
    private function appendPluginControllerFingerprints(array &$parts): void
    {
        if (!isset($GLOBALS['plugins']) || !is_array($GLOBALS['plugins'])) {
            return;
        }

        foreach ($GLOBALS['plugins'] as $plugin) {
            $this->appendControllerDirectoryFingerprint(
                $this->rootFolder . '/plugins/' . $plugin . '/Controller',
                $parts,
                true
            );
        }
    }

    /**
     * Loads the compiled routes from the cache when its fingerprint matches the
     * sources on disk; otherwise builds the collection and refreshes the cache.
     */
    private function loadRoutes(): void
    {
        $fingerprint = $this->getRoutesSourceFingerprint();

        if ($this->shouldUseCache() && $this->loadCompiledCache($fingerprint)) {
            return;
        }

        $this->routes = $this->buildRouteCollection();

        if ($this->shouldUseCache()) {
            $this->writeCompiledCache($this->routes, $fingerprint);
        }
    }

    private function buildRouteCollection(): RouteCollection
    {
        $collection = new RouteCollection();

        // 1. Cargar rutas definidas en archivos PHP (config/routes.php y plugins)
        $this->loadRoutesFromFiles($collection);

        // 2. Cargar rutas con atributos #[Route] usando reflexión (compatible con Symfony 7.x)
        $this->loadRoutesFromAttributes($collection);

        return $collection;
    }

    private function loadRoutesFromFiles(RouteCollection $collection): void
    {
        // Only load core routes from config/routes.php.
        // Plugin routes MUST use #[FSRoute] attributes on controllers,
        // which are loaded exclusively for active plugins via loadRoutesFromAttributes().
        $configDir = $this->rootFolder . '/config';
        if (is_dir($configDir)) {
            $loader = new PhpFileLoader(new FileLocator($configDir));
            if (file_exists($configDir . '/routes.php')) {
                $collection->addCollection($loader->load('routes.php'));
            }
        }

        foreach (Plugins::routeConfigurators() as $configurator) {
            $configurator($collection);
        }
    }

    /**
     * Carga rutas desde atributos #[Route] en controladores.
     * Compatible con Symfony 7.x que eliminó AnnotationDirectoryLoader.
     *
     * Las páginas legacy (`index.php?page=X`) no se registran aquí: las despacha
     * index.php. Una ruta con `?` en el path nunca coincide con getPathInfo().
     */
    private function loadRoutesFromAttributes(RouteCollection $collection): void
    {
        $coreControllerDir = $this->rootFolder . '/src/Controller';
        if (is_dir($coreControllerDir)) {
            $this->loadAttributeRoutesFromDirectory($collection, $coreControllerDir, 'FSFramework\\Controller\\');
        }

        $this->loadPluginRoutes($collection);
    }

    private function loadPluginRoutes(RouteCollection $collection): void
    {
        $pluginsDir = $this->rootFolder . '/plugins';
        if (!is_dir($pluginsDir) || !isset($GLOBALS['plugins'])) {
            return;
        }

        foreach ($GLOBALS['plugins'] as $plugin) {
            if (!Plugins::shouldLoadAutomaticRoutes($plugin)) {
                continue;
            }

            $pluginModernControllerDir = $pluginsDir . '/' . $plugin . '/Controller';
            if (!is_dir($pluginModernControllerDir)) {
                continue;
            }

            try {
                $namespace = 'FSFramework\\Plugins\\' . $plugin . '\\Controller\\';
                $this->loadAttributeRoutesFromDirectory($collection, $pluginModernControllerDir, $namespace);
            } catch (\Throwable $e) {
                error_log("Error loading plugin routes for {$plugin}: " . $e->getMessage());
            }
        }
    }

    /**
     * Carga rutas con atributos desde un directorio de controladores usando reflexión.
     * Este método es compatible con Symfony 7.x.
     */
    private function loadAttributeRoutesFromDirectory(RouteCollection $collection, string $directory, string $namespace): void
    {
        $files = glob($directory . self::PHP_GLOB_PATTERN);

        foreach ($files as $file) {
            if (!$this->isModernControllerFile($file)) {
                continue;
            }

            $className = $namespace . basename($file, '.php');

            try {
                include_once $file;
                if (!class_exists($className, false)) {
                    continue;
                }

                $this->loadAttributeRoutesFromClass($collection, $className);
            } catch (\Throwable $e) {
                error_log("Error loading routes from {$className}: " . $e->getMessage());
            }
        }
    }

    /**
     * Carga rutas desde una clase usando reflexión para leer atributos #[Route].
     */
    private function loadAttributeRoutesFromClass(RouteCollection $collection, string $className): void
    {
        $reflectionClass = new \ReflectionClass($className);
        $classConfig = $this->extractClassRouteConfig($reflectionClass);

        foreach ($reflectionClass->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->class !== $className || str_starts_with($method->getName(), '__')) {
                continue;
            }

            $this->loadMethodRoutes($collection, $method, $classConfig, $className);
        }
    }

    private function extractClassRouteConfig(\ReflectionClass $reflectionClass): array
    {
        $config = [
            'prefix' => '',
            'namePrefix' => '',
            'defaults' => [],
            'methods' => [],
            'requirements' => [],
            'host' => '',
            'schemes' => [],
        ];

        $classAttributes = array_merge(
            $reflectionClass->getAttributes(RouteAttribute::class, \ReflectionAttribute::IS_INSTANCEOF),
            $reflectionClass->getAttributes(\FSFramework\Attribute\FSRoute::class, \ReflectionAttribute::IS_INSTANCEOF)
        );

        foreach ($classAttributes as $attribute) {
            $routeAttr = $attribute->newInstance();
            $config['prefix'] = (\is_string($routeAttr->path) ? $routeAttr->path : null) ?? $config['prefix'];
            $config['namePrefix'] = $routeAttr->name ?? $config['namePrefix'];
            $config['defaults'] = array_merge($config['defaults'], $routeAttr->defaults);
            $config['methods'] = $routeAttr->methods ?: $config['methods'];
            $config['requirements'] = array_merge($config['requirements'], $routeAttr->requirements);
            $config['host'] = $routeAttr->host ?? $config['host'];
            $config['schemes'] = $routeAttr->schemes ?: $config['schemes'];
        }

        return $config;
    }

    private function loadMethodRoutes(RouteCollection $collection, \ReflectionMethod $method, array $classConfig, string $className): void
    {
        $methodAttributes = array_merge(
            $method->getAttributes(RouteAttribute::class, \ReflectionAttribute::IS_INSTANCEOF),
            $method->getAttributes(\FSFramework\Attribute\FSRoute::class, \ReflectionAttribute::IS_INSTANCEOF)
        );

        foreach ($methodAttributes as $attribute) {
            $this->addRouteFromAttribute($collection, $attribute, $classConfig, $className, $method->getName());
        }
    }

    private function addRouteFromAttribute(
        RouteCollection $collection,
        \ReflectionAttribute $attribute,
        array $classConfig,
        string $className,
        string $methodName
    ): void {
        $routeAttr = $attribute->newInstance();

        $path = $classConfig['prefix'] . ((\is_string($routeAttr->path) ? $routeAttr->path : null) ?? '');
        $routeName = $this->resolveRouteName($routeAttr, $classConfig, $className, $methodName);

        $defaults = array_merge($classConfig['defaults'], $routeAttr->defaults, [
            '_controller' => $className . '::' . $methodName,
        ]);

        $route = new Route(
            $path,
            $defaults,
            array_merge($classConfig['requirements'], $routeAttr->requirements),
            $routeAttr->options,
            $routeAttr->host ?? $classConfig['host'] ?: '',
            $routeAttr->schemes ?: $classConfig['schemes'],
            $routeAttr->methods ?: $classConfig['methods'] ?: [],
            $routeAttr->condition ?? ''
        );

        $collection->add($routeName, $route);
    }

    private function resolveRouteName(mixed $routeAttr, array $classConfig, string $className, string $methodName): string
    {
        $attrName = $routeAttr->name;

        if ($classConfig['namePrefix'] && $attrName) {
            return $classConfig['namePrefix'] . $attrName;
        }

        return $attrName ?: $this->generateRouteName($className, $methodName);
    }

    /**
     * Genera un nombre de ruta único basado en la clase y método.
     */
    private function generateRouteName(string $className, string $methodName): string
    {
        $shortClass = (new \ReflectionClass($className))->getShortName();
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $shortClass) . '_' . $methodName);
    }

    private function isModernControllerFile(string $filePath): bool
    {
        $className = basename($filePath, '.php');
        return preg_match('/^[A-Z][A-Za-z0-9_]*$/', $className) === 1;
    }

    /**
     * Matches the request against the declared routes.
     *
     * @return array<string, mixed>|null route parameters (with _controller and _route), null when no route matches
     * @throws MethodNotAllowedException when the path matches but the HTTP method does not
     */
    public function match(Request $request): ?array
    {
        $this->context = new RequestContext();
        $this->context->fromRequest($request);

        try {
            $matcher = $this->compiledMatcher !== null
                ? new CompiledUrlMatcher($this->compiledMatcher, $this->context)
                : new UrlMatcher($this->getRoutes(), $this->context);

            return $matcher->match($request->getPathInfo());
        } catch (ResourceNotFoundException) {
            return null;
        }
    }

    public function handle(Request $request): ?Response
    {
        try {
            $parameters = $this->match($request);
            if ($parameters === null) {
                return null;
            }
            $controller = $parameters['_controller'];
            unset($parameters['_controller'], $parameters['_route']);

            return $this->dispatchController($controller, $request, $parameters);
        } catch (MethodNotAllowedException) {
            return new Response('Method Not Allowed', 405);
        } catch (\Throwable $e) {
            $details = $e->getMessage();
            $previous = $e->getPrevious();
            if ($previous instanceof \Throwable && $previous->getMessage() !== '') {
                $details .= ' | caused by: ' . $previous->getMessage();
            }
            error_log('Router Error: ' . $details);
            return new Response('Internal Server Error', 500);
        }
    }

    private function dispatchController(mixed $controller, Request $request, array $parameters): ?Response
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            [$className, $method] = explode('::', $controller, 2);
            if (class_exists($className)) {
                $instance = new $className();
                return $instance->$method($request, ...array_values($parameters));
            }
        }

        if (is_string($controller) && class_exists($controller)) {
            return $this->dispatchClassController($controller, $request, $parameters);
        }

        if (is_callable($controller)) {
            return $controller($request, ...array_values($parameters));
        }

        return null;
    }

    private function dispatchClassController(string $controller, Request $request, array $parameters): ?Response
    {
        if (is_subclass_of($controller, 'fs_controller')) {
            if (Plugins::isEnabled('legacy_support') && class_exists('FSFramework\\Plugins\\legacy_support\\LegacyUsageTracker')) {
                \FSFramework\Plugins\legacy_support\LegacyUsageTracker::incrementLegacyRoute($controller, 'legacy_controller');
            }
            return null;
        }

        $instance = new $controller();

        if (method_exists($instance, 'handle')) {
            return $instance->handle($request, ...array_values($parameters));
        }

        if (method_exists($instance, 'run')) {
            $instance->run();
            return (method_exists($instance, 'response') && $instance->response() instanceof Response)
                ? $instance->response()
                : null;
        }

        return null;
    }

    public function generate(string $routeName, array $parameters = [], int $referenceType = UrlGenerator::ABSOLUTE_PATH): string
    {
        if ($this->context === null) {
            $this->context = new RequestContext();
            $this->context->fromRequest(Kernel::request());
        }

        if ($this->urlGenerator === null) {
            $this->urlGenerator = $this->compiledGenerator !== null
                ? new CompiledUrlGenerator($this->compiledGenerator, $this->context)
                : new UrlGenerator($this->getRoutes(), $this->context);
        }

        return $this->urlGenerator->generate($routeName, $parameters, $referenceType);
    }

    public function generateLegacyUrl(string $pageName, array $params = []): string
    {
        if (Plugins::isEnabled('legacy_support') && class_exists('FSFramework\\Plugins\\legacy_support\\LegacyCompatibility')) {
            \FSFramework\Plugins\legacy_support\LegacyCompatibility::reportDeprecatedComponent(
                'legacy.router',
                'generateLegacyUrl',
                'Router::generate()'
            );
        }

        $url = 'index.php?page=' . urlencode($pageName);
        foreach ($params as $key => $value) {
            $url .= '&' . urlencode($key) . '=' . urlencode((string) $value);
        }
        return $url;
    }

    public function getRoutes(): RouteCollection
    {
        return $this->routes ??= $this->buildRouteCollection();
    }

    public function clearCache(): bool
    {
        if (Plugins::isEnabled('legacy_support') && class_exists('FSFramework\\Plugins\\legacy_support\\LegacyCompatibility')) {
            \FSFramework\Plugins\legacy_support\LegacyCompatibility::reportDeprecatedComponent(
                'legacy.router',
                'clearCache'
            );
        }

        $ok = true;
        foreach ([self::$cacheFile, self::$legacyCacheFile, self::$legacyCacheSigFile] as $file) {
            if (file_exists($file) && !unlink($file)) {
                $ok = false;
            }
        }
        return $ok;
    }

    private function shouldUseCache(): bool
    {
        return !defined('FS_DEBUG') || !FS_DEBUG;
    }

    /**
     * Reads the compiled cache. The file is plain PHP returning an array of
     * scalars (written by writeCompiledCache()), never a serialized object
     * graph: a tampered file cannot smuggle objects through unserialize().
     */
    private function loadCompiledCache(string $fingerprint): bool
    {
        if (!is_file(self::$cacheFile)) {
            return false;
        }

        try {
            // include (no include_once): un segundo Router en el mismo proceso
            // recibiría true en vez de los datos y reconstruiría las rutas.
            $data = include self::$cacheFile;
        } catch (\Throwable $e) {
            error_log('Router: route cache unreadable, regenerating - ' . $e->getMessage());
            $this->deleteFile(self::$cacheFile);
            return false;
        }

        if (!is_array($data)
            || ($data['version'] ?? null) !== self::CACHE_FORMAT_VERSION
            || !is_string($data['fingerprint'] ?? null)
            || !hash_equals($fingerprint, $data['fingerprint'])
            || !is_array($data['matcher'] ?? null)
            || !is_array($data['generator'] ?? null)) {
            $this->deleteFile(self::$cacheFile);
            return false;
        }

        $this->compiledMatcher = $data['matcher'];
        $this->compiledGenerator = $data['generator'];

        return true;
    }

    /**
     * Compiles the routes with Symfony's dumpers and stores them atomically.
     *
     * Routes that cannot be represented as plain data (closure controllers,
     * request conditions, object defaults) are not cached: the collection is
     * then rebuilt on each request, exactly as with FS_DEBUG enabled.
     */
    private function writeCompiledCache(RouteCollection $routes, string $fingerprint): void
    {
        if ($this->hasClosureControllers($routes)) {
            return;
        }

        try {
            $matcher = (new CompiledUrlMatcherDumper($routes))->getCompiledRoutes();
            $generatorDumper = new CompiledUrlGeneratorDumper($routes);
            $generator = array_merge($generatorDumper->getCompiledRoutes(), $generatorDumper->getCompiledAliases());
        } catch (\Throwable $e) {
            error_log('Router: unable to compile routes for the cache - ' . $e->getMessage());
            return;
        }

        // Index 4 is the condition checker: a closure when any route declares a
        // condition. It cannot be exported as data, so such collections are not cached.
        if (($matcher[4] ?? null) !== null) {
            return;
        }

        $data = [
            'version' => self::CACHE_FORMAT_VERSION,
            'fingerprint' => $fingerprint,
            'matcher' => $matcher,
            'generator' => $generator,
        ];

        if (!self::isPlainData($data)) {
            return;
        }

        $content = "<?php\n// Routes cache generated at " . date('Y-m-d H:i:s') . "\n"
            . 'return ' . var_export($data, true) . ";\n";

        $this->writeFileAtomically(self::$cacheFile, $content);
    }

    /**
     * True when the value contains only scalars, null and arrays, so that
     * var_export() produces data and never a __set_state() call.
     */
    private static function isPlainData(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isPlainData($item)) {
                    return false;
                }
            }
            return true;
        }

        return $value === null || is_scalar($value);
    }

    private function writeFileAtomically(string $file, string $content): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            error_log('Router: cannot create cache directory ' . $dir);
            return;
        }

        $tmp = tempnam($dir, 'routes_');
        if ($tmp === false) {
            error_log('Router: cannot create a temporary cache file in ' . $dir);
            return;
        }

        if (file_put_contents($tmp, $content) === false || !chmod($tmp, 0644) || !rename($tmp, $file)) {
            error_log('Router: cannot write route cache ' . $file);
            $this->deleteFile($tmp);
            return;
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }

    private function removeLegacyCacheFiles(): void
    {
        $this->deleteFile(self::$legacyCacheFile);
        $this->deleteFile(self::$legacyCacheSigFile);
    }

    private function deleteFile(string $file): void
    {
        if (is_file($file) && !unlink($file)) {
            error_log('Router: cannot delete ' . $file);
        }
    }

    /**
     * Verifica si alguna ruta tiene un controlador Closure que no se puede serializar.
     */
    private function hasClosureControllers(RouteCollection $routes): bool
    {
        foreach ($routes as $route) {
            $controller = $route->getDefault('_controller');
            if ($controller instanceof \Closure) {
                return true;
            }
            // También verificar si es un array con closure
            if (is_array($controller)) {
                foreach ($controller as $item) {
                    if ($item instanceof \Closure) {
                        return true;
                    }
                }
            }
        }
        return false;
    }
}
