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

Coming next: the dashboard, suspend and delete, trials and read-only, payments, releases, monitoring and portal roles.
