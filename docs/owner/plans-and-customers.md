# Owner portal: plans and customers

For the Zanix team (spec §8). The portal is at `zanixtechnologies.com/owner`.

## Plans

**Plans → New plan:** name, description, price per month and per year (USD), limits (active users, companies; empty means unlimited), storage in MB (1024 = 1 GB), and the modules included: Stock, Selling, Buying, POS, CRM (Setup and Accounting are always included).

- **Shown on the website** puts it on the public pricing and signup page (once the website is built).
- **Can be chosen** off: customers already on it keep it, no one new can choose it.
- Prices and limits can be changed at any time; a new storage limit reaches the plan's customers at once.

## Customers

**Customers** lists every customer with its address, status, plan and billing (monthly or yearly). **Change plan** moves a customer to another plan:

- If they're within the new plan's limits, it applies at once.
- If they have more active users than it allows, it waits: their administrators are asked inside Zanix to choose who keeps access. The list shows "Changing to …: waiting for the customer to choose users" until they do; then the plan applies and the other users are switched off (not deleted).

A customer with no plan has no limits (for example Zanix's own company or the demo).

## A customer's life

- **New customer** (on Customers): company name, address (subdomain), the administrator's name, email and first password, currency, language, and optionally a plan. Their Zanix is ready at once, on a **14-day trial**.
- Every night Zanix checks the dates: a trial that has ended, or a paid period that ended more than **one day** ago, makes the customer **read-only** (they can sign in and look, not change anything). Paying again makes them active the same moment.
- Row actions (the ⋮ menu):
  - **Extend trial** (by some days).
  - **Record payment:** when a customer pays (cash at launch): the amount in USD (filled with their plan's price), the months it pays for (1 or 12 by their billing), the date, and the receipt number. The paid period grows by those months from its current end (or from today if it has passed), and a read-only customer is active again at once.
  - **Suspend** (with a reason the customer sees) locks them out completely; **Resume** brings them back to what their dates say.
  - **Cancel subscription:** read-only for 30 days so they can export, then deleted automatically with a final backup. **Undo cancel** within the 30 days.
  - **Delete now:** type the customer's name to confirm; a final backup is taken first.
- **Backups** lists the final backups (kept 90 days, then removed) with **Download**. They are PostgreSQL dumps: `pg_restore` brings one back.

## Dashboard

The portal opens on the dashboard: **active customers**, **on trial** (and how many trials end this week), **read-only** (trial over or not renewed), **new this month**, and **monthly revenue** from the plans of active customers (a yearly plan counts as a twelfth; real payments replace this once they're recorded in the portal). Below: new customers per month for the last year, and the trials ending in the next 14 days, to call them before they end.

Customers export their own data from inside Zanix (Settings → Export all data), also during the 30 days after cancelling.

## Payments

**Payments** lists every payment: date, customer, amount, how it was paid, the period it pays for, the receipt and who recorded it. A mistake is **voided** (with a reason), never deleted: only a customer's latest payment can be voided, and its months come off their paid period. The dashboard shows the money **received this month** (and last month) next to what the plans of active customers should bring each month.

Cash is the only way to pay at launch. Card and wallet gateways (FIB, FastPay, ZainCash, AsiaPay, NassPay) are added later without changing the rest.

## Staff and roles

**Staff** (owner only) lists the portal's users. Each has a role:

| Role | Can |
|---|---|
| Owner | Everything, including deleting customers, backups and staff. |
| Support | Customers (create, change plan, extend trial, suspend, resume, cancel) and translations. Never sees prices, payments or revenue. |
| Finance | Dashboard with revenue, plans and their prices, payments, recording payments. Doesn't create, suspend or delete customers. |

The portal always keeps at least one active owner. New staff set up two-factor sign-in the first time they sign in.

Coming next: monitoring (Telegram alerts) and releases.
