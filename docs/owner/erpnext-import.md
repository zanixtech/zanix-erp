# Moving a customer from ERPNext (spec §9.4)

Status: **step 1 of 3 — masters.** Documents with their ledgers (history) and the balance check come next.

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

It makes the new customer (`sofia.<domain>`) with **ERPNext's own** chart of accounts, cost centres, fiscal years, warehouses, groups and price lists (no Zanix template next to them), points the company's default accounts at the same accounts ERPNext used, then brings over payment methods, sales persons, items (with barcodes and units), item prices, customers, suppliers and batches. ERPNext's IDs are kept (item codes, `CUST-…`, `SUP-…`). Every record goes through the same checks as one typed into its form.

At the end it lists what came over and, grouped, what it left out and why (for example a payment method with no account for this company, or a price for a single supplier). Fix those in ERPNext or in Zanix and **run the same command again**: what was already brought over is kept and only the rest is added. It refuses an address that it didn't make, or that was made from another ERPNext company.

What isn't brought over yet: past documents (invoices, payments, stock entries) with their accounting and stock entries, so balances are still empty.
