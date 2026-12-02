# Moving a customer from ERPNext (spec §9.4)

Brings over a whole ERPNext company: its structure, masters and **every submitted document with ERPNext's own accounting and stock entries**, then checks the books against ERPNext.

## 1. Restore their backup into MariaDB

From the customer's ERPNext backup, take only the newest `…-database.sql.gz` (the `site_config_backup.json` holds their passwords: don't open or copy it around). Restore it into an empty MariaDB database:

```
mariadb -e "create database erp_sofia character set utf8mb4 collate utf8mb4_unicode_ci"
gunzip -c 20260930_160021-sofia-database.sql.gz | mariadb erp_sofia
```

Backups are client data: keep them out of the repository (`/ERPNext Data/` is ignored) and delete them when the move is done.

## 2. Run the import

```
php artisan zanix:erpnext:import sofia --database=erp_sofia \
    --admin-name="Sofia Admin" --admin-email=owner@sofia.example --admin-password='a-first-password'
```

Add `--host`, `--port`, `--username`, `--password` for the MariaDB server, and `--company="…"` when the ERPNext has several companies.

It makes the new customer (`sofia.<domain>`) with **ERPNext's own** chart of accounts, cost centres, fiscal years, warehouses, groups, territories and price lists (no Zanix template next to them), points the company's default accounts at the same accounts ERPNext used, then brings over payment methods, sales persons, items (with barcodes and units), item prices, customers (with their territory and their own receivable account), suppliers and batches. A "Territories Account" table (NLD's ERPNext) becomes each territory's accounts: receivable, sales, cost of goods, discount, warehouse and usual discount. Its cash account becomes the territory's cash payment method: the payment method already on that account, or a new one named after the account. ERPNext's IDs are kept (item codes, `CUST-…`, `SUP-…`). Every record goes through the same checks as one typed into its form.

At the end it lists what came over and, grouped, what it left out and why (for example a payment method with no account for this company, or a price for a single supplier). Fix those in ERPNext or in Zanix and **run the same command again**: what was already brought over is kept and only the rest is added. It refuses an address that it didn't make, or that was made from another ERPNext company.

Then every **submitted** document comes over as it was: sales and purchase invoices and their returns (ERPNext keeps returns as invoices; in Zanix they're returns, linked to their invoice, or marked "without receipt"), payments (each with its invoices; a payment into an account that had no payment method in ERPNext gets one named after the account), journal entries, stock entries, stock counts and year closings, with their rows, taxes and payment schedules. Their **accounting and stock entries are ERPNext's own**, copied one for one in order, not posted again by Zanix's rules, so every report has the full history and every balance matches ERPNext. Each item's stock queue comes along too, so new movements in Zanix are costed from where ERPNext left off. Numbering carries on after the highest imported number of each series. Imported documents can't be cancelled in Zanix: correct them with a new document (a return, a payment, a journal entry).

Left behind on purpose, and listed in the report: drafts, cancelled documents (they and their reversals add up to nothing), and individual POS receipts (ERPNext adds them up into sales invoices, which do come over with all their money and stock).

## 3. Read the check

At the end the command compares, account by account, customer by customer, supplier by supplier and item by item in each warehouse, Zanix with ERPNext:

- **"✓ The books match ERPNext"**: the move is exact.
- **A list of differences**: something didn't come over; the report above it says what.
- **"In ERPNext already, …"**: places where ERPNext disagrees with itself (its stock balance against its own movements). The move copies ERPNext's movements exactly; tell the customer, so they know the figure was already off.

Sofia (ERPNext 15, 2 years, 18,858 stock movements) takes about 2 minutes. For the real switch, take a fresh backup on the day and import it into a new address.
