# Copilot Instructions

## Shared Instruction Baseline

- `AGENTS.md` is the canonical source for the shared project rules.
- Keep this file and `.cursor/rules/*.mdc` aligned with `AGENTS.md` whenever a shared or permanent rule changes.
- Use this file for the concise derived baseline, `AGENTS.md` for the detailed guide, `.cursor/rules/fs-framework-general.mdc` for the always-on Cursor baseline, and specialized Cursor rules for topic-specific operational detail.
- Do not allow shared guidance to drift between VS Code/Copilot and Cursor.

## Development Environment

- This repository uses `ddev` as the mandatory local development environment.
- Do not suggest or run plain `php`, `composer`, or `vendor/bin/phpunit` on the host unless the user explicitly asks for it.
- For PHP scripts and commands, always use `ddev exec php ...`.
- For Composer commands, prefer `ddev exec composer ...`.
- For PHPUnit, prefer `ddev exec php vendor/bin/phpunit ...`.
- If the task depends on the local web environment or services, assume `ddev start` must be running.

## FSFramework Baseline

- Stack baseline: PHP 8.2+ (prefer 8.3), Symfony 7.4, Twig 3, PHPUnit 11.
- Respect the split between legacy code in `base/`, `controller/`, `model/` and modern PSR-4 code in `src/`.
- Keep the core Symfony-first: prefer modern Symfony 7.4 services and leave legacy compatibility in thin bridges or wrappers.
- Prefer Twig for new views, Symfony-based services and the container for modern code, and keep legacy naming and compatibility conventions where touching old code.
- Prefer framework helpers already present in the project: `ValidatorTrait`, response helpers, event dispatcher, translator, cache manager, and the plugin system conventions.

## Security And Quality

- Never concatenate unsanitized user input into SQL; use prepared statements or the framework escaping helpers when working with legacy queries.
- Escape output by default. In Twig use `{{ }}` and only allow raw HTML from trusted sources.
- Keep CSRF protection in mutating POST flows.
- Administrator-only pages declare the class-level `#[AdminOnly]` attribute (`FSFramework\Attribute\AdminOnly`); the obsolete 4th `$admin` constructor flag is NOT a declaration source. Admin-only pages are never role-grantable and are filtered from listings, refused by `fs_rol_access::save()` and skipped by the non-admin menu.
- Add or update PHPUnit coverage for business logic changes, especially in `src/` and reusable model/service code.
- Keep plugin-specific tests inside `plugins/<PluginName>/tests/`; the root PHPUnit configuration auto-discovers them when the plugin is present.
- When reviewing a diff, apply the "Code Review Checklist" in `AGENTS.md` (nested transactions with `fs_db2::exec()`, zero values lost to `empty()`, JavaScript escaping in Twig).
- Keep changes minimal, consistent with FSFramework conventions, and compatible with the existing plugin architecture.

## Plugin And Core Dependencies (vendor/ IS committed)

- `vendor/` is versioned in BOTH the core and every plugin. Do NOT add `/vendor/` to any `.gitignore`. The only Composer-related line that stays ignored is `/composer.phar`.
- `composer.json`, `composer.lock`, and the full `vendor/` tree are committed together. A fresh clone must boot without running `composer install`.
- Each plugin's `composer_autoload.php` requires `vendor/autoload.php`; without it, the plugin fails to load (see `AGENTS.md` → "Plugin Composer Dependencies").
- When a plugin SDD adds a Composer dependency, its `tasks.md` MUST include the `git add vendor/` and commit step.

## Maintenance Rule

- Update `AGENTS.md` first when changing shared guidance, then synchronize this file and the affected Cursor rule files in the same task.
- If a change only affects a specialized topic, update the owning Cursor rule and touch this file only when the shared baseline changes.