# AGENTS.md - FSFramework Development Guide

## Overview
FSFramework is a modernized PHP-based ERP/accounting software fork of FacturaScripts 2017, with Symfony 7.4 integration and PHP 8.2+ features. This guide provides comprehensive instructions for agentic coding agents working in this repository.

## Shared Baseline Canon

`AGENTS.md` is the canonical source for the shared rules that must stay aligned across Cursor and Copilot.

- Mandatory environment: `ddev` for PHP, Composer and PHPUnit commands.
- Assume `ddev start` when a task depends on local web services, database access or containerized tooling.
- Stack baseline: PHP 8.2+ with preference for 8.3, Symfony 7.4, Twig 3 and PHPUnit 11.
- Preserve the architectural split between legacy code in `base/`, `controller/`, `model/` and modern PSR-4 code in `src/`.
- Keep the core Symfony-first: when a modern Symfony 7.4 service exists, prefer delegating to it and keep legacy compatibility in thin bridges or wrappers.
- Prefer Twig for new views, Symfony services and the container for modern code, and existing framework helpers before introducing new patterns.
- Keep the common safety baseline: safe SQL, escaped output, CSRF in mutating flows, secure password handling and safe file handling.
- Add or update tests for business logic changes, especially reusable logic in `src/` and plugins.
- Keep changes compatible with the existing plugin architecture and dependency conventions.

## Document Roles

- `AGENTS.md`: canonical reference for the shared baseline, repository conventions, examples and operational guidance.
- `.github/copilot-instructions.md`: concise baseline derived from `AGENTS.md` for VS Code / Copilot.
- `.cursor/rules/fs-framework-general.mdc`: always-on Cursor baseline derived from `AGENTS.md`.
- `.cursor/rules/fs-framework-ai-instructions.mdc`: synchronization contract that defines how shared guidance is updated across IDEs.
- Other `.cursor/rules/*.mdc`: topic owners for specialized operational detail such as DDEV, security, Symfony, testing, Twig or plugins.
- Derived documents may summarize or expand the canon, but must never contradict it.

## Topic Ownership Matrix

- Environment and command execution: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-ddev.mdc` owns DDEV operational detail.
- Shared stack, architecture and cross-cutting conventions: `AGENTS.md` owns the baseline; `.github/copilot-instructions.md` and `.cursor/rules/fs-framework-general.mdc` summarize it.
- Security baseline: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-security.mdc` owns PHP security detail.
- Testing expectations: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-testing.mdc` owns PHPUnit structure and patterns.
- Twig and view conventions: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-twig.mdc` owns template detail.
- Symfony 7.4 usage: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-symfony74.mdc` owns component-level detail.
- Modern PHP conventions: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-php83.mdc` owns language-level detail.
- Plugin conventions: `AGENTS.md` owns the baseline; `.cursor/rules/fs-framework-plugins.mdc` owns plugin-specific operational detail.

## Development Environment

- This project uses `ddev` as the required local development environment.
- Always run PHP commands through `ddev`, not directly on the host.
- Prefer `ddev exec php ...` instead of `php ...`.
- Prefer `ddev exec composer ...` instead of `composer ...` when Composer must run inside the project environment.
- If the application or tests depend on services, assume `ddev start` must be running first.

## Instruction Parity Across IDEs

- Update `AGENTS.md` first whenever a shared or permanent rule changes.
- Reflect the same shared change in `.github/copilot-instructions.md`, `.cursor/rules/fs-framework-general.mdc`, and any specialized `.mdc` file that owns the affected topic within the same task.
- If a change is specialized and does not alter the shared baseline, update only the owning Cursor rule and keep the derived summaries untouched.
- Shared rules that must not drift include at least: mandatory `ddev`, `ddev`-based PHP/Composer/PHPUnit execution, `ddev start` assumptions, stack baseline, security baseline, testing expectations, legacy vs modern architecture conventions, and plugin development constraints.
- Specialized rules may extend the canon with procedures, examples and file-pattern-specific guidance, but they must not redefine the shared baseline independently.

## Build Commands

### Install Dependencies
```bash
# Install PHP dependencies
ddev exec composer install

# Install frontend dependencies and build assets
./build.sh

# Manual frontend build steps (if build.sh fails):
npm install
cp node_modules/bootbox/bootbox.min.js view/js/
cp node_modules/bootstrap/dist/css/bootstrap.min.css view/css/
cp node_modules/bootstrap/dist/fonts/* view/fonts/
cp node_modules/bootstrap/dist/js/bootstrap.min.js view/js/
cp node_modules/font-awesome/css/* view/css/
cp node_modules/font-awesome/fonts/* view/fonts/
cp node_modules/jquery/dist/jquery.min.js view/js/
```

### Running the Application
- Requires PHP 8.2 or higher
- Requires MySQL or PostgreSQL database
- Configure database connection in `config.php`
- Access via `index.php` in browser

### Static Analysis (PHPStan)

Two profiles, two scopes:

```bash
# Core scope: src/ and the root tests/
ddev exec composer phpstan

# Plugin scope: every installed plugin that ships its own phpstan.php
ddev exec composer phpstan:plugins
```

- The toolchain lives in `dev-tools/` and installs into `vendor/dev-tools/`
  (gitignored). Run `ddev exec composer install --working-dir=dev-tools` once.
- **The core names no plugin.** Each plugin opts in with a `phpstan.php` at its
  root, returning `paths` (relative to the plugin) and `siblings` (plugins whose
  symbols it needs). If a sibling is not installed, that plugin is skipped with a
  notice instead of reporting errors that are not in its code.
- `phpstan-plugins.neon` holds only the shared level and rules, so plugins do not
  need their own toolchain. **Do not invoke it directly**: run it through
  `tools/phpstan-plugins.php`.
- **No baselines.** A finding is closed by correcting the contract or the code.
  `ignoreErrors` is reserved for patterns that are not statically resolvable by
  design, and must carry a written reason. Prefer
  `universalObjectCratesClasses` for classes that publish dynamic properties on
  purpose (`fs_controller`, `fs_extended_model`): it models the real design
  instead of hiding every `property.notFound` in a file.
- Adding a plugin to the gate is a deliberate change made in that plugin's
  repository: add its `phpstan.php`, then fix the debt it surfaces.
- `phpstan:dead-code` and `phpstan:dead-code-context` are **dev-only tools, not
  gates**. `dead-code` reports against `shipmonk/dead-code-detector`, which cannot
  see plugin consumers: most of its findings are public API used from plugins or
  by reflection, plus unused members in test doubles. `dead-code-context` was
  removed with the plugin it existed for. Treat their output as a prompt to look,
  never as a pass/fail signal.

### Testing

This codebase uses **PHPUnit 11** with **symfony/phpunit-bridge** for unit testing.

#### Running Tests

```bash
# Run all tests (via ddev)
ddev exec php vendor/bin/phpunit

# Run only base/core tests
ddev exec php vendor/bin/phpunit --testsuite Base

# Run dynamically discovered plugin tests
ddev exec php vendor/bin/phpunit --testsuite Plugins

# Run a specific test file
ddev exec php vendor/bin/phpunit tests/Base/FsModelMethodsTest.php

# Run an individual plugin suite directly
ddev exec php vendor/bin/phpunit -c plugins/api_base/phpunit.xml
ddev exec php vendor/bin/phpunit -c plugins/OidcProvider/phpunit.xml
```

#### Test Structure

```
tests/
├── bootstrap.php              # Defines minimal framework constants (no DB)
├── Base/                      # Core class tests (base/ directory)
│   ├── FsModelMethodsTest.php # no_html, str2bool, floatcmp, intval
│   ├── FsCoreLogTest.php      # Messages, errors, advices, SQL history, stats
│   ├── FsFunctionsTest.php    # bround, fs_fix_html, fs_is_local_ip
│   ├── FsIpFilterTest.php     # IP ban/whitelist logic
│   ├── FsQueryBuilderTest.php # SQL generation (SELECT, WHERE, JOIN, INSERT, UPDATE, DELETE)
│   ├── FsDbalHelperTest.php   # DBAL helper utilities
│   └── FsMysqlDefaultNormalizationTest.php  # MySQL default value normalization
├── Security/                  # Security component tests
│   ├── PasswordHasherServiceTest.php  # Hash, verify, legacy migration, salt
│   └── CsrfManagerTest.php    # CSRF token generation and validation
├── Traits/                    # Trait tests
│   └── ValidatorTraitTest.php # Attribute validation, ConstraintBuilder
├── Cache/                     # Cache component tests
│   └── CacheManagerTest.php   # Singleton, set/get/has/delete, callbacks
└── Components/                # Core plugin component tests
    └── StealthModeTest.php

plugins/
└── <PluginName>/
    ├── phpunit.xml            # Optional isolated plugin suite
    └── tests/                 # Auto-discovered by the root phpunit.xml when present
        # API runtime tests: plugins/api_base/tests/ (ResourceTransformer, etc.)
```

#### Writing New Tests

- **Namespace**: `Tests\` (PSR-4 autoloaded via `autoload-dev` in `composer.json`)
- **Plugin tests**: Place plugin-specific coverage under `plugins/<PluginName>/tests/`; keep the project root `tests/` directory for open core coverage only.
- **Base classes**: Non-autoloaded classes in `base/` must be loaded with `require_once`
- **Abstract `fs_model`**: Use an anonymous subclass with empty constructor to test pure methods without DB:
  ```php
  $model = new class() extends \fs_model {
      public function __construct() {} // Skip DB
      public function delete() { return false; }
      public function exists() { return false; }
      public function save() { return false; }
  };
  ```
- **Query builder**: Pass a mock `fs_db2` to the constructor to avoid real DB connections:
  ```php
  $mockDb = new class {
      public function escape_string(string $str): string {
          return addslashes($str);
      }
  };
  $qb = new \fs_query_builder($mockDb);
  ```
- **Static state** (e.g., `fs_core_log`): Reset via Reflection in `setUp()`:
  ```php
  $ref = new \ReflectionClass('fs_core_log');
  $prop = $ref->getProperty('data_log');
  $prop->setAccessible(true);
  $prop->setValue(null, null);
  ```
- **Singletons** (e.g., `CacheManager`): Call `::reset()` in `setUp()` to get a fresh instance

#### Test Suites

| Suite | Dir | Covers |
|-------|-----|--------|
| **Base** | `tests/Base/` | Core classes in `base/` (fs_model, fs_core_log, fs_functions, fs_ip_filter, fs_query_builder) |
| **Core** | `tests/Core/` | Kernel-adjacent modules (page discovery, mail, plugin discovery) |
| **Components** | `tests/Security/`, `tests/Traits/`, `tests/Cache/` | Symfony-based components in `src/` |
| **Plugins** | `plugins/*/tests/**/*Test.php` | Auto-discovered plugin tests (including `api_base` API tests) |

API-specific tests live under `plugins/api_base/tests/`. Run them via the **Plugins** suite at root, or in isolation:

```bash
ddev exec php vendor/bin/phpunit -c plugins/api_base/phpunit.xml
```

#### Configuration

- **Config file**: `phpunit.xml` (project root)
- **Bootstrap**: `tests/bootstrap.php` — defines `FS_FOLDER`, `FS_DB_TYPE`, `FS_TMP_NAME` and other constants
- **Plugin discovery**: the root `phpunit.xml` loads any `*Test.php` found under `plugins/*/tests/`, so plugin suites can stay modular and private to each plugin.
- **Deprecation detection**: `SYMFONY_DEPRECATIONS_HELPER=weak` — logs Symfony deprecations without failing tests

## Code Style Guidelines

### PHP Version Compatibility
- Minimum PHP 8.2 (required for Symfony 7.4)
- Uses modern PHP 8 features including attributes and typed properties

### File Header Template
```php
<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 * Copyright (C) 2013-2020 Carlos Garcia Gomez <neorazorx@gmail.com>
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
```

### Naming Conventions
- **Classes**: PascalCase matching filename (e.g., `class admin_users extends fs_controller`)
- **Methods**: camelCase (e.g., `private_core()`, `new_error_msg()`)
- **Variables**: camelCase (e.g., `$this->table_name`, `$codejercicio`)
- **Constants**: UPPER_SNAKE_CASE (e.g., `FS_DB_NAME`, `FS_COOKIES_EXPIRE`)
- **Table names**: Plural lowercase with underscores (e.g., `fs_users`, `ejercicios`)
- **XML model files**: Match table names (e.g., `model/table/fs_users.xml`)
- **Namespaces**: PSR-4 autoloading with `FSFramework\` prefix for modern code

### Code Structure

#### Models (`model/` and `plugins/*/model/`)
- Extend `fs_model`
- Define abstract methods: `delete()`, `exists()`, `save()`
- Use XML files in `model/table/` for schema definition
- Use `$this->table_name` for table references
- Example structure:
```php
class ejercicio extends \fs_model
{
    public $codejercicio;
    public $nombre;
    
    public function __construct($data = FALSE)
    {
        parent::__construct('ejercicios');
        // ...
    }
    
    public function test() { /* validation */ }
    public function save() { /* insert/update */ }
}
```

#### Controllers (`controller/`)
- Extend `fs_controller`
- Place in appropriate folder (`admin`, etc.)
- Implement `private_core()` for authenticated logic
- Use `$this->new_error_msg()` for errors, `$this->new_message()` for success
- Example:
```php
class admin_users extends fs_controller
{
    public function __construct()
    {
        // The 4th $admin argument is OBSOLETE and ignored. Administrator-only
        // pages declare #[AdminOnly] on the class (see "Admin-Only Pages").
        parent::__construct(__CLASS__, 'Usuarios', 'admin', FALSE, TRUE);
    }
    
    protected function private_core() { /* ... */ }
}
```

### Error Handling
Use the framework's logging system instead of native PHP exceptions:
- `$this->new_error_msg($message)` - Report errors
- `$this->new_message($message)` - Success/info messages
- `$this->new_advice($message)` - Warnings/tips
- Access errors via `$this->get_errors()`
- Access messages via `$this->get_messages()`

### Database Operations
- Use `$this->db` (fs_db2 instance) for queries
- Use `$this->var2str()` for escaping values in SQL
- Use `$this->table_name` for dynamic table references
- See `base/fs_db2.php` for query methods

### Input Sanitization
Use provided helper functions:
- `fs_filter_input_req($name, $default)` - Sanitize REQUEST variables
- `$this->no_html($text)` - Escape HTML special characters
- `$this->var2str()` - Convert values to SQL-safe strings

### Directory Structure

```
/                              # Root - index.php, config.php, build.sh
/base/                         # Core framework classes
  fs_controller.php           # Main controller base class
  fs_model.php                # Base model class
  fs_db2.php                  # Database abstraction layer
  fs_db_engine.php           # Database engine interface
  fs_mysql.php                # MySQL driver
  fs_postgresql.php           # PostgreSQL driver
  fs_cache.php                # Legacy cache (Memcache)
  fs_app.php                  # Base application class
  fs_login.php                # Authentication utilities
  fs_functions.php            # Global helper functions
  fs_core_log.php            # Logging system
  fs_ip_filter.php            # IP filtering/banning
  fs_query_builder.php       # SQL query builder
  fs_schema.php               # Database schema operations
  fs_extended_model.php       # Extended model functionality
  fs_edit_controller.php      # Edit controller base
  fs_list_controller.php      # List controller base
  fs_log_manager.php          # Log management
  fs_plugin_manager.php       # Plugin management
  fs_session_manager.php      # Session handling
  fs_settings.php             # Application settings
  fs_secret_migrator.php      # Secret migration utility
  fs_auth.php                 # Authentication helpers
  fs_autoload.php             # Autoloader
  fs_chunked_upload.php        # Chunked file uploads
  fs_default_items.php        # Default items management
  fs_excel.php                # Excel export/import
  fs_file_manager.php         # File management
  fs_list_decoration.php      # List view decoration
  fs_list_filter.php          # List filters
  fs_model_autoloader.php     # Model autoloading
  fs_secure_chunked_upload.php # Secure file uploads
/controller/                   # Main application controllers
  admin_*.php                 # Admin controllers
  login.php                   # Login controller
/model/                        # Core models
  /table/                     # XML schema definitions
/plugins/                      # Plugins (business_data, clientes_core, etc.)
  /*/controller/              # Plugin controllers
  /*/model/                   # Plugin models
  /*/view/                    # Plugin views
  /*/translations/            # Plugin translations (YAML format)
  /*/Controller/              # FS2025 controllers (PSR-4)
  /*/Model/                  # FS2025 models (PSR-4)
/src/                          # Modern Symfony-based code (PSR-4)
    /Api/                       # Declarative API contracts shared by plugins
        /Attribute/              # ApiResource, ApiField, ApiHidden, Operation
        /Auth/Contract/          # ApiAuthInterface, AllowedUserInterface, ApiLogInterface
        /Exception/              # ApiException, ValidationException, etc.
  /Attribute/                 # PHP 8 Attributes (FSRoute)
  /Cache/                     # CacheManager (Symfony Cache)
  /Controller/                # BaseController, PageController
  /Core/                      # Kernel, Router, ThemeManager, Plugins
  /DependencyInjection/       # Container (Service Locator)
  /Dinamic/Model/             # Dynamic models (User)
  /Event/                     # FSEventDispatcher, ModelEvent, ControllerEvent
  /Form/                      # FormHelper (Symfony Forms)
  /Security/                  # CsrfManager, UserAdapter, PasswordHasher,
                              # CookieSigner, SignedUrlService, SessionManager,
                              # LegacyAuthBridge, LegacyUserService,
                              # EncryptionService, SafeRedirect, SecretManager
  /Traits/                    # ValidatorTrait, ResponseTrait
  /Translation/               # FSTranslator, FS2025JsonLoader, TranslationHelper
  /Twig/                      # TranslationExtension
/themes/                       # Theme templates (Twig)
  /AdminLTE/                  # AdminLTE theme (default)
    /view/                    # Template files (.html.twig)
      /master/                # Base templates
      /Macro/                 # Reusable macros
      /block/                 # Block templates
      /tab/                   # Tab templates
    /css/                     # Theme stylesheets
    /js/                      # Theme JavaScript
    /img/                     # Theme images
    /translations/            # Theme translations
/view/                         # Static assets (shared)
  /css/                       # Stylesheets (bootstrap, font-awesome)
  /js/                        # JavaScript files (jquery, bootstrap)
  /fonts/                     # Font files
/translations/                 # Core translations (YAML format)
/tests/                        # Unit tests (PHPUnit)
  /Base/                       # Tests for core classes (base/)
  /Security/                   # PasswordHasherService, CsrfManager tests
  /Traits/                     # ValidatorTrait tests
  /Cache/                      # CacheManager tests
  /ClientesCore/               # Core plugin model tests
  /Components/                 # Core component tests
  bootstrap.php                # Test bootstrap (constants, no DB)
/vendor/                       # Composer dependencies
/docs/                         # Documentation
  TRANSLATION.md               # i18n system documentation
  MEJORAS_PROPUESTAS.md        # Proposed improvements
  /reviews/                    # Review documents
  /examples/                   # Example code
```

### Imports and Includes
- Use `require_once` only for legacy bootstrap or fallback dependencies that are not PSR-4 autoloaded yet.
- In `src/`, prefer namespaces, Composer autoloading, Symfony services, and the container over manual includes.
- Group includes at top of files
- Example:
```php
require_once 'base/fs_core_log.php';
require_once 'base/fs_cache.php';
require_once 'base/fs_db2.php';
```

### Database Schema
- Define tables via XML files in `model/table/` or plugin `model/table/`
- XML format:
```xml
<?xml version="1.0" encoding="UTF-8"?>
<tabla>
    <columna>
        <nombre>codejercicio</nombre>
        <tipo>character varying(4)</tipo>
        <nulo>NO</nulo>
    </columna>
</tabla>
```

### Important Notes
- This is a **fork** of FacturaScripts with some components removed
- Not 100% compatible with base FacturaScripts
- Plugins in `/plugins/*/` are gitignored (each plugin has its own repository). AdminLTE is a **theme** (`/themes/AdminLTE/`), not a plugin
- Never commit `config.php`, `package-lock.json`, or `node_modules/`
- The framework uses `$GLOBALS['plugins']` for plugin discovery

### Common Patterns
1. Model instantiation: `new model_name()` uses optional `$data` array
2. Controller patterns: Use `filter_input()` for form data
3. URL generation: Use `$this->url()` or direct `index.php?page=...`
4. Default items: Use `$this->default_items` for series, warehouses, etc.

### Internationalization (i18n)

FSFramework includes a translation system based on Symfony Translation Component.

#### Using Translations in Templates (Twig)
```twig
{# As function #}
{{ trans('login-text') }}
{{ trans('hello', {'%name%': 'Juan'}) }}

{# As filter #}
{{ 'save'|trans }}
```

#### Using Translations in PHP
```php
use FSFramework\Translation\FSTranslator;
use FSFramework\Translation\TranslationHelper;

// Simple translation
echo FSTranslator::trans('login-text');

// With parameters
echo FSTranslator::trans('hello', ['%name%' => 'Juan']);

// Change locale
FSTranslator::setLocale('en_EN');

// Or initialize and use the helper facade
TranslationHelper::initializeFromConfig(FS_FOLDER);
echo TranslationHelper::trans('save');

// Namespaced helper functions declared in TranslationHelper.php
echo \FSFramework\Translation\trans('save');
echo \FSFramework\Translation\__('hello', ['%name%' => 'Juan']);
```

#### Creating Translations for Plugins

**New format (recommended):** `plugins/MyPlugin/translations/messages.{locale}.yaml`
```yaml
# plugins/MyPlugin/translations/messages.es.yaml
my-plugin-title: "Mi Plugin"
my-button: "Ejecutar"
```

**FS2025 format (compatibility):** `plugins/MyPlugin/Translation/{locale}.json`
```json
{
    "my-plugin-title": "Mi Plugin",
    "my-button": "Ejecutar"
}
```

See `docs/TRANSLATION.md` for complete documentation.

### Security: CSRF Protection

FSFramework includes CSRF (Cross-Site Request Forgery) protection using Symfony Security CSRF.

#### Using CSRF in Templates

```twig
{# Add to any form with method="post" #}
<form method="post" action="{{ fsc.url() }}">
    {{ csrf_field() }}
    <input type="text" name="campo" />
    <button type="submit">Guardar</button>
</form>

{# For AJAX requests, include meta tag in head #}
{{ csrf_meta() }}
```

#### Configuration

Add to `config.php`:
```php
// CSRF is strict by default (blocks invalid requests).
// Define FS_CSRF_SOFT=true to enable soft mode (warnings only, for migrations).
define('FS_CSRF_SOFT', false);
```

#### Checking CSRF in Controllers

```php
// CSRF is automatically validated in pre_private_core()
// Check if validation passed:
if (!$this->isCsrfValid()) {
    // Log for auditing during transition period
    error_log("Form submitted without valid CSRF token");
}
```

### Admin-Only Pages (`#[AdminOnly]`)

Some pages must never be delegated: user management, role/permission editing,
system information, mail settings, branding, stealth mode, menu order and the
agents CRUD. FSFramework declares that with a class-level attribute; the
resolved boolean is mirrored on `fs_pages.admin_only` so listings, role
assignment and access control can query it **without instantiating any
controller**.

#### Public API

```php
use FSFramework\Attribute\AdminOnly;

// Modern controller (src/Core/Base/Controller)
#[AdminOnly]
class AdminAlmacenes extends \FSFramework\Core\Base\Controller { }

// Legacy controller
#[\FSFramework\Attribute\AdminOnly]
class admin_mi_modulo extends fs_controller { }
```

- Valid on legacy `fs_controller` and modern `FSFramework\Core\Base\Controller`
  subclasses. Detection compares the attribute **name string**
  (`ReflectionClass::getAttributes()` + `getName()`); `newInstance()` is never
  called, so a legacy plugin controller whose namespaced attribute class is not
  autoloadable still resolves safely.
- The 4th `$admin` constructor parameter is **OBSOLETO and is NOT a declaration
  source**. Passing `TRUE` there does not make a page admin-only.
- Modern controllers may also set `admin_only` in `getPageData()`. The effective
  value is `attribute OR getPageData()['admin_only']` (OR-escalation,
  fail-closed): the attribute can never be downgraded by an oversight.
- Absent attribute and absent key resolve to `false` — fully backwards
  compatible. No existing controller changes behaviour.

#### Enforcement guarantees

| Layer | Behaviour |
|---|---|
| Listing | `admin_rol::all_pages()`, `admin_users::all_pages()` and `admin_user::all_pages()` always exclude admin-only pages, including for administrators. They are not role-grantable by definition. |
| Saving | `fs_rol_access::save()` returns `false` and writes nothing when the target page is admin-only, regardless of the actor. This also closes direct writers such as the `factura_pdf1` role-permissions gateway. |
| Access | `fs_user::get_menu()` skips admin-only pages in the non-admin branch regardless of any stale `fs_roles_access` row. Administrators keep the full list. The rule propagates to `have_access_to()`, `select_default_page()`, the modern `enforcePageAccessOrExit()` gate and the `admin_user` default-page check. |

The declaration in code is also the access boundary, not the persisted row: the
concrete controller is already instantiated when access is decided, so
`fs_controller::isAccessAllowed()` and
`Controller::enforcePageAccessOrExit()` consult its `#[AdminOnly]` attribute
directly. `fs_pages.admin_only` is an index so the role listing can hide those
pages without instantiating controllers — if the migration never runs, the
worst case is a cosmetic leak in the role selector, never an access bypass.

#### Revocation semantics (deliberate)

`updateExistingPage()` assigns `$page->admin_only = $adminOnly` on every page
update. **Dropping the attribute downgrades the persisted flag to `false`** —
that is intentional and documented, so removing the declaration revokes the
protection instead of silently keeping it. Keep the attribute on the controller
for as long as the page must stay administrator-only.

#### Core scope

The ten core pages declared admin-only are `admin_users`, `admin_user`,
`admin_rol`, `admin_info`, `admin_email`, `admin_system_branding`,
`admin_stealth`, `admin_orden_menu`, `admin_agentes` and `admin_translations`. **`admin_home` stays
accessible** (it is the default landing page).

#### Migration

`FSFramework\Core\Schema\AdminOnlyPagesMigration` runs once from the bootstrap
sequence, immediately after `fs_schema::selfHealCoreTables()` in `index.php`,
`api.php` and `cron.php`. It drops `fs_pages` from the checked-tables cache,
triggers lazy column adoption, backfills the explicit 9-name allowlist (never a
`LIKE 'admin_%'` prefix, so plugin pages are not flagged by accident), deletes
stale `fs_roles_access` rows for admin-only pages, clears `m_fs_page_all` and
writes the `admin_only_pages_migrated` `fs_var` flag only after every step
succeeds. A failed step leaves the flag unwritten and the next request retries.

### Event System

FSFramework includes an event dispatcher compatible with legacy extensions.

#### Dispatching Events

```php
use FSFramework\Event\FSEventDispatcher;
use FSFramework\Event\ModelEvent;

// Get dispatcher instance
$dispatcher = FSEventDispatcher::getInstance();

// Dispatch model events
$event = $dispatcher->dispatchModelEvent('before_save', $myModel);
if ($event->isCancelled()) {
    return false;
}
```

#### Listening to Events

```php
use FSFramework\Event\FSEventDispatcher;
use FSFramework\Event\ModelEvent;

$dispatcher = FSEventDispatcher::getInstance();

$dispatcher->addListener(ModelEvent::BEFORE_SAVE, function(ModelEvent $event) {
    $model = $event->getModel();
    // Validate or modify before save
    if (!$model->isValid()) {
        $event->cancel('Invalid data');
    }
});
```

#### Available Events

- `controller.before_action`: Before private_core() executes
- `controller.after_action`: After private_core() completes
- `model.before_save`: Before a model is saved
- `model.after_save`: After a model is saved successfully
- `model.before_delete`: Before a model is deleted
- `model.after_delete`: After a model is deleted successfully

### Model Validation (Symfony Validator)

FSFramework supports Symfony Validator constraints via the `ValidatorTrait`.

#### Using Validation in Models

```php
use FSFramework\Traits\ValidatorTrait;
use Symfony\Component\Validator\Constraints as Assert;

class MiModelo extends fs_model {
    use ValidatorTrait;
    
    #[Assert\NotBlank(message: 'El código es obligatorio')]
    #[Assert\Length(max: 10, maxMessage: 'Máximo 10 caracteres')]
    public $codigo;
    
    #[Assert\Email(message: 'Email inválido')]
    public $email;
    
    #[Assert\PositiveOrZero]
    public $cantidad;
    
    public function test() {
        // Use Symfony validation
        if (!$this->validate()) {
            return false;
        }
        // Additional legacy validations if needed
        return parent::test();
    }
}
```

#### Dynamic Validation (without attributes)

```php
// Validate a single value
$isValid = $this->validateValue($email, [
    new Assert\NotBlank(),
    new Assert\Email()
]);

// Using the fluent builder
$constraints = self::constraints()
    ->notBlank()
    ->length(min: 1, max: 100)
    ->get();

$isValid = $this->validateValue($value, $constraints);
```

### Dependency Injection Container

FSFramework includes a Service Container compatible with legacy code.

#### Using the Container (Service Locator pattern)

```php
use FSFramework\DependencyInjection\Container;

// Get services
$db = Container::get('db');
$request = Container::get('request');
$events = Container::get('event_dispatcher');

// Shortcuts for common services
$db = Container::db();
$request = Container::request();
$hasher = Container::passwordHasher();

// Get any class (auto-wired)
$empresa = Container::get(Empresa::class);
```

#### Registering Custom Services

```php
// In a plugin's config/services.php
return function(\Symfony\Component\DependencyInjection\ContainerBuilder $container) {
    $container->register('my_service', MyService::class)
        ->setPublic(true)
        ->setAutowired(true);
};
```

### Password Hashing (Secure)

FSFramework provides secure password hashing with automatic legacy migration.

```php
use FSFramework\Security\PasswordHasherService;

$hasher = new PasswordHasherService();

// Hash a new password (uses bcrypt by default)
$hash = $hasher->hash('my_password');

// Verify password
if ($hasher->verify($hash, 'my_password')) {
    // Password correct
}

// Verify with automatic migration from SHA1/MD5 legacy
$storedHash = $user->password;
if ($hasher->verifyAndMigrate($storedHash, $plainPassword, $legacySalt, function($newHash) use ($user) {
    $user->password = $newHash;
    $user->save();
})) {
    // Password correct, migrated to bcrypt if it was legacy
}
```

### User Security Adapter

Wrap `fs_user` for Symfony Security compatibility:

```php
use FSFramework\Security\UserAdapter;

// Create adapter from existing fs_user
$adapter = new UserAdapter($fsUser);

// Or load by nick
$adapter = UserAdapter::fromNick('admin');

// Use Symfony Security methods
$roles = $adapter->getRoles();           // ['ROLE_USER', 'ROLE_ADMIN', ...]
$identifier = $adapter->getUserIdentifier(); // 'admin'

// Check permissions
if ($adapter->hasAccessTo('admin_users')) { ... }
if ($adapter->canDeleteIn('ventas')) { ... }
```

### Additional Security Services

FSFramework provides several security utilities in `src/Security/`:

```php
use FSFramework\Security\CookieSigner;

// Static API:
// CookieSigner::signRememberMe(string $nick, string $logKey): string
// CookieSigner::verifyRememberMe(string $nick, string $logKey, string $signature): bool
$signature = CookieSigner::signRememberMe($nick, $logKey);

if (CookieSigner::verifyRememberMe($nick, $logKey, $signature)) {
    // Remember-me signature is valid
}

// Migration from the removed instance API:
// Before: $signer = new CookieSigner($secretKey); $signature = $signer->sign($nick . '|' . $logKey);
// Before: $signer->verify($nick . '|' . $logKey, $signature);
// After: CookieSigner::signRememberMe($nick, $logKey);
// After: CookieSigner::verifyRememberMe($nick, $logKey, $signature);
// The old constructor and instance methods are removed; update callers directly to the static API.
```

```php
use FSFramework\Security\SignedUrlService;

// Generate signed URLs with expiration
$signedUrl = SignedUrlService::sign('https://example.com/page', '+1 hour');

// Verify signed URL
if (SignedUrlService::verify($signedUrl)) {
    // URL is valid and not expired
}
```

```php
use FSFramework\Security\SessionManager;

// Secure session handling
$session = SessionManager::getInstance();
$session->regenerateId();
$session->set('user_nick', $nick);

// Legacy cookie compatibility belongs in the dedicated bridge, not in new business code
$session->getLegacyAuthBridge()->clearLegacyCookies();
```

```php
use FSFramework\Security\EncryptionService;

// Encrypt/decrypt sensitive data
$encrypted = EncryptionService::encrypt($plaintext, $key);
$decrypted = EncryptionService::decrypt($encrypted, $key);
```

```php
use FSFramework\Security\SafeRedirect;

// Validate a user-provided redirect target
$safeUrl = SafeRedirect::validate($_REQUEST['redir'] ?? null, 'index.php');

// Or read from common request parameters such as redir/redirect/return_url
$safeUrl = SafeRedirect::getFromRequest('index.php');

// SafeRedirect::redirect(?string $url, string $fallbackUrl = 'index.php', int $httpCode = 302)
// If the URL is already validated by SafeRedirect::validate() or SafeRedirect::getFromRequest(),
// you can pass it directly without a second fallback.
SafeRedirect::redirect($safeUrl);

// Use the second argument only when redirect() must validate raw input itself
// and fall back if the incoming URL is empty or invalid.
SafeRedirect::redirect($_REQUEST['redir'] ?? null, 'index.php');
```

```php
use FSFramework\Security\SecretManager;

// Access the application secret or derive HMAC values from it
$secret = SecretManager::getSecret();
$apiKeySecret = SecretManager::hmac('api_key');
$encryptionKeySecret = SecretManager::hmac('encryption_key');

// Migration note:
// SecretManager::set('key') / SecretManager::get('key') are removed.
// Use SecretManager::getSecret() for the single application secret and
// SecretManager::hmac('context') to derive purpose-specific values.
// Recommended migration steps:
// 1. Replace each old logical key name with a stable context string such as 'api_key' or 'encryption_key'.
// 2. If code needed the raw shared secret, replace SecretManager::get('key') with SecretManager::getSecret().
// 3. If code needed separate derived keys, replace SecretManager::get('key') with SecretManager::hmac('key').
// 4. Keep the context names stable so derived values remain deterministic across requests.
```

### Form Helper

Create Symfony Forms with CSRF protection:

```php
use FSFramework\Form\FormHelper;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;

// Create form
$form = FormHelper::create()
    ->add('nombre', TextType::class, ['label' => 'Nombre'])
    ->add('email', EmailType::class)
    ->add('guardar', SubmitType::class, ['label' => 'Guardar'])
    ->getForm();

// Handle request
if (FormHelper::handleRequest($form)) {
    $data = $form->getData();
    // Process form...
}

// Or create from model
$form = FormHelper::createForModel($cliente, [
    'nombre' => FormHelper::TEXT,
    'email' => FormHelper::EMAIL,
    'activo' => FormHelper::CHECKBOX,
]);
```

### Cache Management (Symfony Cache)

FSFramework includes a unified cache system using Symfony Cache, optimized for administrative systems where changes must be reflected quickly.

#### Features

- **Short default TTL (180s)**: Ideal for admin systems where data changes frequently
- **Multiple adapters**: ArrayAdapter (per-request) + FilesystemAdapter + Memcached (if available)
- **Legacy support**: Integrates with existing fs_cache, RainTPL, and Twig cache
- **Unified clearing**: One method to clear all cache types

#### Using CacheManager

```php
use FSFramework\Cache\CacheManager;
use FSFramework\DependencyInjection\Container;

// Get instance via Container
$cache = Container::cache();

// Or directly
$cache = CacheManager::getInstance();

// Get with callback (recommended - auto-generates if missing)
$users = $cache->get('all_users', function() {
    return $this->db->select("SELECT * FROM fs_users");
});

// Get with custom TTL (60 seconds)
$stats = $cache->get('dashboard_stats', fn() => $this->calculateStats(), 60);

// Simple get/set
$cache->set('my_key', $value, CacheManager::SHORT_TTL);
$value = $cache->getItem('my_key', $default);

// Check existence
if ($cache->has('my_key')) { ... }

// Delete
$cache->delete('my_key');
$cache->deleteMultiple(['key1', 'key2']);
```

#### TTL Constants

| Constant | Value | Use Case |
|----------|-------|----------|
| `SHORT_TTL` | 30s | Very dynamic data (counters, status) |
| `DEFAULT_TTL` | 180s | Standard cache for admin systems |
| `MEDIUM_TTL` | 600s | Semi-static data (config, menus) |
| `LONG_TTL` | 3600s | Rarely changing data |

#### Clearing Cache

```php
// Clear application cache only
$cache->clear();

// Clear Twig template cache only
$cache->clearTwigCache();

// Clear legacy RainTPL templates
$cache->clearLegacyTemplateCache();

// Clear ALL caches (Symfony + Twig + RainTPL + php_file_cache + Memcache)
$results = $cache->clearAll();
// Returns: ['symfony' => true, 'twig' => true, 'legacy_templates' => true, ...]

// Check if all cleared successfully
if ($cache->clearAllSuccessful()) {
    echo "All caches cleared!";
}
```

#### Cache Information

```php
$info = $cache->getInfo();
// Returns: ['type' => 'Symfony Cache', 'adapters' => [...], 'memcached_available' => bool, ...]

$version = $cache->version();
// Returns: 'Symfony Cache + Memcached' or 'Symfony Cache (Filesystem)'
```

#### Admin Interface

The "Limpiar caché" button in admin_info (`index.php?page=admin_info&clean_cache=TRUE`) now clears all cache types and shows detailed results.

### Symfony Components Used

| Component | Version | Purpose |
|-----------|---------|---------|
| `symfony/http-foundation` | ^7.4 | Request/Response handling |
| `symfony/http-kernel` | ^7.4 | Web front controller pipeline (`Kernel::httpKernel()`, listeners in `src/Core/Http/`) |
| `symfony/routing` | ^7.4 | Modern routing with attributes |
| `symfony/security-csrf` | ^7.4 | CSRF token protection |
| `symfony/event-dispatcher` | ^7.4 | Event system |
| `symfony/validator` | ^7.4 | Model validation |
| `symfony/dependency-injection` | ^7.4 | Service container |
| `symfony/form` | ^7.4 | Form handling |
| `symfony/translation` | ^7.4 | Internationalization |
| `symfony/cache` | ^7.4 | Caching |
| `symfony/config` | ^7.4 | Configuration handling |
| `symfony/dotenv` | ^7.4 | Environment variables |
| `symfony/yaml` | ^7.4 | YAML parsing |
| `twig/twig` | ^3.0 | Template engine |
| `phpmailer/phpmailer` | ^6.0 | Email sending |
| `phpoffice/phpspreadsheet` | ^2.0 | Excel/CSV file handling |

OpenAPI (`zircote/swagger-php`) is owned by the `api_base` plugin — see `plugins/api_base/composer.json`. JWT (`firebase/php-jwt`) was removed from core in v0.13.0; consumer plugins (e.g. OidcProvider) declare it when needed.

## PHP 8.2+ Features

FSFramework leverages modern PHP 8.2+ features throughout the codebase:

### Attributes (PHP 8)
```php
#[FSRoute('/api/users', methods: ['GET'])]
class api_users extends fs_controller { }

#[ApiResource(operations: [Operation::LIST, Operation::GET])]
class cliente extends fs_model {
    #[Assert\NotBlank(message: 'Name is required')]
    public $nombre;
}
```

### Typed Properties
```php
class MyController extends fs_controller
{
    protected \Symfony\Component\HttpFoundation\Request $request;
    protected bool $is_ajax = false;
    protected array $items = [];
    protected ?Empresa $empresa = null;
}
```

### Union Types
```php
public function processData(string|int $id): array|object
{
    // Handle both string and int IDs
}
```

### Match Expressions
```php
$inputType = match ($type) {
    'email' => 'email',
    'password' => 'password',
    'number', 'integer', 'money' => 'number',
    'textarea' => 'textarea',
    default => 'text',
};
```

### Named Arguments
```php
$constraints = self::constraints()
    ->length(min: 1, max: 100)
    ->email(message: 'Invalid email format')
    ->get();
```

### Constructor Property Promotion
```php
class UserAdapter implements UserInterface
{
    public function __construct(
        private object $legacyUser
    ) {}
}
```

## REST API System

La API REST usa un bootstrap mínimo en el core y delega todo el runtime en el plugin **`api_base`** (repositorio git separado).

### Entrada HTTP (core)

- [`api.php`](api.php) arranca el Kernel, conecta BD y delega en `$container->get('api.runtime')->handle()`
- Si `api_base` no está activo, responde `404` con `"API no habilitada"`

### Contratos declarativos (core en `src/Api/`)

```
src/Api/
├── Attribute/          # ApiResource, ApiField, ApiHidden, Operation
├── Auth/Contract/      # ApiAuthInterface, AllowedUserInterface, ApiLogInterface
└── Exception/          # ApiException, ValidationException, etc.
```

El core **no** incluye router, middleware ni transformadores de runtime.

### Runtime (plugin `api_base`)

```
plugins/api_base/
├── Init.php
├── config/services.php     # Registra servicio api.runtime
├── Api/
│   ├── Runtime/ApiRuntime.php
│   ├── Registry/ModelRegistry.php
│   ├── Endpoint/GenericModelEndpoint.php
│   ├── Resource/ResourceTransformer.php
│   └── Middleware/         # Auth, CORS, RateLimit
└── model/                  # Auth token, tablas api_*, paneles admin
```

### URL

```
/api.php/v1/{plugin}/{resource}
/api.php/v1/{plugin}/{resource}/{id}
```

Rutas especiales: `/`, `/health`, `/docs`, `/openapi.json`, `/plugins`

`/docs`, `/openapi.json` (y `/swagger.json`) y `/plugins` responden `404` salvo que un administrador active la «documentación pública» (clave `docs_public_enabled` de `api_security_settings`, desactivada por defecto) desde `admin_api_docs`. Además, la documentación de cada plugin es opt-in (`docs_enabled_{plugin}`). Solo un administrador puede cambiar ese interruptor. El visor de `admin_api_docs` no depende de él: obtiene el spec del propio controlador (`&spec=1`), solo con sesión y acceso a esa página.

### Definir recursos en plugins consumidores

```php
use FSFramework\Api\Attribute\ApiResource;
use FSFramework\Api\Attribute\ApiField;
use FSFramework\Api\Attribute\Operation;

#[ApiResource(
    operations: [Operation::LIST, Operation::GET, Operation::CREATE],
    version: 'v1',
    plugin: 'mi_plugin',
    resource: 'cliente',
    requiresAuth: true
)]
class cliente extends fs_model {
    #[ApiField(readable: true, writable: false)]
    public $id;

    #[ApiField(readable: true, writable: true)]
    public $nombre;
}
```

`ModelRegistry` escanea modelos activos con `#[ApiResource]` y expone CRUD genérico.

### Plugin de ejemplo

El repo `api_base` incluye `api_example` (desactivable) con un modelo `demo_item` de referencia.

### Instalación

1. Clonar/instalar el plugin `api_base` en `plugins/api_base/`
2. Instalar dependencias del plugin: `ddev exec composer install --working-dir=plugins/api_base`
3. Activar el plugin desde el panel de administración
4. Opcional: activar `api_example` para pruebas
5. Autenticación: tokens Bearer gestionados por `api_base`; login/OIDC en plugins satélite futuros

**Tests del plugin:**

```bash
ddev exec php vendor/bin/phpunit -c plugins/api_base/phpunit.xml
```

El suite **Plugins** del PHPUnit raíz también descubre `plugins/api_base/tests/`.


## Response Helpers

Via `ResponseTrait` in controllers (`fs_controller` already includes this trait):

```php
// JSON response
return $this->json(['status' => 'success', 'data' => $users]);

// Redirect
return $this->redirect('index.php?page=admin_home');
return $this->redirectToPage('admin_home', ['param' => 'value']);

// HTML response
return $this->html('<h1>Hello</h1>');

// Error responses
return $this->notFound('User not found');
return $this->forbidden('Access denied');
return $this->badRequest('Invalid parameters');

// File download
return $this->file($content, 'report.pdf', 'application/pdf');

// Empty response
return $this->noContent();
```

## Template System (Twig)

### Directory Structure
```
themes/
└── AdminLTE/
    └── view/
        ├── master/
        │   ├── Base.html.twig           # Base template with blocks
        │   ├── MenuTemplate.html.twig   # Layout with AdminLTE menu
        │   └── MenuBghTemplate.html.twig # Alternative layout
        ├── login/
        │   └── default.html.twig        # Login page
        ├── Macro/
        │   ├── Menu.html.twig           # Menu macros
        │   └── Utils.html.twig          # Utility macros
        ├── block/                       # Block templates
        ├── tab/                         # Tab templates
        ├── header.html.twig             # Header template
        └── footer.html.twig             # Footer template
```

**Note:** Themes are located in `/themes/` directory. The default theme is **AdminLTE**.
Templates use Twig syntax and are organized within each theme's `view/` folder.

### Available Variables in Templates
- `fsc` - Controller instance
- `app` - Application info
- `user` - Current user
- `menu` - Menu items
- `path` - Current path

### Twig Functions
- `trans(key, params)` - Translate text
- `csrf_field()` - CSRF token field
- `csrf_meta()` - CSRF meta tag
- `path(route, params)` - Generate URL
- `getLocale()` - Get current locale
- `getAvailableLanguages()` - List available languages

## Modern Controller Patterns

### Controller with Request Access
```php
class mi_modulo extends fs_controller
{
    public $items = [];
    
    public function __construct()
    {
        parent::__construct(__CLASS__, 'Mi Módulo', 'ventas', FALSE, TRUE);
    }
    
    protected function private_core()
    {
        // Access Symfony Request
        $request = $this->getRequest();
        
        // Handle POST
        if ($request->request->has('save')) {
            $this->save_data();
        }
        
        // Load data with GET parameter
        $page = $request->query->getInt('page', 1);
        
        // Check AJAX
        if ($this->isAjax()) {
            return $this->json(['data' => $this->items]);
        }
        
        $model = new mi_modelo();
        $this->items = $model->all($page);
    }
    
    private function save_data()
    {
        // Validate CSRF (automatic)
        if (!$this->isCsrfValid()) {
            $this->new_error_msg('Token inválido');
            return;
        }
        
        $data = $this->getRequest()->request->all('data');
        // Process...
    }
}
```

### Model with Full Validation
```php
class mi_modelo extends \fs_model
{
    use \FSFramework\Traits\ValidatorTrait;
    
    #[Assert\NotBlank(message: 'El código es obligatorio')]
    #[Assert\Length(max: 10)]
    public $codigo;
    
    #[Assert\Email(message: 'Email inválido')]
    public $email;
    
    #[Assert\PositiveOrZero]
    public $cantidad;
    
    public function __construct($data = FALSE)
    {
        parent::__construct('mi_tabla');
        if ($data) {
            $this->codigo = $data['codigo'] ?? null;
            $this->email = $data['email'] ?? null;
            $this->cantidad = $data['cantidad'] ?? 0;
        }
    }
    
    public function test(): bool
    {
        // Validate with Symfony
        if (!$this->validate()) {
            return false;
        }
        // Additional custom validation
        if ($this->codigo === 'ADMIN' && !$this->isValidAdminCode()) {
            $this->new_error_msg('Invalid admin code');
            return false;
        }
        return true;
    }
    
    public function save(): bool
    {
        if (!$this->test()) {
            return false;
        }
        
        // Dispatch events
        $dispatcher = \FSFramework\Event\FSEventDispatcher::getInstance();
        $event = $dispatcher->dispatchModelEvent('before_save', $this);
        if ($event->isCancelled()) {
            $this->new_error_msg($event->getCancellationReason());
            return false;
        }
        
        // Save logic...
        $result = parent::save();
        
        if ($result) {
            $dispatcher->dispatchModelEvent('after_save', $this);
        }
        
        return $result;
    }
    
    public function delete(): bool { /* ... */ }
    public function exists(): bool { /* ... */ }
}
```

## Important Notes

1. **This is a fork** of FacturaScripts with significant modifications and modern architecture
2. **Not 100% compatible** with base FacturaScripts plugins
3. **Plugins** in `/plugins/*/` are gitignored (each plugin has its own repository). AdminLTE is a **theme** in `/themes/AdminLTE/`, not a plugin
4. **Never commit**: `config.php`, `package-lock.json`, `node_modules/`
5. **PHP 8.2+ features**: Attributes, typed properties, union types, match expressions, named arguments
6. **Twig is primary** template engine. Default theme is **AdminLTE** in `/themes/AdminLTE/view/`, RainTPL supported for compatibility
7. **Lazy loading** for models available via `FS_LAZY_MODELS` constant
8. **Symfony 7.4** components are fully integrated and available
9. **API system** available via attributes - no manual route registration needed
10. **CSRF protection** is automatic but can be checked via `isCsrfValid()`

## Routing with PHP 8 Attributes

Located in `src/Attribute/FSRoute.php`:

```php
use FSFramework\Attribute\FSRoute;

#[FSRoute('/api/users', methods: ['GET'], name: 'api_users_list')]
class api_users extends fs_controller
{
    protected function private_core()
    {
        // Handle GET /api/users
        // Access route parameters via $this->request
    }
}
```

**FSRoute Parameters:**
- `path` - URL path pattern
- `methods` - HTTP methods array (GET, POST, PUT, DELETE, etc.)
- `name` - Route name for URL generation
- `requirements` - Parameter constraints (regex patterns)
- `defaults` - Default parameter values

## Database Operations

### Legacy Database Layer (fs_db2)

```php
// In controllers/models:
$result = $this->db->select("SELECT * FROM users WHERE active = " . $this->var2str(TRUE));

// With parameterized queries (recommended)
$result = $this->db->select("SELECT * FROM users WHERE id = ?", [$userId]);
$result = $this->db->exec("INSERT INTO users (nick, email) VALUES (?, ?)", true, [$nick, $email]);

// Get via Container
$db = \FSFramework\DependencyInjection\Container::db();
```

### Database Drivers

| Driver | File | Features |
|--------|------|----------|
| MySQL | `fs_mysql.php` | Full support with connection pooling |
| PostgreSQL | `fs_postgresql.php` | Full support with JSON operators |

### Schema Definition (XML)

Located in `model/table/*.xml`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<tabla>
    <columna>
        <nombre>id</nombre>
        <tipo>serial</tipo>
        <nulo>NO</nulo>
    </columna>
    <columna>
        <nombre>codejercicio</nombre>
        <tipo>character varying(4)</tipo>
        <nulo>NO</nulo>
    </columna>
    <restriccion>
        <nombre>ejercicios_pkey</nombre>
        <consulta>PRIMARY KEY (id)</consulta>
    </restriccion>
</tabla>
```

## Plugin System

### Plugin Structure
```
plugins/MyPlugin/
├── fsframework.ini          # Plugin metadata (required)
├── facturascripts.ini       # Legacy compatibility (optional)
├── Init.php                 # Initialization class (optional)
├── controller/              # Controllers (legacy)
├── Controller/              # Controllers (FS2025 style)
├── model/                   # Models (legacy)
│   ├── core/                # Model classes
│   └── table/               # XML schema definitions
├── Model/                   # Models (FS2025 style, PSR-4)
├── view/                    # Views (legacy - lowercase)
├── View/                    # Views (FS2025 - PascalCase)
├── themes/
│   └── AdminLTE/view/       # Theme template overrides/extensions
├── src/                     # Additional namespaced code
├── translations/            # Translations (YAML format, preferred)
├── Translation/             # Translations (FS2025 - JSON format)
├── config/
│   └── services.php         # DI container services
└── description              # Plugin description text
```

### Plugin Configuration

**fsframework.ini** (obligatorio para plugins FSFramework):
```ini
; fsframework.ini
version = 1
description = "My awesome plugin"
min_version = "0.4"
author = "Author Name"
author_url = "https://example.com"
require = ""
```

**facturascripts.ini** (opcional, para compatibilidad legacy):
```ini
; facturascripts.ini
name = 'my_plugin'
version = 1
min_version = 2017.901
description = 'My awesome plugin'
require = ""
```

### Registering Plugin Services
```php
// plugins/MyPlugin/config/services.php
return function(\Symfony\Component\DependencyInjection\ContainerBuilder $container) {
    $container->register('my_service', MyService::class)
        ->setPublic(true)
        ->setAutowired(true);
};
```

### Plugin Dependencies

The `require` field in `fsframework.ini` declares dependencies on other plugins (comma-separated):

```ini
; fsframework.ini
version = 1
description = "Invoice module"
min_version = "0.4"
require = "business_data, clientes_core"
```

Current dependency graph of core plugins:

```
business_data          (no dependencies — base data: empresa, ejercicio, serie, divisa)
catalogo_core          (no dependencies — catalogo: articulo, familia, fabricante, impuesto)
clientes_core          (depends on: catalogo_core, business_data)
facturacion_base       (depends on: clientes_core, catalogo_core, business_data)
presupuestos_y_pedidos (depends on: clientes_core, catalogo_core, business_data)
```

When extracting a shared domain (e.g., clients, products) into its own plugin:

1. Move the models, XML schemas, and translations together as a unit
2. The new plugin should NOT depend on higher-level plugins (e.g., `clientes_core` must not depend on `facturacion_base`)
3. Keep domain models focused — avoid mixing external integrations (accounting, cross-plugin relations) into core domain models
4. Consumers (`facturacion_base`, etc.) become dependents of the shared plugin, not the other way around

### Plugin Composer Dependencies (vendor/ MUST be committed)

Unlike typical Composer projects where `vendor/` is gitignored, FSFramework
plugins **MUST** commit their `vendor/` directory along with `composer.json`
and `composer.lock`. The plugin loader does NOT run `composer install` at boot:

```
Init.php → require_once __DIR__ . '/composer_autoload.php';
  → require_once __DIR__ . '/vendor/autoload.php';
```

A fresh clone of a plugin without `vendor/` will fail to load. The plugin
bootstrap (`composer_autoload.php`) writes an `error_log` directing the
operator to run `composer install` manually — for a plugin deliverable that
is not acceptable. The plugin system treats `vendor/` as part of the plugin
itself; `vendor/` is part of the shipping artifact.

**Rules**:

- NEVER add `/vendor/` to a plugin's `.gitignore`. The only Composer-related
  line that stays ignored is `/composer.phar`.
- Commit `composer.json`, `composer.lock`, and the full `vendor/` tree
  together whenever you add or update a dependency. Do not let the lockfile
  drift from the on-disk `vendor/`.
- When a plugin SDD adds a Composer dependency, its `tasks.md` MUST include
  the steps to `git add vendor/` and commit.
- The same convention applies to the core: `vendor/` is intentionally
  versioned (see the root `.gitignore` — `vendor/ se versiona a propósito
  para despliegues/actualizaciones sin composer install`).

### OpenSpec per Plugin (SDD ownership)

> **Regla arquitectónica del proyecto**: el código del core no debe contener
> restos de los plugins que se van implementando. Cada plugin es dueño de su
> propio ciclo de vida SDD.

**Ubicaciones canónicas**:

| Tipo de change | Ubicación del SDD completo | Ejemplos |
|---|---|---|
| Change **interno al plugin** (toca solo `plugins/{name}/`) | `plugins/{name}/openspec/changes/{name}/` + `plugins/{name}/openspec/specs/` | Nuevo modelo en tarifario, fix de import, refactor interno |
| Change **del core** (toca `base/`, `src/`, `controller/`, `model/` raíz, o convenciones que cruzan plugins) | `openspec/changes/{name}/` + `openspec/specs/` | Migración de `facturacion_base` a `catalogo_core`, fix de CSRF, refactor del container |
| Change **híbrido** (toca plugin + core) | El SDD vive donde vive el **beneficiario principal** (default: el plugin). Si el toque a core es incidental, referenciar desde el SDD del plugin. Si el toque a core es la pieza grande, abrir en core y referenciar al plugin. | Plugin nuevo que necesita registrar un servicio en el container del core |

**Regla práctica**: si el change **NO** modifica archivos fuera de
`plugins/{name}/`, todo el SDD vive en el plugin. El core solo recibe
cambios cuando el cambio **es** del core.

**Anti-patrón explícito**: ~~crear un `openspec/changes/{name}/` en el
core para trackear un change que solo toca el plugin~~. Eso contamina el
core y rompe el aislamiento. El plugin es el dueño; el core ni se entera.

**Config por plugin**: cada plugin con SDD propio debe declarar
explícitamente su `ownership: plugin-local` en
`plugins/{name}/openspec/config.yaml`, con `change_root` y
`archive_root` apuntando a su propio árbol. Ver
`plugins/tarifario/openspec/config.yaml` como referencia.

**Archivos típicos de un plugin con OpenSpec propio**:
```
plugins/{name}/openspec/
├── config.yaml          # ownership, scope, change_root, archive_root
├── specs/               # fuente de verdad de specs del plugin
│   └── {domain}/spec.md
└── changes/
    ├── {name}/          # cambios activos
    │   ├── specs/{domain}/spec.md  (delta)
    │   ├── tasks.md
    │   └── verify-report.md
    └── archive/         # cambios cerrados
        └── YYYY-MM-DD-{name}/
            ├── specs/...
            ├── tasks.md
            ├── verify-report.md
            └── archive-report.md
```

> **Nota sobre el dispatcher nativo**: `gentle-ai sdd-status` actualmente
> solo conoce el `openspec/` raíz. Para plugin SDDs hay que usar
> herramientas que entiendan el multi-openspec, o archivar manualmente
> con el skill `sdd-archive` pasándole el path completo del plugin.

> **Skill dedicado**: cuando se trabaje SDD sobre un plugin (cualquier
> fase: propose, spec, tasks, apply, verify, archive), cargar el skill
> `fsframework-plugin-sdd` (instalado en `.opencode/skills/` y mirror en
> `.cursor/skills/`). Encapsula la decisión de routing, las paths
> canónicas, el workflow de archive paralelo y la limitación del
> dispatcher nativo.

### Plugin Backup System

`fs_plugin_manager` provides automatic backup and restore when plugins are overwritten:

**API methods:**
- `has_backup($plugin_name)` — checks if a `{name}_back` directory exists
- `create_backup($plugin_name)` — copies plugin to `{name}_back`
- `restore_backup($plugin_name)` — replaces current plugin with backup
- `check_plugin_exists($plugin_name)` — returns plugin info if installed
- `detect_plugin_from_zip($zip_path)` — extracts name and version from a ZIP file

**Conventions:**
- Backup directories use the `_back` suffix (e.g., `plugins/mi_plugin_back/`)
- Plugins ending in `_back` are hidden from the plugin listing and cannot be activated
- Only one backup per plugin is kept; creating a new backup removes the previous one

**Installation flow with overwrite:**
1. User uploads a ZIP or clicks download
2. System detects if plugin already exists via `check_plugin_exists()`
3. If exists: plugin info is stored in `$_SESSION['pending_plugin']` and a confirmation modal is shown
4. On confirm: `create_backup()` is called, then the new version is installed
5. On cancel: temp file is cleaned up and session is cleared

### Portal Sections (Public Content)

Plugins can register public content sections in the portal via a `portal_section.php` file:

```php
// plugins/my_plugin/portal_section.php
function my_plugin_portal_section() {
    return [
        'titulo'    => 'My Section Title',
        'contenido' => '<p>HTML content for the public portal</p>',
        'orden'     => 50,  // Lower = appears first
    ];
}
```

The portal controller scans active plugins for `portal_section.php`, calls `{plugin_name}_portal_section()`, and renders the returned sections ordered by `orden`.

Portal configuration is stored in `tmp/portal_config.json` (no database dependency). Administrators can edit before/after content through the admin interface.

See `plugins/hola_mundo/` for a minimal working example.

## Plugin Development Best Practices

### Security Checklist for Plugins

Every plugin MUST follow these security rules:

1. **SQL Injection Prevention**: Always use `$this->db->var2str()` or prepared statements. Never concatenate user input into SQL queries.
2. **XSS Prevention**: Use Twig `{{ }}` for all outputs. Never use `|raw` with user-provided data.
3. **CSRF Protection**: All POST forms must include `{{ csrf_field() }}` and controllers must validate with `$this->isCsrfValid()`.
4. **Input Sanitization**: Use `$this->no_html()` for text, `filter_var()` for emails/integers, and Symfony Request typecasting (`getInt()`, `getString()`, `getBoolean()`).
5. **File Uploads**: Validate MIME type (not just extension), generate random filenames, store outside webroot.

### Performance Guidelines for Plugins

1. **Use CacheManager** for frequently queried data:
```php
$cache = \FSFramework\Cache\CacheManager::getInstance();
$data = $cache->get('my_plugin_data', fn() => $this->loadExpensiveData(), 300);
```

2. **Avoid N+1 queries**: Use JOINs or batch queries with `IN (...)` instead of looping queries.

3. **Lazy instantiation**: Only create model instances when actually needed, not in controller constructors.

4. **Invalidate cache on write**: After save/delete operations, clear related cache keys.

### Plugin Init Class Pattern

Plugins can register event listeners and Twig extensions via an `Init.php` class:

```php
<?php

declare(strict_types=1);

namespace FSFramework\Plugins\my_plugin;

use FSFramework\Event\FSEventDispatcher;
use FSFramework\Event\ModelEvent;

class Init
{
    public function init(): void
    {
        $dispatcher = FSEventDispatcher::getInstance();
        
        // Extend core behavior via events — never modify core files
        $dispatcher->addListener(ModelEvent::BEFORE_SAVE, function (ModelEvent $event) {
            $model = $event->getModel();
            if ($model instanceof \cliente) {
                // Plugin-specific validation or enrichment
            }
        });
    }
}
```

### Plugin Translation Convention

Use a plugin-specific prefix for all translation keys to avoid collisions:

```yaml
# plugins/MyPlugin/translations/messages.es.yaml
my-plugin-title: "Mi Plugin"
my-plugin-save: "Guardar"
my-plugin-error-required: "Campo obligatorio"
```

### Plugin Quality Checklist

Before publishing a plugin, verify:

- [ ] `fsframework.ini` has correct `min_version` and `require` dependencies
- [ ] All SQL uses prepared statements or `var2str()`
- [ ] All Twig outputs use `{{ }}` (no `|raw` with user data)
- [ ] All POST forms include `{{ csrf_field() }}`
- [ ] Models implement `test()`, `save()`, `delete()`, `exists()`
- [ ] `declare(strict_types=1)` in all modern PHP files (`Model/`, `Controller/`, `src/`)
- [ ] Administrator-only pages declare `#[AdminOnly]` (never the obsolete 4th `$admin` constructor flag)
- [ ] Translation keys have plugin-specific prefix
- [ ] Plugin-specific tests live in `plugins/<PluginName>/tests/`
- [ ] The plugin provides `plugins/<PluginName>/phpunit.xml` when isolated execution is useful
- [ ] XML schema defined for each new database table in `model/table/`
- [ ] Works on PHP 8.2 and 8.3

## Code Review Checklist

Applies to every review of a diff, by a person or an agent. Report only defects
that are reachable from the changed code, and do not repeat what PHPStan already
reports. Plugins are separate gitignored repositories: review each one from its
own root, because a diff of the core never shows them.

**Database**

- **Transactions do not nest.** `fs_db2::exec()` opens and commits its own
  transaction by default, so calling it after `begin_transaction()` commits the
  first statement and a later `rollback()` undoes nothing. Pass `FALSE` as the
  second argument, or, when the block calls model `save()`/`delete()`, use
  `set_auto_transactions(FALSE)` and restore the previous value in `finally`.
- The reverse also fails: MySQL connects with autocommit off, so
  `exec($sql, FALSE)` outside a transaction that someone commits is lost.
- Every exit from a transaction (early `return`, exception) commits or rolls back.
- `var2str()` protects values only. Column names, table names and `ASC`/`DESC`
  that come from the request need an allowlist.
- `select()` returns `false` on failure: check it before iterating or indexing.

**PHP semantics**

- `empty()` and truthiness treat `0`, `'0'` and `0.0` as missing. Check that a zero
  price, discount, stock or quantity is not discarded by mistake.
- `==` between values of different types. Require `===` for codes, tokens and
  permissions; `'1e3' == '1000'` is true.
- A caught `Throwable`/`Exception` that is neither logged nor reported, or that
  ends up returning success.
- cURL and HTTP calls without a timeout.

**Twig**

- `|raw` needs a trusted or sanitized source. Never on user data.
- Values inside JavaScript, including `onclick`/`onsubmit`, need `|e('js')`: the
  browser decodes HTML escaping before running the script, so plain `{{ }}` is
  not enough there.
- Internal POST forms include `{{ csrf_field() }}`. Forms posting to an external
  site must not include it, since that would leak the token.

## Documentation References

- [Translation System](docs/TRANSLATION.md) - Complete i18n documentation (YAML, JSON, pluralization, fallback)
- [Proposed Improvements](docs/MEJORAS_PROPUESTAS.md) - Future enhancements and modernization roadmap
- [Legacy Migration Roadmap](docs/reviews/legacy-migration-roadmap.md) - Migration guide from legacy components
- Symfony 7.4 Documentation: https://symfony.com/doc/current/
- Twig Documentation: https://twig.symfony.com/doc/

---

**Last Updated**: March 2026  
**Framework Version**: FSFramework with Symfony 7.4  
**PHP Version**: 8.2+
