# The public website

For the Zanix team (spec §9.1). The site is at `zanixtechnologies.com` (on staging, `staging.zanixtechnologies.com`), in English, Kurdish and Arabic (the language links at the top; Kurdish and Arabic texts come from the translation editor in the owner portal, like the rest of Zanix).

- **Home:** what Zanix does, the **prices** and a call to start a free trial. The prices are your plans from **Owner → Plans** that are *shown on the website* and *can be chosen*, with a monthly / yearly switch; until there are any, the page says plans are being finalised.
- **Sign up** (`/signup`): company name, address (subdomain), the person's full name, phone, email and password, main currency and, if they like, a plan. Their Zanix is made at once on a 14-day trial (on the plan they chose), and they're shown its address and a sign-in button. Everyone in the owner portal gets a notification (the bell) with the customer, address and phone; the phone also shows under the customer's name in **Customers**.
- Protection: at most 5 signups an hour from one address, a hidden field bots fill in, a form sent faster than a person can type is refused, and reserved addresses (admin, www, demo …) can't be taken.
- **Learning Hub** (`/learn`) is linked from the site.
- **Try demo** appears once the demo company exists. **Owner → Demo → Make the demo** (later **Reset the demo**) makes it at `demo.zanixtechnologies.com` with sample data: an appliance shop in Erbil with products, customers, a supplier, stock, paid and unpaid sales, a till, a 10% promotion and leads. It takes a minute or two; you get a notification when it's done.
- Visitors are signed in with one click as the shared demo user: they can use every document (sell, buy, the till, reports), but not the settings, and not the demo user's own password, devices, tokens, PIN or Telegram. There's no device limit in the demo, and every page says it's shared and links to a free trial.
- The demo isn't reset automatically; reset it when visitors have made a mess. Resetting replaces everything with fresh sample data (no backup is kept: it's sample data). It never runs out.
- Terms of Service and Privacy Policy aren't on the site yet: Claude drafts them when asked, for Aga to approve.
