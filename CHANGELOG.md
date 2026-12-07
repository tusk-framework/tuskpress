# Changelog

All notable changes to `tuskpress/tuskpress` are documented in this file.

## [0.1.0] - 2026-12-07

### Added
- Engine-managed RoadRunner runtime (`tusk start`) with Docker Compose setup and smoke tests (`#2`).
- Targeted security and quality regression tests (`P0SecurityHardeningTest`, `QualityHardeningTest`).

### Security & Changed
- **P0 Security Hardening (`#9`)**: resolved CSRF enforcement (`CsrfMiddleware`), RCE/path traversal in plugin & theme loaders, admin/API authorization checks, and XSS escaping across admin/API views.
- **Quality & Container Hardening (`#10`)**:
  - Configured `Dockerfile` to run as non-root `USER tusk` with writable runtime/upload directories.
  - Hardened `SessionMiddleware` (`/healthz` bypass and `; Secure` on HTTPS / `X-Forwarded-Proto: https`) and `SessionGuard` (`session_regenerate_id(true)` on login/logout).
  - Updated `EntityManagerFactory` to honor `APP_DEBUG` and `DB_PORT`.
  - Updated `AuditLogger` to support PSR-3 `LoggerInterface` with control-character sanitization and `error_log` fallback.
  - Removed hardcoded admin seed from `migrations/schema.sql` and documented `JWT_SECRET` in `.env.example`.
  - Migrated `MySqlCommentRepository`, `MySqlTermRepository`, and `MySqlMediaRepository` to Doctrine DBAL via `EntityManagerInterface`.
  - Cleared `phpstan-baseline.neon` (0 PHPStan level-8 errors).
- **Dependencies & Docs (`#11`)**: bumped `tusk-framework/framework` to `v1.2.0`, bumped `tusk-engine` base image to `v0.3.5`, and organized SDD reports under `docs/superpowers/sdd/`.
