# Zanix ERP: Product and Engineering Specification

> **Handover document for Claude Code.** Version 1.6, written 2026-10-01 from the planning conversation between Aga (owner) and Claude; updated 2026-10-17 with Aga's answers to the 11 gaps found while drawing the Zanix ERP Map, again on 2026-10-17 with Aga's answers to the 24 gaps from the spec audit, and again on 2026-10-17 with Aga's answers to the 16 gaps found by comparing Zanix with ERPs used in Iraq and Kurdistan, and again on 2026-10-17 with Aga's choice of UI framework (Filament v5), and again on 2026-10-19 with Aga's brand assets and loader kit (§4.14), and again on 2026-10-23 with Aga's answers for the first new client (partner shares, variants, bundles, item code, referral codes).
>
> **How to read this file**
> - Everything here was **decided by Aga** unless it is tagged **[PROPOSAL]** (Claude suggested it and Aga did not explicitly confirm or reject it) or **[OPEN]** (not decided yet).
> - Do not add features that are not in this document. If something is ambiguous, pick the simplest option consistent with this spec, note the assumption in the PR description, and ask Aga or Hunar in review.
> - Treat the "Rules" sections as hard requirements that apply to every module.

---

## 1. Product summary

**Zanix ERP** is a multi-tenant SaaS ERP in the spirit of ERPNext, but **more advanced and more dynamic**: forms, fields and workflows are configurable at runtime by customers without code.

- **Customers:** businesses in all industries (retail, wholesale, garages, restaurants, factories and others), mainly in Iraq/Kurdistan. Currencies IQD and USD are central.
- **Delivery model:** each customer signs up on the marketing website and gets their own system at `company.<main-domain>` with its **own separate database**.
- **Scale target:** 100K to 500K+ records per table must stay fast.
- **Languages:** Kurdish Sorani, English and Arabic at launch (RTL and LTR), with more languages addable as data.
- **Launch scope:** **nothing is published until everything in this document is built.** Then the whole product launches. The timeline is long, and Aga accepts that.
- **First real users:** Aga has a few existing customers running ERPNext. They will be migrated to Zanix ERP once it is ready (see §9.4). They are the first real testers.

## 2. Team and workflow

- **Team:** Aga (owner, product decisions), Hunar (Aga's business partner and co-developer), and Claude (Claude Code, developer).
- **Every change goes through a pull request.** No direct pushes to the main branch.
- **Automated tests are mandatory.** Every feature ships with tests. Nothing merges unless all tests pass in CI (GitHub Actions).
- **Human review:** one other person (Aga or Hunar) reviews and approves each PR before merge.
- **Documentation rule:** Claude writes each module's Learning Hub / wiki page **in English only**, shipped in the same work as the module. Humans write the Kurdish and Arabic versions and make the videos. **Claude must never machine-translate documentation.**
- **Language of UI strings:** Claude adds English UI strings (as translation keys/data); Kurdish and Arabic translations are filled in by humans through the translation editor (§4.3).
  - **Kurdish Sorani shipped by Zanix (Aga, 2026-11-29):** at Aga's request Zanix translated the screens, messages, form labels and choices into Sorani, and corrected Filament's own Kurdish (`resources/translations/ckb.json`, terms in `docs/reference/ckb-glossary.md`); to be reviewed by a native speaker. The deploy's translation scan imports it as "file" translations, so anything people write in the translation editor wins and is never overwritten. The Privacy Policy and Terms of Service are translated too (Aga, 2026-11-29), to be reviewed before they are relied on; the English version is the reference. Learning Hub pages are still written by humans.

## 3. Stack and hosting

| Area | Decision |
|---|---|
| Backend framework | **Laravel** |
| UI | **Moving from Filament to React (Hunar, 2026-12-06; Aga approves by merging the change that starts it):** new screens are **React with TypeScript, served by Laravel through Inertia.js**, styled with Tailwind in the Zanix brand colours, and signed in with the same Laravel session as today. Screens move over one at a time (plan: "Zanix ERP: replacing Filament with React"); every screen has moved, and Filament and Livewire were removed in phase 6 (2026-12). The React build is made by the release workflow (the servers don't run Node). |
| Database | **PostgreSQL** |
| API | Clean, documented API from day one for every feature (a Flutter mobile app comes later, and an open API is a product feature) |
| Server | **Hostinger VPS KVM 2** (already bought), Linux |
| Staging | Starts on the same server; split onto its own server later if needed |
| Edge | **Cloudflare** in front (DDoS protection, WAF), HTTPS everywhere |
| Code hosting | GitHub, **[OPEN]** repository not created/attached yet |
| Main domain | **[OPEN]** to be decided by Aga |
| Brand colours | **Decided (2026-10-19):** see §4.14. Primary colour Zanix Red `#C8102E` |
| Mobile app | Later, in **Flutter**, consuming the same API |

**Performance requirements** (from the 100K to 500K+ records target):
- Indexes on every column used for filtering, sorting and joining.
- Pagination everywhere; no screen or API loads unbounded record sets.
- No N+1 queries (eager loading).
- Queues for heavy work: reports, imports, stock recalculation, exports, backups, emails.
- Custom field storage must be indexable and fast at scale. Do not use an unindexed EAV/JSON design (see §4.2).

**Backups:** in addition to on-server backups, backups must be **copied off the server** (daily), so one server failure cannot lose customer data. Backups are encrypted.

## 4. Architecture

### 4.1 Multi-tenancy

- **One PostgreSQL database per customer (tenant).** A central/landlord database holds tenants, plans, subscriptions, releases and owner-portal data.
- Each tenant is served on its own **subdomain**: `company.<main-domain>`.
- **Signup auto-provisions** a tenant: create the database, run migrations, create the admin user and company, activate the subdomain, then start the setup wizard (§5.1).
- Each tenant database records **which application version it runs** (needed for per-tenant updates, §4.8).
- **Multi-company:** one tenant can contain multiple companies. Branches and warehouses exist within companies.
- **Modules are installable/uninstallable per tenant.** Uninstall means **turn off and hide**; data is kept and comes back if the module is turned on again. A module cannot be turned off while other enabled modules depend on it (for example Accounting).
- **Plan limits** are enforced per tenant: number of users, companies, storage, and which modules are available (§8.1).

### 4.2 Metadata core (the "dynamic" layer). Build this first.

This is what makes Zanix "more dynamic than ERPNext". Every module's forms, lists and documents are drawn from this core, so features here work everywhere without per-module code.

Requirements:
- **Custom fields** on any document type, added by the customer at runtime.
- **Forms**: configurable form layouts.
- **Workflows / approvals**: configurable approval workflows per company (for example purchase orders needing manager approval).
- **Naming series**: configurable document numbering per company (for example `INV-2026-0001`).
  - **Customer and supplier IDs (Hunar, 2026-12-16):** typed by hand, or left empty to be numbered **CUST-0001**, **SUP-0001** and on. A number already typed by hand is skipped. Every company gets these two numberings unless it set up its own.
- **Per-user hidden fields**: each user can hide **optional** fields on any form for themselves only. **Required fields can never be hidden.**
- **Per-user default values**: each user can set a default value for any field, filled in on new records.
  - Admins can also set defaults **per role or per company** (for example the default warehouse for all cashiers). The user's own default wins.
- **Data model should map cleanly from ERPNext doctypes** (to support migration, §9.4).
- Custom field values must be stored so they can be indexed, filtered and sorted at 500K+ rows.
- **UI rule:** forms and lists are **generated from metadata at runtime** by one generic React form and list (§3). Do not hand-write a separate form per document type; module-specific behaviour hooks into the generic page. The one exception is the **Sales Invoice** (Aga, 2027-01-02, §6.3), whose own form and list lay out the same metadata fields.

### 4.3 Internationalisation (i18n) and RTL

- Launch languages: **Kurdish Sorani, English, Arabic.** Future examples: Kurdish Badini, Kurdish Kurmanji, Persian, Turkish, Spanish, French, Chinese.
- **Adding a language must not need code.** Translations are stored as **data** in the database with a **translation editor screen**.
- **Per-user language**: each user chooses their own UI language.
- **RTL and LTR**: every screen and every printed document must flip correctly for RTL languages (Sorani, Arabic, Persian, Badini).
- **Translatable data:** names such as item names or custom field labels can have a value per language (for example an Arabic invoice prints the item's Arabic name).
- **Calendar: Gregorian only.**
- The screens switch to RTL automatically for RTL locales. Laravel's own built-in strings must also be translatable; add missing ones through the translation editor.

### 4.4 Digit normalisation (hard rule)

All **Arabic-Indic digits (٠١٢٣٤٥٦٧٨٩)** and **Persian/Extended digits (۰۱۲۳۴۵۶۷۸۹)** are converted to Western digits **0–9** on all input, to prevent data corruption.
- **Client side:** converted as the user types, so they see 0–9 immediately.
- **Server side:** normalised again before saving. This also covers imports, the API, and pasted text.
- Data is always stored with 0–9.

### 4.5 Audit trail

- Every document shows its **full activity log at the bottom of the document itself**, like ERPNext: who created, changed (field-level before/after), submitted, cancelled, printed or emailed it, and when.
- Separate **security log** (§4.9) for logins, failed attempts and permission changes.

### 4.6 Printing

- **Any document can be printed in any enabled language**, independent of the user's screen language (for example an English screen printing an Arabic invoice).
- **Print templates are user-editable** (a print designer, like ERPNext's print formats).
- Printed output must handle RTL correctly.
- **Barcode and price labels** can be printed (§6.2).
- POS receipts print to any printer the OS can print to (§6.4).
- **Total in words:** invoices, payments and cheques can show the total in words in the print language (for example "Two million five hundred thousand Iraqi dinars only"). Kurdish and Arabic number wording is written by humans as language data, never machine-translated.
- **Second currency for reference:** a print option shows the document total in a second currency at the document's exchange rate (for example an IQD invoice also showing "about $850 at 1,470"). It is display only and never changes the saved amounts.
- **Tax numbers** of the company and of the customer or supplier print on invoices (§6.1).

### 4.7 Notifications and messaging

Channels: **in-app notifications, email, Telegram, WhatsApp (manual, see below).**

- **Outgoing email** is sent from **each customer's own email account**, configured per customer.
  - The **platform's email is used only if the customer explicitly selects it.**
  - **No automatic fallback.** If neither is configured, nothing is sent and the user gets a clear message telling them to set up email.
- **Telegram** notifications are supported through **one Zanix Telegram bot** for the whole platform. Each user links their own Telegram account to it with a one-time code shown in Zanix.
- **WhatsApp: no WhatsApp Business API and no links.** A "Send via WhatsApp" button **downloads the document PDF** and **opens WhatsApp** (desktop) with the contact's number and a prepared message. The user attaches the PDF and presses send.
  - **On phones and tablets**, use the device's **share menu** instead: the PDF is passed straight to WhatsApp through the system share sheet, with the prepared message.

### 4.8 Updates and release pipeline

**Release pipeline:**
1. Code lives on GitHub. A version is released as a GitHub release (for example `v1.4`) with release notes.
2. **GitHub Actions** runs all tests. If any fail, nothing ships.
3. It deploys to **staging** (sample tenants) first.
4. It deploys to the **live server alongside the current version**. No tenant is moved yet.
5. The release appears in the **owner portal**. Aga marks it **mandatory or optional**, edits the notes, and presses **publish**. Only then do tenants see it.

**Per-tenant self-update:**
1. Current and new versions run side by side on the server; each tenant DB records its version.
2. After sign-in, the tenant admin sees a **popup with release notes**, marked mandatory or optional.
3. Clicking update takes an **automatic full backup** of that tenant first.
4. The tenant is briefly paused, its **migrations run**, and it switches to the new version. Other tenants are not affected.
5. A **health check** runs. If anything fails, it **auto-restores the backup and rolls back** to the old version.
6. **Mandatory updates auto-apply after a deadline** Aga sets.
7. While it runs, everyone in the company sees a **progress bar** with the steps (getting ready, backup, data, what is new, the check); the page opens Zanix by itself when it is done (Aga, 2027-01-02).

**Migration safety rule:** migrations are **additive and safe**. A release never deletes or renames existing columns/tables/data in the same step as introducing the replacement (expand, then contract in a later release).

### 4.9 Security

- **Network:** Cloudflare DDoS protection and WAF; HTTPS everywhere.
- **Isolation:** separate database per tenant.
- **Encryption:** sensitive fields encrypted at rest in the database; **backups encrypted**.
- **Login protection:** rate limiting on login, temporary lockout after failed attempts, **alerts on sign-in from a new device**.
- **Two-factor authentication:** authenticator app (Google Authenticator or similar) **or** a code by email. Each company can **enforce** 2FA for some roles or everyone. **2FA is ON by default for admin users.**
- **Session management:** users see where they are signed in and can sign out other devices.
- **Device limit:** each user can be signed in on **at most 2 devices at once** (stops several staff sharing one login). Signing in on a third device asks the user to sign out one of the others.
- **Idle logout:** automatic sign-out after inactivity, timeout configurable per company.
- **Security log:** every login, failed attempt and permission change is recorded.
- **Support access** (Aga's team logging into a tenant): the **customer must grant access first**; it is **time-limited**, every action is **logged and visible** to the customer, it is **revocable** at any time, and **support staff must use 2FA**.
- Follow **OWASP** practices; keep dependencies updated.
- **Login is by email** (not username or phone).

### 4.10 Error handling (hard rule for every module)

- **Never silent, never generic.** No "something went wrong".
- Every error says **what failed, why, and how to fix it.** Example: "Not enough stock: Item A has 5 in Main Warehouse, you entered 8."
- Errors are shown **at the exact field or row**, highlighted, not only as a banner.
- Errors are shown **in the user's language.**
- **Unexpected errors** show a friendly message with a **reference code**; full technical details are logged for admins and Aga's team.

### 4.11 Permissions

- Must be **clear to understand and easy to use.**
- Based on **roles**, plus restriction by **branch** and **warehouse** (who sees which data).
- Permission changes are recorded in the security log.

### 4.12 Document lifecycle and dates

- Posting documents follow the **ERPNext lifecycle: Draft → Submitted → Cancelled → Amended.** A draft can be edited or deleted freely. A submitted document **cannot be edited**; to fix it, the user cancels it (which reverses its postings) and creates an amended copy.
- **Backdating:** entering a document dated in the past is allowed **only for users with that permission**. When a backdated stock document changes the cost of later transactions, stock values and cost of goods sold are **recalculated in the background** (queued).

### 4.13 Platform features used by all modules

- **Attachments** (files and images) on records, with a **storage limit configurable per customer**.
- **Global search** across the system and **keyboard shortcuts**.
- **Reports:** all needed fixed reports per module, **plus a user report builder**.
  - **Customer reports from NLD (Hunar, 2026-12-16):** besides Accounts Receivable, the customer's General Ledger and Late Payers: a **Customer Ledger Summary** (each customer's opening balance, invoiced, returned, paid, discounts and closing balance for a period, from the books; filters by customer, group, territory and sales person), **Sales and Discounts** (each invoice from its discounts through returns and discounts after the sale to what was collected and is still owed) and **Free Items Given** (free rows per customer or item, at the price list and at stock cost).
  - **Customer Statement (Hunar, 2026-12-20):** one customer's account line by line (each invoice, payment, return and discount, with the opening, running and closing balance), from the books like the General Ledger. It opens for anyone who may see customers, so a sales rep can show a customer their statement without seeing the rest of the accounts.
- **Data import** (for example from Excel).
- **Open API and webhooks** for third-party developers.
- **Home dashboards per role** with charts and to-dos; **users can rearrange them**.
- **Home (Aga's design, 2027-01-01):** the first page, named **Home**. Each person sees only what their roles allow.
  - **Today's date**, one line on what matters most, and the buttons Record payment, New purchase and New invoice.
  - **Money strip:** cash and bank, plus what customers owe, less what suppliers are owed, and what is left once all is settled, in the company's currency and about how much in its second currency, with the rate used.
  - **Needs attention:** missing exchange rates, batches expiring, overdue invoices, bills due, cheques, follow-ups and drafts, each with a button that opens it.
  - **Cash in the next 30 days:** today's cash, plus what customers owe and less what suppliers are owed on the day each is due, with the cheques in hand on their dates. What customers are already late with is not counted; late bills count as paid today. A company can set a **safe level** (someone who may edit the company): Home warns when cash would fall below it.
  - **Sales:** this month against the same days of last month, and six months as bars. **Who owes you:** what is owed by how late it is, and the customers to ask first; **Remind** opens their oldest late invoice with Send via WhatsApp ready.
  - **Customise home and menu** (foot of the page) changes the cards and the order of the menu, for that person only.
  - Not in it yet, because Zanix has nothing behind them: items below their reorder level, and quotations waiting for approval.
- **Search box (Aga's design, 2027-01-01):** on top of every ERP screen: pages, customers, items, suppliers and everyday documents, only what the person may open.
- **Sidebar (Aga, 2026-11-04; his design of 2027-01-01):** each module has an icon in its own colour. Home and All apps come first, then **Trade** (Selling, POS, Buying, Stock, Items), **Business** (Accounting, CRM, Reports) and **Settings and users** (setup, settings, users). Long modules have headings inside, and everyday documents come first. **Each user can put the modules of a part in their own order** (Customise home and menu, on Home).
  - **One module open at a time (Aga, 2027-01-02):** opening a module closes the one before. A long module shows its everyday screens, then "8 more" with the rest under their headings. The module the open page belongs to is tinted while it is closed. The sidebar stays as the user left it (what is open, how far it is scrolled) when they go from page to page, and a list stays marked while one of its documents is open.
- **All apps (Aga, 2026-11-04 as "Desktop"; his design of 2027-01-01):** a page of its own, separate from Home. It shows the user's **quick actions** (buttons such as "New Sales Invoice"), their **shortcuts** (tiles for the lists, reports and screens they open most) and **every module as a card** with its main screens; a card opens to show all of them. Each user chooses and orders their quick actions and shortcuts ("Edit shortcuts"); only what their roles allow can be chosen.
- **Branding:** light mode, dark mode, company logo, themes.
- **Fully responsive UI:** phones, tablets/iPads, laptops, PCs and big monitors.
- **Backups:** customers can create and restore their own backups; a **safety backup is taken automatically before any restore.**
- **Recurring documents:** auto-repeat invoices, expenses and similar (for example monthly rent).
- **AI features:** not in scope. Future versions only.
  - **Future idea (Aga, 2026-10-24): AI chart-of-accounts assistant in the setup wizard.** An optional third choice next to "Iraqi" and "Standard": a short chat (Claude) asks about the business (trade, restaurant, services, manufacturing; Iraqi reporting; partners; stock, branches, foreign currency) and proposes a chart built **on the Iraqi or standard chart** plus fitting sub-accounts. The user sees the proposed tree, unticks or renames accounts and confirms before anything is created; writes go through the normal account rules. Official Iraqi accounts are never renamed or moved, only extended. Only answers about the business type are sent, no financial data.

### 4.14 Branding (Zanix brand, decided 2026-10-19)

Aga supplied the brand files. They are in `/mnt/project-files/brand/`:
- `zanix-brand-assets.zip`, unpacked to `zanix-brand-assets/` (read its `README.txt` first).
- `zanix-loader-kit-preview.html`: the loader kit for the ERP, with a live demo of every variant and the full CSS and script.

**Colours** (source of truth: `zanix-brand-assets/brand-colors.css`):

| Name | Hex | CSS variable | Use |
|---|---|---|---|
| Zanix Red | `#C8102E` | `--zanix-red` | Primary colour; browser `theme-color` |
| Deep Red | `#7A0E1E` | `--zanix-deep-red` | Darker red (hover, pressed, emphasis) |
| Ink | `#1C1517` | `--zanix-ink` | Main text; dark-mode background |
| Graphite | `#5E5457` | `--zanix-graphite` | Muted text |
| Orbit Grey | `#CDBFC2` | `--zanix-orbit` | Lines, borders, the mark's orbits |
| Blush | `#F6C9CF` | `--zanix-blush` | Light red tint |
| Paper | `#FAF8F7` | `--zanix-paper` | Light background |

- Zanix Red is the **primary** colour of every screen (Tailwind theme, from `config('zanix.colors')`, §3).
- Light and dark mode both stay (§4.13). The loader kit's dark values are Ink `#1C1517` background, white lines, `#6A5D60` orbits, `#B8ACAF` text and `#262022` cards.
- **Fonts:** the loader kit's labels use **IBM Plex Mono**. In RTL (Kurdish, Arabic) the labels switch to the UI font, with no letter spacing or upper-casing. The Zanix **wordmark** is set in Space Grotesk; vector wordmark files are **[OPEN]** (not in the zip yet, see its README).

**Logo, favicon and icons** (all in `zanix-brand-assets/`):
- `mark/svg/`: the mark in full colour, on dark, on red, mono black and mono white, plus a simplified `small` mark for sizes under 64 px. PNG renders are in `mark/png/`. Prefer SVG.
- `favicon/`: copy to the web root of the ERP, the owner portal and the website, with the `<head>` tags listed in the README (`theme-color` `#C8102E`).
- `app-icon/`: for the PWA now and the Flutter app later (§9.3).
- `social/`: profile pictures for social accounts.
- Product name in the UI stays **Zanix ERP**. Each customer's own company logo still appears on their printed documents and their branding settings (§4.13); the Zanix brand is the product's.

**Loader kit (required for every loading state):**
- No dependencies; the CSS and the `ZanixLoader` script are in `zanix-loader-kit-preview.html`. A simpler standalone page loader is in `zanix-brand-assets/loader/zanix-loader.html`.
- Variants, and when to use each:
  - **page:** opening Zanix, and a page that takes more than 2 seconds. `ZanixLoader.page.show()` / `.hide()`.
  - **modal:** blocking pop-up for actions the user must wait for (posting, importing). `ZanixLoader.modal({ title, message })`.
  - **cover:** over a table, form or card that stays in place while it refreshes or saves. `ZanixLoader.cover(el)`.
  - **inline:** an empty card or panel waiting for data (dashboards, charts, tabs). `ZanixLoader.inline(el)`.
  - **row:** one-line compact status for toolbars, footers and side panels. `ZanixLoader.row(el, { label })`.
  - **button:** spinner inside a button; reacts at once, keeps the button's width and blocks double clicks. `ZanixLoader.button(btn, { label })`.
- Every call returns a handle with `.done()` and also accepts `{ until: promise }`. Inline, row, cover and modal wait 250 ms before appearing and stay at least 450 ms, so fast requests don't flash.
- **Light and dark:** `theme` option `null` (light), `'dark'`, or `'auto'` (follows the system). Wire it to the user's light/dark setting.
- **RTL:** `dir: 'rtl'` for Kurdish and Arabic labels. Labels are translated text from the translation system (§4.3), never hard-coded English.
- Respects the user's **reduce motion** setting, and uses `role="status"`, `aria-live` and `aria-busy` for screen readers. Keep these.
- **Clicks don't cover the screen (Aga, 2026-12-31):** the page stays in sight until the next one is ready, with a thin red line at the top; a button that saves or submits shows a small spinner and can't be pressed twice. The mark builds itself once, when Zanix is opened in a tab; a reload shows it only until the page is ready. Inertia's own progress bar is off (`resources/js/inertia/lib/waiting.ts`).
- **Menu pages load ahead (Aga, 2026-12-31):** a page starts loading when the mouse rests on its menu item, so the click feels instant. It is used only within 5 seconds and dropped after any save; reports and the till don't load ahead. Loading ahead shows no notices and never writes to the session.
- **Lists open at once (Aga, 2027-01-01):** the first 50 choices of a form's link fields (customer, item, warehouse) load in one request just after the form opens, so the first click shows them. The page remembers each list until it is left and refreshes it in the background. Typing searches what is loaded straight away, and the server adds the rest. Nothing is kept after the form is closed, and a list that depends on the company is loaded again when the company changes.
- Forms, tables and actions use the kit's other variants while they wait, instead of default spinners.

## 5. Onboarding

### 5.1 Setup wizard
- Runs after signup.
- The customer **chooses the chart of accounts at signup**: the Iraqi unified chart (the default) or the standard simple chart (decided with Aga 2026-10-25). The same choice is in the owner portal's New customer and on the command line. Accounts can be added or renamed later. The wizard asks the user for everything else (company details, currency and so on).
- **Owners / partners:** the wizard asks how many owners the business has and each one's share (for example two owners at 50/50). It creates each partner's capital and withdrawal accounts (§6.1) and saves the shares on a partner record that can be changed later.
- **Optional sample data** (example items and customers to try things out), which can be deleted later.

## 6. Modules

Each module below ships with its tests and its English Learning Hub page.

### 6.1 Accounting (core; cannot be uninstalled while others depend on it)
- **Chart of accounts:** a default COA applied at setup; users can **edit it or design their own easily**. An account with entries keeps its root type and currency; an account that is a default can't be deleted; the company's default accounts and customers' receivable accounts are in the company's currency (Aga, 2027-01-01).
- **Multi-currency like ERPNext**, with **daily exchange rates** (IQD and USD are the main pair).
- **Rounding: none.** Totals are **never rounded** (no IQD rounding to 250 or similar).
- **Decimals:** all amounts are **stored exactly to 3 decimal places**. Each currency is **displayed** with its usual decimals (IQD 0, USD 2), but display never changes the saved value or totals. **Reports never round (Aga, 2026-11-24):** they show the usual decimals plus any further decimals an amount really has, up to the stored 3 (an IQD amount of 113,333.333 shows as such, not 113,333).
- **Exchange rates:** each company **types its own daily rate** (the Iraqi market rate differs from the central bank rate). If nobody enters a rate for today, **yesterday's rate is used and a reminder is shown**.
- **Prices in another currency:** an item can be priced in one currency (for example USD) and sold in another (IQD); it converts automatically at today's rate.
- **Mixed-currency payments:** one payment can be made in two currencies (for example $100 plus 50,000 IQD), both in POS and in the Payment document.
- **Cancelled documents are reversed, never deleted.**
- **Default chart of accounts:** the **Iraqi unified accounting system** (النظام المحاسبي الموحد) by default, with a **simple international chart** as a choice at signup (§5.1).
  - Its account names show in the user's language: Arabic (the official names), English and Kurdish Sorani (translated by Zanix at Aga's request, 2026-10-26; to be reviewed by an accountant). Account names are translatable like item names (§4.3). A name a customer typed, or an account they renamed, is never overwritten; corrections to Zanix's translations reach the other customers with the next release.
- **Closing the year:** an admin closes a fiscal year with a **closing entry that moves the year's profit or loss to retained earnings** (like ERPNext's Period Closing Voucher). Zanix **reminds the admin when it is time to close the year**.
- **No cancelling documents dated in a closed fiscal year.** Example: in March 2027 nobody can cancel an invoice dated December 2026 once 2026 is closed. This is **not** period locking: new entries (including corrections dated in the open year) are still allowed.
- **Period locking: NOT wanted.** Do not build closing/locking of past periods.
- **Taxes:** configurable tax setup, **enable/disable per company**. A return gives back the tax its invoice charged, whatever the switch says now.
  - **Tax per item or item group** (Iraqi sales tax applies only to some goods, for example 20% on recharge cards, 15% on cars and travel tickets, 10% at deluxe restaurants and hotels). Prices can be entered **including or excluding tax**.
  - **Withholding tax** on both sides, like ERPNext's Tax Withholding Category: deducted from supplier invoices/payments, and tracked when a customer withholds from what they pay (for example an oil company paying 10M IQD minus 3.3%).
  - **Tax numbers:** each company, customer and supplier stores its tax identification number (the unified number Iraq's tax office issues), printed on invoices.
  - **E-invoicing:** Iraq has no rule yet that software must send invoices to the tax office. Build nothing for it now; Claude watches for news and raises it if a rule appears.
- **Official financial statements:** balance sheet and income statement in the **Iraqi unified accounting system format**, printable in Arabic, and convertible to **IQD** for a company whose main currency is USD (annual statements must be in Arabic and IQD).
- **Cost centres and budgets** (spending per branch or project, with budget limits).
- **Recurring documents.**
- **Petty cash** (small cash boxes per employee or branch).
- **Cheques:** post-dated cheques **received and issued**, with **due-date reminders**.
- **Bank reconciliation:** match bank statements against entries (payments are matched through the Payment document).
- **Payments (money in and out):** both of the following.
  - A **Payment document**, like ERPNext's Payment Entry, for receiving from customers and paying suppliers. One payment can cover **several invoices**, **part of an invoice**, or be an **advance** before any invoice exists. Cheques, bank transfers and **currency exchange differences** go through it, and bank reconciliation matches against it.
    - **Payment on account (Aga, 2026-12-22):** after choosing the customer the form shows their outstanding balance and open invoices; **Auto allocate** shares the money received over their oldest invoices (by due date, then invoice date), the last one possibly in part, and the rows stay editable. What isn't allocated stays the customer's credit; **Allocate credit to invoices** on the submitted payment uses it later on their oldest invoices, recorded per invoice and posting nothing again (company currency only, as for an invoice's "Use advances and credit"). The invoice field lists the customer's unpaid and partly paid invoices (number, date, total, outstanding, currency) as soon as it is focused, leaving out ones already in another row; changing the customer clears the rows after a confirmation. The Customer Statement shows a payment once, at its full amount, with the invoices it paid.
  - A **"paid now" option** on sales/purchase invoices and in POS that **automatically creates the Payment document** in the background, so shops get a one-step flow and the accounting stays the same.
- **Payment terms and due dates** (for example "pay within 30 days") on invoices, with an **aging report** showing who is overdue and by how long.
- **Customer who is also a supplier:** the two can be **linked** so the user sees **one net balance**.
- **Fixed assets** (cars, machines, buildings) with **automatic depreciation**.
- **Payment methods:** each company lists its own methods (for example cash, FIB, ZainCash, FastPay, Qi Card, bank card, bank transfer), **each linked to its own account** in the chart of accounts. POS shift close shows each method separately. This only records how money came in; there is no link to the wallet apps.
- **Exchange offices / money transfers:** exchange offices work like bank accounts in the Payment document, with a **transfer fee** that posts to an expense account (for example paying a Turkish supplier $20,000 through an Erbil exchange office for a $60 fee).
- **Partners:** each partner has their own **capital and withdrawal accounts in the chart of accounts**. Withdrawals during the year post to the partner's withdrawal account, and a **year-end profit split** (for example 60/40) posts each partner's share to their capital account. Each partner's **share % is stored on a partner record** (editable later; shares must add up to 100%), and the split uses it. Set up in the wizard (§5.1).
- Fiscal year handling as needed for the above.

### 6.2 Inventory / Stock
- Items and warehouses.
- **Item code and item name are separate.** The item code is unique and can be typed by hand or auto-numbered by a naming series (each company chooses). The item name is translatable (§4.3). Items can be searched by code, name or barcode. **Barcodes are separate** from the code, and an item can have several. Matches ERPNext's `item_code` / `item_name` (§9.4).
- **Stock costing method chosen per company** (for example FIFO or moving average).
- **Negative stock: configurable per company.**
- **Batch and serial numbers with expiry dates.**
- **Multiple units of measure**, and users can add new UoMs (for example buy in cartons, sell in pieces).
  - **Selling in sets (Aga, 2026-12-27):** a set of the same item is a unit (Set = 6), with its own price and its own **barcode**. The till sells it by scanning that barcode or choosing the unit on the line, online and offline, and takes returns in it. An item's units reach its variants, also when added later, and the variants page sets a price per piece or per set, for one variant or for all the variants shown. A set of different items is a product bundle.
  - **Editing variants' prices (a client, through Aga, 2026-12-30):** the variants page takes prices while variants are made, for one row or for all of them, and edits each variant's prices afterwards. They are the item prices themselves, so the page, Item Price, invoices and tills always agree. A variant without its own price shows the main item's.
- **Item variants:** users create their own **attributes** (for example colour, size, material, style) and their values. An item template can use **several attributes at once**, and the system generates the combinations (for example Red / L / Cotton / Slim). Each variant has its **own item code, barcode, price and stock**. Reports can show each variant or add them up by template.
  - **Simpler variants and an Items module (Aga, 2026-12-22):** items, item prices, price lists, pricing rules, item groups, attributes, brands and units are shown together under **Items** in the sidebar (their own module still decides plans and permissions). An item's **Create variants** opens one page: choose the attributes that apply to the item (each becomes a column), then one row per variant with its name, its values, a barcode and prices on one or more price lists. An attribute can **allow several values** in one variant (for example a plan's modules). A variant's code is the item's code and its name (ZANIX-ERP-STARTER); without a name it is named after its values ("Red / L") and coded from their short codes, which are now optional. **Fill in every combination** adds a row per combination of the ticked values for shops with many sizes and colours, as Shopify, Square and Zoho do; the rows can be removed or edited before saving. All rows are saved together or not at all.
  - **One question on the item form, and deleting items (Aga, 2026-12-27):** the form asks *No variants*, *Has variants* or *Is a variant of another item*; attributes are chosen on the variants page, and a variant only picks its value for each. Variants have one level: a variant can't have variants. The variants page filters by value. Deleting an item deletes its prices, and an item with variants goes with all of them or not at all. An item any document uses is kept: Zanix says where it is used and offers to disable it.
- **Product bundles** (ERPNext Product Bundle style, shown under **Items**): several items sold as one product. A bundle has **no stock of its own**. Selling it takes its **component items** out of stock, and its cost is the components' cost.
  - **A bundle on one page (Aga, 2026-12-31):** the user types a name, the items with their quantities, a price and optionally a barcode. Zanix makes the item the bundle is sold as. The price is set by the user and is that item's ordinary price in the main selling price list, so the bundle page and Item Price always agree; other price lists are set under Item Price. The page shows what the items cost one by one, and the bundle's price doesn't follow them. A bundle that was used can't be deleted, only disabled. Bundles made before keep their item. Items that keep no stock (services, software) can be in a bundle too (Aga, 2026-12-31): nothing leaves stock for them, and a bundle of only services is sold like a service. A main item with variants, another bundle, and items with batch or serial numbers can't.
- **Barcode and price label printing.**
- **Landed costs** (shipping, customs added to item cost).
- **Stock counts** that adjust stock automatically.
- **Stock transfers** between warehouses and branches (for example 50 boxes from the Erbil warehouse to the Sulaymaniyah shop). Goods on the road show as **"in transit"** until the receiving side confirms they arrived, so nothing is counted twice or lost.
- **Item images (optional; Aga, 2026-10-26):** an item can have one image: an attached PNG, JPG or WEBP marked as the item image (like the company logo). Quotations, sales orders, delivery notes and sales invoices have a tick box **"Show item images when printed"**; when ticked, the print and PDF show a small copy of each item's image on its line. Off by default; a company or role can make it the default (§4.2). The choice carries along the selling chain.

### 6.3 Selling and Buying

**Document chain (confirmed):**
- Selling: **Quotation → Sales Order → Delivery Note → Sales Invoice → Return**
- Buying: **Purchase Request → Purchase Order → Purchase Receipt → Purchase Invoice** (and returns)

Rules:
- Each company **configures which steps it uses**.
- Each document is created from the previous one **with one click**; nothing is typed twice. Documents stay linked, and status shows progress (for example "half delivered, not yet invoiced").
- When a step is skipped, **the next document does the skipped step's job** (for example a shop's Invoice also removes stock).
- **Stock and accounting are always posted exactly once**, whichever path is used.
- **Which document posts what (ERPNext style, confirmed):** the **Delivery Note** removes the stock and posts its cost (cost of goods sold); the **Sales Invoice** posts the sale and the customer receivable. On the buying side, the **Purchase Receipt** adds the stock and its value; the **Purchase Invoice** posts the supplier payable. When the delivery or receipt step is skipped, the invoice does both.
- Examples: a shop goes straight to Invoice; a wholesaler uses Order → Delivery → Invoice; a contractor uses Quotation → Invoice.

Also:
- **Territories (Hunar, 2026-12-01):** like ERPNext's Territory, a tree of areas (All Territories › Erbil › Erbil Zone 1) that can go as deep as needed. Each customer can have a territory, optional and separate from its customer group (a Cosmetics customer in Erbil and one in Slemani share the group and differ in territory). As in ERPNext, leads have one too, and quotations, sales orders, delivery notes, sales invoices and returns take the customer's territory (always the customer's, not chosen per document, Hunar 2026-12-11; a return keeps its invoice's; documents saved without one take it when their customer gets one); pricing rules can be limited to a territory and its zones; a **Sales by Territory** report and a territory filter on Accounts Receivable. Imported from ERPNext with the customers and invoices.
- **Accounts per customer and territory (Aga and Hunar, 2026-12-01, for NLD):** as in ERPNext, each customer can have its own receivable account per company; invoices, returns and payments use it (else the company's). Each territory can have, per company, a receivable, sales, cost-of-goods and discount account (its sales and cost-of-goods accounts always go on its invoices' lines, as in NLD's ERPNext, even over one chosen on a line; Hunar, 2026-12-14), a warehouse, a cash payment method (used when a payment, an amount paid now or a refund doesn't say how; chosen by Aga and Hunar, 2026-12-02) and a usual discount (% or amount); a zone without its own uses the territory above it. New customers in a territory get its receivable account. Selling documents have a discount on the whole document; with a discount account the sale is booked at its full amount and the discount apart (ERPNext's discount accounting). Imported from ERPNext (Party Account, NLD's "Territories Account", each invoice's "Debit To").
- **Stock account per warehouse (Hunar, 2026-12-23):** as in ERPNext (NLD's "Ranya Stock" on Ranya Warehouse), a warehouse can have its own stock account, so each shop's stock shows apart on the balance sheet; a warehouse without one uses its parent group's, then the company's. Every stock posting (purchases, sales, returns, stock entries, reconciliations, landed costs, recalculations) uses the warehouse's account; a transfer between warehouses on different stock accounts posts the value from one to the other. Once stock has moved in a warehouse its stock account can't change (the value already posted would stay on the old one): make a new warehouse with the account and transfer the stock. Imported from ERPNext (each warehouse's Account).
- **Price lists and discounts** (for example wholesale and retail prices, discounts per customer).
  - **Prices on document lines (Aga, 2026-12-31):** the unit and rate show on the line as soon as the item is chosen, and follow the item, unit, customer and price list until the user types their own. A line without a price says why (no price in this list, and which list has one; a price that starts later; another unit; no exchange rate). A line's discount is a percentage **or** an amount off the **row's total** (Aga, 2027-01-02; before, off the price of one unit), never both: 10 at 2,500 with 7,500 off is 17,500. Billing part of an order gives its part of the amount; an amount counts against the role's maximum discount like a percentage. A new item price starts on the main selling price list.
- **Discount after the sale (Hunar, 2026-12-16, as on NLD):** a submitted sales invoice still owed can be given a discount ("Give Discount"). It is its own document (Invoice Discount): the discount account is debited and the invoice's receivable account credited for its customer, at the invoice's exchange rate; what the invoice owes drops and the invoice itself stays. It counts in the user's maximum discount, is refused on an invoice with taxes (a return is used instead), and blocks cancelling the invoice until it is cancelled.
- **Customer Balance Transfer (Hunar, 2026-12-24):** moves what customers owe from one receivable account to another of the company, e.g. from Accounts Receivable to a shop's own Debtors account after its customers were moved to the shop's territory. Each customer's balance is taken from the books up to the transfer's date (invoices, payments, returns, credit and opening entries alike) and posted out of the old account and into the new one with the customer on both lines, so statements and aging stay right. Left empty, it fills in every customer with a balance in the old account whose receivable account is now the new one (optionally only a territory and its zones, or one customer). Each customer's receivable account must already be the new one. Their invoices and returns kept in the old account are kept in the new one from then on, so payments, returns and discounts on them post there; the transfer lists them. A document whose amount was moved can't be cancelled until the transfer is; the transfer can't be cancelled once something was posted for those customers after it (a new transfer back is made instead).
- **Customer Adjustment (a client, through Aga, 2026-12-30):** what a customer owes is raised (**They Owe More**) or lowered (**They Owe Less**) without an invoice, with a reason (Opening Balance, Bad Debt, Goodwill Discount, Correction, Other). It posts to the customer's receivable account, with the customer on the line, against an income, expense or equity account; left empty, the account is the one last used for that reason in the company (for an opening balance at first the chart's own). Cash and bank accounts are refused: money really paid is a Payment. In the company's currency. Lowered, it pays the customer's oldest unpaid invoices, and what is left stays as their credit for later ones; raised, it is owed like an invoice until a payment's or return's credit is used on it. It shows on the customer's statement, the aging, a payment's outstanding balance and the home page. Cancelled, never deleted: what it paid is owed again. **Adjust Balance** on the customer's page makes and submits one in a step, for those allowed to submit it. Suppliers have none yet, and the customer portal's "Owed" counts invoices only.
- **Sales invoice form (Aga, 2027-01-02):** the sales invoice has its own design instead of the generic form. The fields, their rules and who may change them stay the doc type's.
  - In order: customer (with what they owe and what is late), date and currency; items with one box to scan or search; payment; **More options** and **Accounting details**, closed until needed; and a bar with the total, what is paid now, what is left, and **1. Save**, **2. Submit**.
  - A submitted invoice has one card at its side with its status, amounts, details and timestamps (Aga, 2027-01-02).
  - On a large screen it uses the whole width (Aga, 2027-01-02).
  - **Who delivers?** (Aga, 2027-01-02): under More options, in a company with sales vans: one of its vans, or the customer collects. It only says who takes the goods; stock leaves from the warehouse chosen for the goods.
  - **Free quantity:** a line can give goods free, in its own or another of the item's units. They leave stock on a line of their own and aren't charged. Their cost goes to the **Account for Goods Given Free**, or else with the cost of goods sold. They count as a discount against the user's maximum. Not for items with serial numbers.
  - **Payment:** all now, part now, or later. The rest is due by the customer's terms, in 7 days, in 30 days, on a date, or **in parts**: payments each with a date and an amount, which must add up to what is left.
  - **Manager approval** is for the invoice as the manager saw it: changing the customer, items, prices, discounts or the payment asks again.
  - **My sales invoice form:** each user switches parts on or off and chooses what new invoices start with, for themselves only.
- **Sales invoice list (Aga, 2027-01-02):** the list has its own design too. Permissions, filters and the address work as on every list.
  - **Tabs** with how many invoices each holds: All, To collect, Late, Drafts, Needs review, Paid, Cancelled. The counts follow the search and the filters. An invoice can be in two (a late one is also to collect).
  - **Search** by invoice number or customer (name, code or phone). Filters start with from, to and currency.
  - **Each row** has the invoice with its date, the customer, when the next payment is due ("3 days late"; a sale in parts is late once one part is), the total, what is left, the status, and its next step: **Continue** a draft, **Receive** a payment (opens the invoice with Add Payment), **Review** a till sale, or **Print**. A step the user may not take isn't shown.
  - Under the table: how many invoices were found and what is left to pay on all of them, per currency.
  - **More:** export to Excel (everything found), **Choose columns** (for the user only), My form and, for administrators, Customize form. Territory shows from the start in a company that uses territories.
- **Item page (Aga, 2026-12-30):** in tabs: Details (picture, the item, its other units right under the stock unit, variants, description), Barcodes, Defaults and Taxes. A tab that holds a table shows how many rows it has.
- **Layout updates:** a form a company never arranged itself follows the layout of the version it is on; one it arranged under Customize Form keeps the company's order.
- **Customer page (Aga, 2026-12-30):** in tabs: Basic Info, Contact, Payment & Credit, Address, Default Accounts, Status. A saved customer opens on **Connections**: in the user's company, what they were sold, owe, paid, are owed and returned, then their latest invoices, payments and adjustments, each with "See all". Only documents the user may see are counted and listed; the balance is the customer statement's, shown to those who may see invoices or payments.
- **Customer notes (Aga, 2027-01-01):** a **Notes** tab on a saved customer, in two parts.
  - **Notes & files:** notes with files (picked, dropped or pasted), newest first, pinned ones on top. Who may see the customer reads them; who may change the customer writes them; a note is edited or deleted by its writer or an administrator.
  - **Private details:** emails and passwords, API keys, servers and the like, with a web address, private notes and files (key and certificate files too, up to 10 MB). Only administrators and roles with **"Sees customers' private details"** (off by default) see that they exist. Username, secret, private notes and files are **encrypted at rest**. The page never carries a secret: it is fetched when shown or copied, hides again after 30 seconds, and every view, change and deletion goes to the security log. They are not a document type, so lists, search, the API, webhooks, reports and the activity log never have them, and the data export leaves them out (its README says so). Secrets are kept exactly as typed: the one exception to digit normalisation (§4.4).
- **Pricing rules / promotions** like ERPNext (for example buy 2 get 1 free, or 10% off one brand this week).
- **Discount and refund controls:** a **maximum discount per role**; **refunds need a manager PIN**; a **warning when selling below cost**.
- **Returns:** the user chooses a **cash refund** or **credit kept on the customer's account**.
- **Sales return form (Aga, 2027-01-02):** the sales return has its own design, like the sales invoice. The fields, their rules and who may change them stay the doc type's.
  - In order: which sale it is (find the invoice by number or customer, or **No receipt**); what came back; what happens to the money; where the goods go; **More options** and **Accounting details**, closed until needed; and a bar with the total, what comes off the debt, what is given back now, and **1. Save**, **2. Submit**.
  - **Free goods:** when what came back was sold with free goods, the form asks whether their share comes back too. If not, the customer keeps them free, or **keeps and pays for them** at the price they paid for the same item (else the list price), which is taken off the return. Goods paid for this way are settled: they can't come back on that invoice later.
  - **Money on a partly paid invoice:** staff choose: **cash first** (up to what was paid on it, the rest lowers the debt) or **debt first** (cash only for what is over). Cash back needs a manager, as before. The till lowers the debt first.
  - **Damaged goods:** all or some of what came back can be damaged. Those go to the company's **Damaged Goods** warehouse, made by itself the first time. Nothing can be sold from it, on an invoice, a delivery note or at the till; a stock entry moves goods out or writes them off. Goods can also be left out of stock altogether.
  - **Manager approval** is for the return as the manager saw it: changing its goods or its money asks again.
  - Without a receipt and without a name, a refund is recorded for the walk-in customer.
  - There is no time limit for returns yet; it comes with the Selling settings page.
- **Sales return list (Aga, 2027-01-02):** tabs All, Drafts, Off their debt, Given back, Cancelled; search by return, invoice or customer; a filter for with or without a receipt; each row with its invoice, total, where the money went, status and next step (**Continue** or **Print**); and the total returned, per currency. Otherwise as the sales invoice list.
- **Quotation form (Aga, 2027-01-02):** the quotation has its own design, like the sales invoice. The fields, their rules and who may change them stay the doc type's.
  - In order: customer, date and currency; how long the offer is good for (7, 15 or 30 days, or on a date); items, with each one's stock in all the company's warehouses that sell; **More options**; and a bar with the total, the discounts, the last day, and **1. Save**, **2. Submit**. Free quantities, the discount on the whole document, referral codes, the salesperson and manager approval work as on the sales invoice.
  - **Someone who isn't a customer yet:** an offer can go to a name typed in the customer box. They become a customer when they say yes; their phone is asked then, if it wasn't before.
  - **"Did the customer say yes?"** is asked once it is submitted. **Yes** leads to a sales order or an invoice with everything copied; making either one says yes by itself. **No** closes the offer with a reason (or "Not said"); they can change their mind. When nothing says where the goods are, the warehouse is asked beside "Make the invoice". An invoice made straight from an offer takes the goods out of stock itself.
  - **Expired:** an offer still waiting after its last day. It is given 7 more days, or made again from today at today's prices. Until then no order or invoice is made from it. One that got a yes doesn't expire.
  - **Change the offer** makes a new draft; the old offer is kept as cancelled. A submitted offer's items and prices never change.
  - Cancelling the order or invoice made from it brings the offer back to "Said yes".
- **Quotation list (Aga, 2027-01-02):** tabs All, Drafts, Waiting, Said yes, Expired, Said no, Done; search by quotation or customer, also someone who isn't one yet; each row with its last day ("3 days left" in the last five), total, status with what it became or why they refused, and next step (**Continue**, **Answer**, **Invoice**, **Renew**); and the total waiting for an answer, per currency. Otherwise as the sales invoice list.
- **Sales order form (Aga, 2027-01-02):** the sales order has its own design, like the quotation. The fields, their rules and who may change them stay the doc type's.
  - In order: customer, date and currency; when they want it (tomorrow, in 3 days, in 7 days, or on a date), counted from the order's date; items, with their stock in the order's warehouse; **a deposit**, if they pay one; **More options**; and a bar with the total, the discounts, the delivery date, the deposit and what is left to pay, and **1. Save**, **2. Submit**. Free quantities, the discount on the whole document, referral codes, the salesperson and manager approval work as on the sales invoice. An order invoiced in parts uses its referral code once: on the first invoice; the next ones take what it left as an amount.
  - **Deposit:** recorded as a payment when the order is submitted, in the order's currency and no more than its total. It is **the customer's credit** on their own account, not a separate account. The invoices made from the order take it off by themselves, the first one first, before anything paid now. In another currency this needs the invoice to keep the order's exchange rate, so no exchange difference arises; else the invoice says so. Cancelling an invoice gives its part back to the deposit; cancelling the order cancels the deposit, unless it was already used.
  - **Once submitted** the page shows how much is delivered and invoiced (by value), what is still to deliver and whether it is in stock, each item with what is left, and the deposit, deliveries and invoices of the order, drafts too. The next step is beside it: **Deliver it** or **Deliver the rest**, **Make the invoice**, **Invoice what was delivered**. Without delivery notes, the invoice delivers.
  - **Invoice what was delivered** takes its lines from the delivery notes, with the order's services. The customer confirming the receipt first is optional; goods that come back after the invoice use a sales return.
  - **Close the order** when the customer doesn't want the rest: with a reason (or "Not said"), and an answer for what is left of the deposit: **use it on the invoice** for what was delivered, **keep it as credit**, or **give it back**, which needs a manager and records a payment to the customer. Nothing more of a closed order is delivered; what was delivered can still be invoiced. It can be opened again.
  - **Change the order**, while nothing of it is delivered or invoiced, makes a new draft; the old order is kept as cancelled.
- **Sales order list (Aga, 2027-01-02):** tabs All, Drafts, To deliver, Late, To invoice, Done, Closed; search by order or customer; each row with its delivery date ("In 3 days", "2 days late" while it is open), total, how much is delivered and invoiced, status and next step (**Continue**, **Deliver**, **Invoice**); and the value still to deliver, per currency. Otherwise as the sales invoice list.
- **Delivery note form (Aga, 2027-01-02):** the delivery note has its own design, like the sales order. The fields, their rules and who may change them stay the doc type's.
  - In order: what is delivered, **a sales order** (found by its number or customer) or **no order**; what goes out now, with what was ordered, what is left and the free goods; who delivers (**Customer collects** or a sales van), the warehouse and the date; **More options**; and a bar with what goes out, what is left after it, and **1. Save**, **2. Submit**. Prices are hidden until asked for, unless one is missing.
  - **Goods of an order keep the order's** prices, discounts, currency and taxes, in proportion to what goes out. Its free goods go along in proportion; when their share isn't a whole number, staff type how many.
  - **Once submitted** it is **On the way** with a van, or **To collect**. "They received it" takes the name of who received the goods and whether they took everything. **What they didn't take** goes back to the warehouse it left at the cost it left at, stays to be delivered on its order, and isn't invoiced. When everything came back, the delivery is cancelled instead. After the invoice, goods come back with a sales return.
  - Confirming is optional: the invoice can be made before it. The invoice is only for what the customer took.
- **Delivery note list (Aga, 2027-01-02):** tabs All, Drafts, On the way (also those to collect), To invoice, Invoiced, Cancelled; search by delivery, order or customer; a filter for who delivers; each row with its order, the total of what was taken, who delivers, status and next step (**Continue**, **Confirm**, **Invoice**, **Print**); and the value delivered and not invoiced, per currency. Otherwise as the sales invoice list.
- **Customer phone (Hunar, 2026-12-20):** every customer has a phone, and no two customers share one. 0750 123 4567, +964 750 123 4567 and 00964 7501234567 count as the same number (spaces, dashes and Iraq's country code or leading 0 are ignored). Required on a new customer, and on an existing one the next time it is saved, in the web, the app and the API alike. The one exception is the till's walk-in customer: ticked "Walk-in (no phone)", it may have none (a till's existing walk-in customer is ticked automatically). The ERPNext import doesn't make an exception: a customer without a phone, or with another's, is refused and listed in its report.
- **Customer visits (Hunar, 2026-12-28), for the field app:** a rep checks in at a customer with where they stand and checks out with the outcome (Order Placed, No Order with a reason, Debt Collected, Just Visit). Each customer has a location (latitude and longitude); when it has none, the first check-in saves where the rep stands, and the office can correct it on the customer. A check-in must be within the company's **check-in distance** of that location (default 50 m, as phone GPS is often 20 to 40 m off indoors). A rep has one open visit at a time. A rep who can't check in (usually too far from a wrong location) reports a **failed visit** with a reason, closed at once, which never moves the location. Where, when and by whom a visit was checked in never changes. A company can turn on **Check In Before Selling**: then a rep who records visits (may create them, isn't an administrator) must be checked in at the customer to submit a sales invoice, a payment from them or a delivery note; the office, who don't record visits, is never held up. Off by default.
- **Customer credit limits:** per customer, either a number or unlimited; **sales over the limit are blocked**, unless a **manager approves the sale** (the override is logged).
- **Instalment sales:** a sale can be paid by instalment plan with a **down payment**, a **monthly schedule**, **reminders before each due date**, and a **list of late payers** (for example a 1.2M IQD fridge with 200K now and 10 monthly payments of 100K). Built on payment terms (§6.1).
- **Van sales:** each sales van is a **warehouse**, and its sales rep can sell from it and **collect payments**. Routes, visit plans and GPS tracking come later with the mobile app.
- **Sales commission** for salespeople.
- **Loyalty points** for retail customers.
- **Referral codes:** a customer can give a code at sale time (in the invoice or POS) that came from a person, a partner or an ad campaign.
  - Each code has: the code, its **source** (a person/customer, a partner, or a campaign), a **discount on the whole invoice** (% or fixed amount), valid dates, and an optional usage limit.
  - **Stacks with other discounts** (price lists, pricing rules, manual discounts). The referral discount is applied after the others. *[Assumption: it is still subject to the maximum discount per role and the below-cost warning.]*
  - **Optional reward for the code's owner**, set per code: none; a **product**; **money as a fixed amount**; **money as a % of the referred sales**; or **amount decided later** (the reward is recorded as pending and a manager sets the amount and settles it). Money rewards post as an expense and are owed to the code's owner until paid. Product rewards go out of stock like a free issue.
  - Report: sales, discount given and rewards owed/paid **per code and per source**.
- **Customer portal:** a customer's own clients can log in to see their invoices. **No online payment in the portal for now** (that money would go to the shop's own account, not to Zanix).

### 6.4 Point of Sale (POS)
- **Cashier shifts:** open and close a shift with a **cash count**; differences are reported.
- **Offline mode.**
- **Offline conflict rule:** if two offline tills sell the same last stock, **the earliest sale wins**; the later sale still goes through but is **flagged for a manager to review**, never lost.
  - This applies **even when the company blocks negative stock**: the later offline sale may take stock below zero, and is flagged.
- **Offline stays POS only** (decided 2026-10-17 after considering Iraq's exam-day internet shutdowns: not all providers go down, so restaurants and other screens need internet).
- **Offline sales are cash only.** Credit limits cannot be checked offline, so sales on credit are not allowed until the till is back online.
- **Hardware: standard only.** Keyboard-emulating barcode scanners and any printer the OS can print to. Specific hardware integrations are out of scope for now.
- **POS screen (decided 2026-10-25 with Aga):**
  - **Scanning must be instant:** the till keeps the catalogue (items, barcodes, units, prices) in the browser and looks scans up locally, with no server call per scan; the server is called once, when the sale is paid. The same copy serves offline mode.
  - **Several carts at once:** the cashier can **hold** a customer's cart (e.g. they forgot something) and serve the next customer, then resume it. Held carts survive a page reload; closing the shift warns about held carts; holding doesn't reserve stock.
  - **Price check:** scan an item to see its name, price, promotion and stock without adding it to a cart.
  - **Returns at the till:** scan the receipt's barcode (or find the sale), choose items, refund in cash or the original method within the cashier's shift; refunds need a manager PIN (§6.3). Receipts print the sale number as a barcode.
  - **Returns without a receipt are allowed, approved by a manager** (decided 2026-10-25): always with a manager's PIN, refunded at today's price, the goods back into stock, and the return marked "without receipt".
  - **Batch and serial items sell at the till:** the batch is picked automatically, earliest expiry first, never expired; serial items are sold by scanning the serial number (the till keeps the serials in stock at that shop).

### 6.5 Restaurants
- Tables, **kitchen order screen**, **split bills**.

### 6.6 Garages
- **Job cards, vehicles, service history.** Reuse ideas from Aga's existing `garage_system` project (ask Aga for access when this module starts).

### 6.7 CRM
- **Leads pipeline**, **follow-up reminders**, **convert lead to customer.**

### 6.8 HR and Payroll
- **Attendance:** manual entry **and** fingerprint/face devices. **ZKTeco devices are supported first.**
- **Salaries in IQD, USD, or both.**
- **Advances and loans** deducted from salary.
- **Salary components are configurable** (allowances, deductions). No built-in Iraqi tax or social-security rules; customers set these up as components.
  - Components support **formulas and band (bracket) tables**, so customers can set up banded salary tax and percentage social security themselves (for example 0% up to 250K IQD a month, then rising bands).
- **Holidays and weekends:** a **holiday list per company or branch**, filled in by the admin each year (most Iraqi holidays follow the Hijri calendar and move; Kurdistan has its own, such as Nowruz), plus **weekend days set per company**. Attendance and leave counts use them. The calendar stays Gregorian.
- **Leave requests with approvals.**

### 6.9 Projects
- Included in the build order. Details to be settled with Aga when the module starts.

### 6.10 Manufacturing
- Included in the build order. Details to be settled with Aga when the module starts.

## 7. Industries

Target is **all industries**. Industry-specific features decided so far: restaurants (§6.5), garages (§6.6). Others use the general modules.

## 8. Owner portal (Aga's admin, central/landlord side)

### 8.1 Plans and pricing
- **Multiple plans**, created and priced from the owner portal.
- Plan limits: **users, companies, storage, modules.**
- Plans are billed **monthly and yearly, priced in USD.** Aga can **change any plan's prices from the owner portal**.
- **Unpaid renewal:** if a paid subscription ends without payment, the customer gets **1 day of grace**, then the tenant becomes **read-only** (like after the trial).
- **Downgrading to a smaller plan:** if the customer is over the new plan's limits (for example 10 users on a 5-user plan), they **choose which users to keep** (5 of the 10) and the downgrade then goes ahead. The other users are **disabled, not deleted**: their history stays and they can be re-enabled later.

### 8.2 Dashboard and customer management
- Dashboard: **revenue, signups, trials ending, active customers.**
- Actions: **create, suspend, delete customers** (and other needed actions).
  - **Suspend** locks the tenant and is **reversible**.
  - **Delete** requires **typing the customer's name to confirm** and keeps a **final backup**.

### 8.3 Trials and cancellations
- **14-day free trial.** After it ends, the tenant becomes **read-only (view mode)**.
- **Cancellation:** data is kept for **30 days**, then **automatically deleted**. Customers can do a **full data export**.
- **Backup copies** of a deleted customer (including the final backup taken on delete, §8.2) are **deleted after 90 days**.

### 8.4 Subscription payments
- **Launch: cash only**, recorded manually by Aga's team in the owner portal.
- **Later:** cards, FIB, FastPay, ZainCash, AsiaPay, NassPay. Build payments as **pluggable gateways** so these can be added without changes elsewhere.

### 8.5 Releases
- Lists GitHub releases deployed to the server; Aga marks each **mandatory/optional**, edits notes, sets the deadline for mandatory updates, and **publishes** (§4.8).

### 8.6 Monitoring
- **Telegram alerts** to Aga when the server is **down, slow, or low on disk.**

### 8.7 Owner portal roles
- The owner portal has its own roles: **owner, support, finance.** For example, support staff cannot see revenue.

### 8.8 Explicitly NOT wanted
- **Support tickets inside the ERP: no.**
- **Resellers / partner commission: no.**
- **Online store / e-commerce website for customers: not for now** (the open API makes it possible later).

## 9. Website, demo, Learning Hub, migration

### 9.1 Marketing website
- Public website for Zanix ERP with a **"Try demo"** option.
- The demo is a **shared sample company**. It does **not** reset automatically; **Aga resets it from the owner portal** whenever needed.
- **Signup form** for real customers (full admin name, company and other required details) that **auto-provisions** the tenant on its subdomain (§4.1).
- **Legal pages:** Terms of Service and Privacy Policy. **[OPEN]** Claude will draft them and Aga reviews and approves, but Aga has not asked for the drafts yet.

### 9.2 Learning Hub (from day one)
- Each module is explained **in writing and on video**.
- Available **inside the ERP and on the public website**, from one source.
- Claude writes **English only**; humans write Kurdish and Arabic and make the videos.
- Each screen has a **help button** that opens its own Learning Hub page and video.
- Each page shows **which languages are done or out of date**, so the team sees what needs re-translating when English changes.

### 9.3 Mobile app
- Later, in **Flutter**. Not part of the initial build, but every feature must be usable through the API.
- The app signs in through the API (`POST /api/v1/auth/token`: email, password and the authenticator code, same lockout and security log as the web; a 90-day token, refused once the person is turned off; someone who must use an authenticator app sets it up on the web first). Beside documents, the API gives who is signed in with their restrictions and permissions (`/me`), a document's buttons (`/{doctype}/{id}/actions`), live totals without saving (`/{doctype}/calculate`) and the fixed reports (`/reports`). (Hunar, 2026-12-16)

### 9.4 ERPNext → Zanix migration tool (required)
- Moves existing ERPNext customers onto Zanix: **masters** (customers, suppliers, items, chart of accounts and so on), **opening balances**, **open documents** (for example unpaid invoices), and **history**.
- The data model must map cleanly from ERPNext doctypes.
- Must support **ERPNext versions 15 and 16** (the versions Aga's customers run).
- Test against a real copy of one customer's ERPNext data (Aga will provide it when ready) before any real switch.
- Imported documents are kept as they were in ERPNext and can't be cancelled, except **sales invoices**: these cancel like Zanix's own (payments, returns and discounts on them first), their goods go back into stock and later documents are re-costed. Corrections to anything else are made with new documents (Hunar, 2026-12-16).
- Running the import again adds only what is new; payments and returns brought over then settle the invoices brought over before. A stock movement ERPNext left with no value (a recalculation it never finished) is repaired with `zanix:erpnext:repair-stock {subdomain} [--apply]`: it values the movement, re-costs what came after it and posts each change under its own document, on the stock account that document used in ERPNext (Hunar, 2026-12-16).

## 10. Build order

1. **Core platform:** multi-tenancy (DB per tenant, subdomains, provisioning), metadata core (custom fields, forms, workflows, naming series, per-user hidden fields and defaults), users and permissions, security (2FA, sessions, logs), i18n and RTL with translation editor, digit normalisation, audit trail, print engine, attachments, notifications, error handling, API foundation.
2. **Accounting**
3. **Inventory / Stock**
4. **Selling and Buying** (with document chain and payments)
5. **POS, Restaurants and Garages** (they depend on selling and stock)
6. **CRM**
7. **HR and Payroll**
8. **Projects**
9. **Manufacturing**

**Paused for now (decided 2026-10-25 with Aga):** Restaurants and Garages (step 5), HR and Payroll, Projects and Manufacturing (steps 7–9) are set aside; the work continues with CRM and the before-launch items below, and comes back to them later. Telegram monitoring alerts (§8.6) are paused too: the server has another monitoring tool for now.

**Alongside, before launch:** owner portal (plans, customers, releases, monitoring), marketing website with demo and signup, Learning Hub, update system, ERPNext migration tool.

**Launch only when everything above is built.**

## 11. First steps (read before writing code)

1. **The UI is React with Inertia (§3), in the Zanix brand.** Filament was removed in phase 6. Don't add another UI framework or component library without Aga. Forms and lists come from the metadata core (§4.2).
2. **GitHub repository: [OPEN].** Aga will create it and attach it. All work goes through PRs with passing tests and review by Aga or Hunar (§2).
3. **Main domain: [OPEN].** Make the domain a configuration value; never hard-code it.
4. **Branding is decided (§4.14).** Use the files in `/mnt/project-files/brand/`: make Zanix Red `#C8102E` the primary colour, use the supplied favicon and logo files, and use the Zanix loader kit for every loading state. Keep colours in theme configuration, not hard-coded.
5. **Every module ships with its English Learning Hub page** in the same work. No machine-translated Kurdish or Arabic.
6. **Every feature ships with automated tests.**
7. Start with **§10 step 1 (core platform)**, beginning with multi-tenancy and the metadata core, because every module depends on them.
8. When a module's details are not in this document (for example Projects and Manufacturing), ask Aga before designing it rather than inventing features.
