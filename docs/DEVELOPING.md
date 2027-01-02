# Working on Zanix ERP

For anyone joining the project, and for their Claude Code. Read this once before your first change. `CLAUDE.md` holds the short version that Claude Code loads on every session; this file explains the why and the how.

## 1. Who decides

- **Aga** owns the product. **`docs/ZANIX_ERP_SPEC.md` is the source of truth**: read the sections for the area you touch before changing it.
- **Build only what the spec says.** If something is missing or unclear, ask Aga instead of inventing it. When he decides, record it in the spec with his name and the date, e.g. `(Aga, 2026-11-24)`, the same way the existing notes are written.
- Customers are real businesses in Kurdistan and Iraq, live on production. A bug in posting, stock or money reaches their books.

## 2. Getting started

1. Ask Aga to add you to the GitHub repository (`zanixtech/zanix-erp`).
2. Set up locally with the **README** (PHP 8.4, PostgreSQL 16, Redis, Composer, Node 22). Laravel Herd serves `zanix.test` and `*.zanix.test`.
3. Make an owner account and a test company: `php artisan zanix:owner:create`, then `php artisan zanix:tenant:create acme`. Open `http://zanix.test/owner` and `http://acme.zanix.test`.
4. Run the tests once so you know your setup works: `php artisan test --parallel` (needs the `zanix_testing` database).
5. For the React screens (`/next`): `npm install`, then `npm run dev` while you work (or `npm run build` once). Open `http://acme.zanix.test/next`.

You don't need access to the servers. Releases deploy themselves (section 5).

## 3. How a change gets in

1. **Branch from an up-to-date `main`**: `feat/<short-name>` for features, `fix/<short-name>` for fixes. One topic per branch; keep PRs reviewable.
2. **Write tests with the change.** Every behaviour change needs a test that would fail without it.
3. **Before pushing**: `vendor/bin/pint --dirty` and `php artisan test --parallel`; for React changes also `npx tsc --noEmit` and `npm run build`.
4. **Open a PR to `main`.** The description says what changes, why, and how it was checked (tests, screenshots for screens, a rendered PDF for print changes).
5. **CI must pass**: Pint, then PHPUnit on PostgreSQL 16, and the React type check and build (`.github/workflows/ci.yml`). The PHP tests run on four machines at once. On `main` and in a release they are not repeated when exactly the same code has already passed; if anything differs, they run.
6. **Aga (or Hunar) reviews and merges** with **"Create a merge commit"**. Never merge your own PR, and never push to `main` directly.

**Commits and PRs carry only the human author's name.** No `Co-Authored-By: Claude` lines and no "Generated with Claude Code" lines, even if Claude Code adds them by default. This is a project rule.

**Stacked PRs.** When one change builds on another that isn't merged yet, open the second PR with the first branch as its base. Make fixes on the lowest branch, then merge it upward (`git merge` into the branch above). GitHub moves a PR's base to `main` once the PR below it is merged; check that before merging.

## 4. Rules that are easy to break

**Data model (read `CLAUDE.md` → Metadata core).**
- Every document type is declared in code with `DocTypeDefinition`; its table comes from a normal tenant migration. Forms and lists are generated (`/next/d/{doctype}`): never hand-write a form per doc type. Only the sales invoice, the sales return, the quotation, the sales order and the delivery note have their own design (forms: `components/SalesInvoice.tsx`, `components/SalesReturn.tsx`, `components/Quotation.tsx`, `components/SalesOrder.tsx`, `components/DeliveryNote.tsx`; lists: `pages/Documents/SalesInvoices.tsx`, `pages/Documents/SalesReturns.tsx`, `pages/Documents/Quotations.tsx`, `pages/Documents/SalesOrders.tsx`, `pages/Documents/DeliveryNotes.tsx`; what they share: `components/DesignParts.tsx`, `components/SellingParts.tsx`, `components/DesignedList.tsx`), at Aga's request.
- **All writes go through `App\Metadata\DocumentService`**, so the screen, imports and the API share validation and messages.
- Business rules live in a `DocumentController` subclass. Posting happens in `onSubmit`, reversal in `onCancel`. **Never delete posted data**; cancel and amend.
- **Migrations are additive.** Add now, remove in a later release. Tenant migrations go in `database/migrations/tenant/`.

**Money and numbers.**
- Amounts are stored with 3 decimals. **Reports never round**: use `App\Printing\Money::exact()`, which shows the currency's decimals plus any stored ones (up to 3).
- Digits are always 0-9 (`App\Support\Digits`), even in Kurdish and Arabic.
- Use `bcmath` (`bcadd`, `bcmul` …) for money, never floats.

**Messages.**
- Errors say what failed, why, and how to fix it. Unexpected errors show a reference code (`App\Support\ErrorReference`).
- Never hard-code the domain: use `config('zanix.domain')`.

**Languages.**
- Write UI text in English with `__()`. Don't glue values into the English: use placeholders, `__('Pay :amount', ['amount' => $x])`, or the sentence can't be translated.
- Kurdish Sorani ships in `resources/translations/ckb.json`, with the agreed words in `docs/reference/ckb-glossary.md`. The deploy's `zanix:translations:scan` imports it. Anything typed in the owner portal's translation editor always wins and is never overwritten.
- When you add English strings, Kurdish can be added to `ckb.json` (keep every `:placeholder` and plural part; the I18n tests check this) or left for Aga's team in the editor. Arabic is done by people.
- **Learning Hub pages are written in English only** (`docs/learning-hub/en/`); people write the Kurdish and Arabic. Every module ships its English page in the same PR.

**Printing.**
- Customer print formats are sandboxed Twig rendered by mPDF. Images load only from the company's `storage/app/print-assets` folder or as data: URIs (`App\Printing\PdfAssets`), never from other paths or the network.
- Check a print change by looking at the PDF itself (`sips -s format png file.pdf` on macOS). Tests once missed a blank PDF.

## 5. Releases (Aga does these)

1. Aga publishes a **GitHub release** with a tag like `v1.0.9`.
2. `.github/workflows/release.yml` runs the tests, deploys to staging, then to production (production can wait for approval).
3. No customer moves yet. Aga publishes the release in **Owner portal → Releases**, and each customer's administrator updates when they choose. Mandatory releases update everyone after a deadline. Every update takes a backup first and restores it if anything fails.

## 6. Customer data and secrets

- **Never commit customer data.** ERPNext backups used for imports live in `/ERPNext Data/` and `/NLD/`, which are git-ignored. Keep it that way for any new folder.
- **Never commit secrets**: `.env`, tokens, passwords, two-factor recovery codes (`/owner-recovery-codes.txt` is ignored).
- **The production server is shared with other live websites and an ERPNext installation.** Don't change anything on it without Aga. Code reaches it only through releases.
- Importing a customer from ERPNext: `php artisan zanix:erpnext:import` (see `docs/owner/erpnext-import.md`).

## 7. Where things are

| What | Where |
|---|---|
| Product and engineering spec | `docs/ZANIX_ERP_SPEC.md` |
| Doc type definitions | `app/*/…DocTypes.php`, registered in `MetadataServiceProvider` |
| Business rules per document | `app/**/Controllers/*Controller.php` |
| Reports | `app/Reports/` |
| Printing | `app/Printing/`, `resources/views/print/` |
| Translations | `app/I18n/`, `resources/translations/` |
| ERPNext importer | `app/ErpNext/` |
| Screens (React through Inertia) | `resources/js/inertia/` (pages, components), `app/Http/Controllers/Next/`, `app/Http/Middleware/HandleInertiaRequests.php`, `app/Frontend/` |
| Sidebar and screen list | `app/Navigation/` |
| Guides for the owner team | `docs/owner/` |
| Learning Hub pages | `docs/learning-hub/en/` |
| Artisan commands | `php artisan list zanix` |

## 8. Tests

- `php artisan test --parallel`. Each process gets its own copy of the test database and tenant prefix.
- Most feature tests extend `Tests\Feature\Metadata\MetadataTestCase` (a ready tenant with an admin) or `Tests\Feature\Accounting\AccountingTestCase` (plus a company, chart and fiscal year).
- `zanix:translations:scan` takes about 40 seconds. Run it once per test, not several times.

## 9. Gotchas we have hit

- Inside a tenant, `storage_path()` points to that tenant's own storage, not the shared one.
- Seed or browser scripts must not call `auth()->login()` or leave sessions behind: each account can be signed in on only 2 devices. Delete the sessions your scripts create.
- In a sandboxed shell, `curl` to a Herd site may need `--resolve acme.zanix.test:80:127.0.0.1`.
- `zanix:metadata:sync` fails when a doc type's column or required index is missing: add the migration first.
- React screens: every word the interface shows itself goes in `App\Frontend\UiStrings` (with `__()`) and is read with `t()`; a word that isn't listed stays English (the browser console warns in `npm run dev`). Labels the server already translates (sidebar, fields, messages) come in the page's props.
- A new route group needs the same middleware list as its neighbours in `routes/web.php` (sign-in guard, 2FA policy, demo restrictions, session security).
- Feature tests that open a React page call `$this->withoutVite()` (CI's PHP job has no build).
- Old addresses (`/d/…`, `/owner/…`, `/portal/…`) redirect to the React screens through `App\Http\Controllers\Next\OldAddress`; links in code come from `App\Frontend\ReactUrl` and `App\Documents\DocumentUrls`. `DocumentFormTest` opens every doc type's form.
- Business code (controllers, reports, jobs, notifications) doesn't know about the screens: fields a report or button asks for are `App\Forms\Input`, messages are `App\Notices\Notice` (`send()` for the screen, `sendToDatabase()` / `toDatabase()` for the bell, `App\Frontend\Bell`), and document links come from `App\Documents\DocumentUrls`.

## 10. For Claude Code

- Read `CLAUDE.md`, this file, and the spec sections for the area before changing code.
- Ask the person you work with before anything outside the request: new features, production, deleting data, rewriting git history, releases.
- Follow section 3 for every change: branch, tests, Pint, PR. Don't merge.
- No Claude attribution in commits or PRs.
- When a decision is made that the spec doesn't cover, suggest recording it in the spec with the person's name and date.
