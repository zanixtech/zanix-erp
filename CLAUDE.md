# Zanix ERP

Multi-tenant SaaS ERP. **Read `docs/ZANIX_ERP_SPEC.md` first**; it is the source of truth. Do not add features that are not in it; ask Aga instead.

**New to the project? Read `docs/DEVELOPING.md`**: how a change gets in (branch, PR, review, release), customer data and secrets, translations, and the gotchas we have hit.

## Stack
Laravel 13, PostgreSQL 16 (one database per tenant), stancl/tenancy 3, Redis (cache, sessions, queues). UI: React + TypeScript through Inertia (spec §3; Filament was removed in phase 6). Screens live under `/next` (`resources/js/inertia/`, routes in `routes/web.php`, controllers in `app/Http/Controllers/Next/`); interface words go through `App\Frontend\UiStrings` and `t()`. Older addresses redirect through `App\Http\Controllers\Next\OldAddress`.

## Layout
- Landlord DB (`central` connection): `owner_users`, `tenants`, `domains`. Migrations in `database/migrations/`.
- Tenant DBs (`tenant` connection, created from `tenant_template`): migrations in `database/migrations/tenant/`.
- Areas (`App\Frontend\Area`): ERP (`{subdomain}.ZANIX_DOMAIN/next`, guard `web`), owner portal (`ZANIX_DOMAIN/next/owner`, guard `owner`), customer portal (guard `portal`). The sidebar comes from `App\Navigation\Screens`.
- Provisioning: `App\Tenancy\TenantProvisioner` (also `php artisan zanix:tenant:create`).
- Brand files: `brand/`. Loader kit: `resources/zanix/`.

## Metadata core (read before adding a doc type)
- Every document type is declared in code with `DocTypeDefinition` (see `app/Metadata/DocTypes/CoreDocTypes.php`) and registered in `MetadataServiceProvider`. Its table comes from a normal tenant migration. `zanix:metadata:sync` writes definitions into each tenant and fails if a column or a required index is missing.
- Never hand-write a form or list per doc type: the generic React pages (`/next/d/{doctype}`) build them from metadata. The exceptions are the sales invoice, the sales return, the quotation, the sales order and the delivery note (Aga, 2027-01-02): `DocumentController::screen()` names the design (`components/SalesInvoice.tsx`, `components/SalesReturn.tsx`, `components/Quotation.tsx`, `components/SalesOrder.tsx`, `components/DeliveryNote.tsx`), which lays out the same metadata fields; their lists are `pages/Documents/SalesInvoices.tsx`, `SalesReturns.tsx`, `Quotations.tsx`, `SalesOrders.tsx` and `DeliveryNotes.tsx` (`App\Selling\DesignedList`). Don't add others without asking Aga.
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
