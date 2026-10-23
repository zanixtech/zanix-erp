# Zanix ERP

Multi-tenant SaaS ERP. **Read `docs/ZANIX_ERP_SPEC.md` first**; it is the source of truth. Do not add features that are not in it.

## Stack
Laravel 13, Filament 5 (default theme, Zanix Red primary), Livewire 4, PostgreSQL 16 (one database per tenant), stancl/tenancy 3, Redis (cache, sessions, queues).

## Layout
- Landlord DB (`central` connection): `owner_users`, `tenants`, `domains`. Migrations in `database/migrations/`.
- Tenant DBs (`tenant` connection, created from `tenant_template`): migrations in `database/migrations/tenant/`.
- Panels: `app` (ERP, `{subdomain}.ZANIX_DOMAIN`, guard `web`), `owner` (owner portal, `ZANIX_DOMAIN/owner`, guard `owner`). Shared settings in `App\Filament\ZanixPanel`.
- Provisioning: `App\Tenancy\TenantProvisioner` (also `php artisan zanix:tenant:create`).
- Brand files: `brand/`. Loader kit: `resources/zanix/` (registered as Filament assets).

## Hard rules (from the spec)
- Every change through a PR with tests; CI (Pint + PHPUnit on PostgreSQL) must pass.
- Never hard-code the domain: `config('zanix.domain')`.
- Digits are normalised to 0-9 everywhere (`App\Support\Digits`, `NormalizeDigits` middleware, `resources/zanix/zanix-erp.js`).
- Errors say what failed, why and how to fix it; unexpected errors show a reference code (`App\Support\ErrorReference`).
- UI strings in English via `__()`; never machine-translate Kurdish/Arabic.
- Migrations are additive (expand, then contract in a later release).

## Local development
Herd serves `zanix.test` and `*.zanix.test`. `php artisan migrate`, `php artisan zanix:owner:create`, `php artisan zanix:tenant:create acme`. Tests: `php artisan test` (needs local PostgreSQL; database `zanix_testing`).
