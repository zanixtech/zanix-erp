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
  - **Paid until:** the end of the paid period. Until payments are recorded in the portal, set it here when a customer pays.
  - **Suspend** (with a reason the customer sees) locks them out completely; **Resume** brings them back to what their dates say.
  - **Cancel subscription:** read-only for 30 days so they can export, then deleted automatically with a final backup. **Undo cancel** within the 30 days.
  - **Delete now:** type the customer's name to confirm; a final backup is taken first.
- **Backups** lists the final backups (kept 90 days, then removed) with **Download**. They are PostgreSQL dumps: `pg_restore` brings one back.

## Dashboard

The portal opens on the dashboard: **active customers**, **on trial** (and how many trials end this week), **read-only** (trial over or not renewed), **new this month**, and **monthly revenue** from the plans of active customers (a yearly plan counts as a twelfth; real payments replace this once they're recorded in the portal). Below: new customers per month for the last year, and the trials ending in the next 14 days, to call them before they end.

Customers export their own data from inside Zanix (Settings → Export all data), also during the 30 days after cancelling.

Coming next: payments, releases, monitoring and portal roles.
