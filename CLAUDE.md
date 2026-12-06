# Zanix ERP

Multi-tenant SaaS ERP. **Read `docs/ZANIX_ERP_SPEC.md` first**; it is the source of truth. Do not add features that are not in it; ask Aga instead.

**New to the project? Read `docs/DEVELOPING.md`**: how a change gets in (branch, PR, review, release), customer data and secrets, translations, and the gotchas we have hit.

## Stack
Laravel 13, PostgreSQL 16 (one database per tenant), stancl/tenancy 3, Redis (cache, sessions, queues). UI: moving from Filament 5 (Livewire 4) to React + TypeScript through Inertia, screen by screen (spec §3). React screens live under `/next` (`resources/js/inertia/`, routes in `routes/web.php`); interface words go through `App\Frontend\UiStrings` and `t()`.

## Layout
- Landlord DB (`central` connection): `owner_users`, `tenants`, `domains`. Migrations in `database/migrations/`.
- Tenant DBs (`tenant` connection, created from `tenant_template`): migrations in `database/migrations/tenant/`.
- Panels: `app` (ERP, `{subdomain}.ZANIX_DOMAIN`, guard `web`), `owner` (owner portal, `ZANIX_DOMAIN/owner`, guard `owner`). Shared settings in `App\Filament\ZanixPanel`.
- Provisioning: `App\Tenancy\TenantProvisioner` (also `php artisan zanix:tenant:create`).
- Brand files: `brand/`. Loader kit: `resources/zanix/` (registered as Filament assets).

## Metadata core (read before adding a doc type)
- Every document type is declared in code with `DocTypeDefinition` (see `app/Metadata/DocTypes/CoreDocTypes.php`) and registered in `MetadataServiceProvider`. Its table comes from a normal tenant migration. `zanix:metadata:sync` writes definitions into each tenant and fails if a column or a required index is missing.
- Never hand-write a Filament form or list per doc type: the generic pages (`/d/{doctype}`) build them from metadata.
- Child rows: a `child()` doc type (columns `parent_type`, `parent_id`, `parent_field`, `idx`) used through `FieldDefinition::table()`.
- Lifecycle: `submittable()` doc types need `name`, `docstatus`, `amended_from`. Business rules go in a `DocumentController` subclass (`prepare`, `beforeSubmit`, `onSubmit`, `beforeCancel`, `onCancel`), named with `->controller()`. Posting happens in `onSubmit`, reversal in `onCancel`; never delete.
- All writes go through `App\Metadata\DocumentService`, so the UI, imports and API share validation and messages.

## Hard rules (from the spec)
- Every change through a PR to `main` with tests; CI (Pint + PHPUnit on PostgreSQL) must pass. Never push to `main` and never merge your own PR: Aga merges ("Create a merge commit").
- Commits and PRs carry only the human author's name: no Claude co-author or "Generated with" lines.
- Never commit customer data (`/ERPNext Data/`, `/NLD/`) or secrets. Don't touch the production server; code reaches it only through releases.
- Never hard-code the domain: `config('zanix.domain')`.
- Digits are normalised to 0-9 everywhere (`App\Support\Digits`, `NormalizeDigits` middleware, `resources/zanix/zanix-erp.js`).
- Errors say what failed, why and how to fix it; unexpected errors show a reference code (`App\Support\ErrorReference`).
- UI strings in English via `__()`, with placeholders (never glue values into the English). Kurdish ships in `resources/translations/ckb.json` using `docs/reference/ckb-glossary.md`; the translation editor always wins. Learning Hub pages: English only, never machine-translated.
- Migrations are additive (expand, then contract in a later release).

## Local development
Herd serves `zanix.test` and `*.zanix.test`. `php artisan migrate`, `php artisan zanix:owner:create`, `php artisan zanix:tenant:create acme`. Tests: `php artisan test --parallel` (needs local PostgreSQL; database `zanix_testing`; each process gets its own copy and tenant prefix).
