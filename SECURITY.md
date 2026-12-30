# FSFramework Security

**Last updated:** 2026-12-26 (v0.40.13)  
**Scope:** Core framework + versioned core plugins (`business_data`, `catalogo_core`, `clientes_core`, `api_base`, `legacy_support`)

## Threat Model

| Threat | Surface | Mitigation |
|--------|---------|------------|
| CSRF on admin mutations | Legacy controllers, Twig forms | `CsrfManager` + `validateCsrf()` in `pre_private_core()` blocks every POST without a valid token. GET is never validated, so actions that change data must require POST |
| SQL injection | `fs_model`, plugins | Bound parameters (`?` + `bind_value()`) in the core models, checked by `tests/Base/ModelsBindEveryValueTest.php`; `var2str()` escaping remains in legacy code |
| XSS | Twig templates | Default auto-escape; `\|raw` only for trusted framework output |
| Session fixation | Login flow | `SessionManager::regenerateId()` after authentication |
| Weak passwords | Legacy installs | `PasswordHasherService` (argon2id/bcrypt); legacy SHA1/MD5 verified in core for automatic migration on login (`legacy_support` optional) |
| Open redirect | Post-action redirects | `SafeRedirect::validate()` / `SafeRedirect::redirect()` |
| API abuse | `api.php` / `api_base` | Bearer auth, rate limiting, CORS middleware |
| Information disclosure | DebugBar, error handlers | DebugBar local-IP only; stack traces only when `FS_DEBUG=true` |

## Security Controls

### CSRF

- Tokens via Symfony CSRF (`src/Security/CsrfManager.php`)
- Forms: `{{ csrf_field() }}` in Twig
- Controllers: `pre_private_core()` validates POST; invalid tokens skip `private_core()` in strict mode
- `FS_CSRF_SOFT` no longer disables validation; it only logs a warning
- `requireCsrf()` and `isCsrfValid()` return true on GET: check `isMethod('POST')` before changing data

### Content Security Policy

- Default policy in `src/Security/SecurityHeaders.php`
- `connect-src` includes required CDNs for source maps
- `unsafe-inline` retained temporarily for legacy inline JS — removal tracked as v2 requirement SEC-02
- Override via `FS_CSP_POLICY` or disable via `FS_DISABLE_CSP`

### DebugBar

- Renders only when `FS_DEBUG=true` **and** client IP is local (`fs_is_local_ip()`)
- Override: `FS_DEBUGBAR_ALLOW_REMOTE=true` (not recommended in production)

### Operator scripts (`cron.php`)

- CLI is always allowed. Over HTTP, `FS_CRON_TOKEN` in `config.php` makes the `X-Cron-Token` header mandatory
- Without a token only a loopback caller with no forwarding header is accepted. A reverse proxy on the same host that adds none (nginx without `proxy_set_header`) looks exactly like a local caller: set the token, or block the script as `nginx-sample.conf` does

### API (`plugins/api_base`)

- Entry: `api.php` → `api.runtime` service
- Disabled response: HTTP 404 JSON without stack trace
- Middleware chain: Auth → RateLimit → CORS (plugin-owned)

### PHP Settings in Production

The `php_flag` block in `.htaccess` only applies to `mod_php`. With PHP-FPM or
LSAPI set these in `php.ini` (in an FPM pool file the syntax is
`php_admin_flag[display_errors] = off`):

```ini
display_errors = Off
log_errors = On
expose_php = Off
allow_url_include = Off
```

`config.php` must be readable only by the PHP user and its group (`0640`).

### Legacy Passwords

- Core: `PasswordHasherService::verifyLegacyHash` verifies SHA1 (plain, salted, lowercased) and MD5, and migrates the hash to Argon2id on successful login; no plugin required
- Plugin: `legacy_support/LegacyCompatibility.php` remains as an optional delegation/telemetry layer; `fs_login` prefers it when present
- The weak-at-rest SHA1/MD5 hash on legacy installs is unchanged by where verification lives; migration happens at first successful login
- Offline remediation: `scripts/remediate-legacy-passwords.php`

## Milestone v0.12.0 Requirement Status

| REQ | Status | Phase |
|-----|--------|-------|
| AUDIT-01..03 | Complete | 8 |
| CSRF-01..04 | Complete | 9 |
| AUTH-03 | Complete | 9 |
| INJ-01..03 | Complete | 10 |
| HDR-01..03 | Complete | 11 |
| API-01..03 | Complete | 11 |
| AUTH-01..02 | Complete | 11 |
| DOC-01 | Complete | 11 |
| DOC-02 | Complete | 11 |

## Audit Artifacts

- Baseline: [`.planning/security/BASELINE-AUDIT.md`](.planning/security/BASELINE-AUDIT.md)
- Prior review: [`.planning/phases/02-code-review-command/02-REVIEW.md`](.planning/phases/02-code-review-command/02-REVIEW.md)
- Agent checklist: [`.cursor/skills/fsframework-security-review/SKILL.md`](.cursor/skills/fsframework-security-review/SKILL.md)

## Reporting Vulnerabilities

Report security issues privately to the project maintainer. Do not open public issues for unpatched vulnerabilities.

## Deferred Hardening (v2)

- Remove CSP `unsafe-inline` after AdminLTE inline JS migration (SEC-02)
- Drop SHA1/MD5 legacy password support with deadline (SEC-01) — verification is now core-owned for automatic migration, so "drop" means forcing resets rather than removing an optional plugin
- SonarQube gate in CI (SEC-03)
