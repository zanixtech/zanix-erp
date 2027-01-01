---
title: Customers, suppliers and prices
module: selling
screens: [d/customer, d/supplier, d/price_list, d/item_price, d/customer_group, d/supplier_group, d/territory]
---

# Customers, suppliers and prices

## Customers

**Selling → Customer → New.**

- **ID (customer code)** and **Customer Name** are separate, like items: type a code, or set up a naming series so codes are numbered automatically. The name can have a value in each language (translate button), so Arabic invoices show the Arabic name.
- **Customer Group:** for example *Individual* or *Commercial*; groups can hold other groups (**Selling → Customer Group**).
- **Territory:** where the customer is, for example *Erbil*, or a zone inside Erbil. Optional. Use it with the group: a *Cosmetics* shop in Erbil and one in Slemani share the group and differ in territory. Filter the customer list by territory to see who is where.
- **Tax ID:** the unified tax number from the tax office, printed on invoices.
- **Phone**, **Email** and **Address**. Customers can be found by name (in any language), code or phone number.
- **Price List:** the prices this customer normally gets, for example *Wholesale*.
- **Accounts:** one row per company with the account what this customer owes is kept in, for example *Erbil Debtors*. With no row, the company's receivable account is used. When the customer's territory has a receivable account, it is filled in for you, and moving the customer to another territory changes it. Their invoices, returns and payments all use this account.
- **Credit Limits:** one row per company with the most this customer may owe that company. Leave the amount empty, or add no row, for unlimited. Sales over the limit will be blocked unless a manager approves them.

A saved customer opens on **Connections**: how much they were sold, owe, paid and returned in your company, and their latest invoices and payments. **See all** opens the full list. You see only what your role may see.

**Notes** keeps what you want to remember about the customer. Write a note, attach files (or drop or paste them), and pin the important ones to the top. Everyone who can open the customer can read the notes, so don't write passwords there.

For passwords, use **Notes → Private details**: emails and passwords, API keys and other sign-ins, with their files. They are encrypted, and only administrators see them, plus roles where **Sees customers' private details** is ticked (**Users → Roles**). Press the eye to show a password or the clipboard to copy it; each time goes to the security log. Private details are not part of **Export all data**.

### Change what a customer owes without an invoice

Use this for a balance from before Zanix, a debt you give up on, or a mistake. For money the customer really paid, make a **Payment** instead.

1. Open the customer and click **Adjust Balance**. It shows what they owe now.
2. Choose **They Owe More** or **They Owe Less**, and enter the amount to add or take off (not the new balance).
3. Choose the reason. *Correction* and *Other* also need a remark.
4. **Account** is where the other side goes, for example an expense account for a bad debt. Leave it empty to use the one you last used for that reason. The first time, you may have to choose it.

*They Owe Less* pays their oldest unpaid invoices first; anything left stays as their credit. *They Owe More* is owed until a payment covers it: on a submitted payment with money left, click **Allocate credit to invoices**.

Both show on the customer's statement. To undo one, open it under **Accounting → Customer Adjustment** and cancel it. If you don't see the button, ask an administrator to allow your role to create and submit Customer Adjustments.

## Territories

**Selling → Territory** holds your areas as a tree. Every company starts with *All Territories*. Add a territory such as *Erbil* under it and tick **Is Group** when it will hold others, then add its zones (*Erbil Zone 1*, *Erbil Zone 2*) with *Erbil* as their **Parent Territory**. Zones can hold smaller zones in the same way. A territory that still holds others must stay a group, and a territory can't be put inside itself. A customer can be in a group territory (*Erbil*) when you don't know their zone yet.

**Accounts per territory.** Under **Accounts** on a territory, add a row per company with the accounts its sales post to:

- **Receivable Account** (e.g. *Erbil Debtors*): new customers in the territory get it as their own account.
- **Sales Account**: every line of its invoices is sold to it.
- **Cost of Goods Account**: the cost of what its invoices and delivery notes take out of stock.
- **Discount Account**: an invoice discount is booked here, and the sale at its full amount (sold 120,000, discount 12,000, owed 108,000). Leave it empty to take the discount off the sale instead.
- **Warehouse**: for documents that don't choose one.
- **Cash Payment Method** (e.g. *Erbil Cash*, a payment method on the territory's own cash account): where its customers' money goes when nobody says how. That covers an **Amount Paid Now** on an invoice with **Paid With** empty, a payment line with no method, and a refund with **Refund By** empty.
- **Usual Discount** (a % or an amount): filled in on new quotations, orders, delivery notes and invoices for its customers; change it on the document when needed.

A zone without its own row uses the one of the territory above it, so *Erbil Zone 1* posts like *Erbil*.

Quotations, orders, invoices and returns take the customer's territory, so **Reports → Sales by Territory** can show sales per area (see *Sales and purchase invoices*). Leads have a territory too, and the customer made from a lead gets it.

Customers and invoices imported from ERPNext keep their territory, and the whole territory tree comes with them.

## Suppliers

**Buying → Supplier → New**, with the same kind of code, name, group, tax ID and contact details, plus the **currency** the supplier bills in (for example USD) and the **price list** you buy at.

## A customer who is also a supplier

Some businesses both buy from you and sell to you. Open the customer and choose their supplier record under **Also a Supplier**. **Reports → Linked Party Balances** then shows, for each linked pair, what they owe you as a customer, what you owe them as a supplier, and the **net**: who owes whom. A supplier can be linked to one customer only.

## Price lists and item prices

A **price list** is a set of prices in one currency, for selling, buying or both. Every company starts with *Standard Selling* and *Standard Buying*; add others such as *Retail* and *Wholesale* under **Selling → Price List**.

**Selling → Item Price → New:** the item, the price list and the price. The form starts on the main selling list (*Standard Selling*); choose *Standard Buying* for what you pay your suppliers. Sales only use selling lists.

- **Unit:** leave it empty for a price per stock unit. Other units are converted, so with a bottle at 500 and *Carton = 24*, a carton costs 12,000. Give a unit its own price to override that (for example a carton at 11,000).
- **Valid From:** leave it empty for "always", or enter a date to set next month's price ahead. The latest price valid on a date is used.
- **Variants** without their own price use their template's price.

## Pricing rules and promotions

**Selling → Pricing Rule → New** gives a discount or free goods automatically, for example *buy 2 get 1 free*, or *10% off one brand this week*.

- **Apply On:** one item (a template item covers all its variants), a **brand** (set on the item; add brands under Stock → Brand), an item group (including the groups inside it), or all items.
- **Who and when:** optionally only for one customer, customer group or **territory** (a rule for *Erbil* covers its zones too), or one supplier for buying rules; between two dates, and from a minimum quantity on the line.
- **What it gives:** a discount in %, an amount off each unit, a fixed price per unit, or **free items**: buy the minimum quantity and get the free quantity of the same item (or another one). With **Repeat**, buying 4 gives 2 free, 6 gives 3, and so on. Amounts are per stock unit: 1,000 off each piece takes 6,000 off a set of 6, and a fixed price of 9,000 makes the set 54,000, unless the set's own price is already lower.

When a quotation, order, delivery note or invoice is saved, each line gets the best rule: the highest **priority** first, then the most specific (item, brand, group, all). The line shows the rule, and free items are added as their own lines at price 0 (they follow the quantity when you change it). A discount you type yourself on a line is kept. The rule's own discount never needs a manager's PIN; only what a user adds on top counts against their maximum discount. Returns take back what the invoice charged and don't apply rules.

## Referral codes

A referral code is something a customer says at the till (for example *HAWRE10*) because a person, a partner, another customer or an ad campaign sent them. Create codes under **Selling → Referral Code**:

- **Comes from:** a customer, a person, a partner or a campaign, and its name.
- **Discount:** a % or an amount off the **whole invoice**, applied after price lists, pricing rules and line discounts. Optional dates and a **usage limit** (how many invoices may use it).
- **Reward for the code's owner:** none; a **product**; a **fixed amount** per referred invoice; a **% of the sale** (of its net total, before taxes); or **decided later**. Choose the reward expense account, and for money rewards the liability account they're owed in.

On a sales invoice, type the code under **Referral**. The discount appears as **Referral Discount** and comes off every line in proportion (so sales and taxes are booked after it). It still counts against the user's maximum discount and the below-cost warning. When the invoice is submitted, a **Referral Reward** is made:

- Money rewards are booked as an expense, **owed** to the code's owner. Open the reward and click **Pay** when you pay them.
- *Decided later*: a manager opens the reward, clicks **Set amount**, then pays it.
- A product: click **Give product**; it leaves stock like a free issue, charged to the reward expense.

Cancelling the invoice cancels a reward that wasn't paid or given yet. A return refunds the discounted price. **Reports → Referral Codes** shows sales, discount given and rewards owed and paid, per code or per source.

## Loyalty points

Retail customers can collect points. Create a program under **Selling → Loyalty Program**: how much must be spent for **1 point** (for example 10,000), what **1 point is worth** when spent (for example 100), after how many days points **expire** (empty: never), and the expense account spent points are charged to. Then choose the program on each customer who joins.

- **Earning:** when a sales invoice is submitted, the customer earns 1 point for every amount spent, counted on what they really pay (the net total before taxes, less points spent).
- **Spending:** on the invoice, **Points Available** shows what they have; type **Points to Spend**. Their value comes off what the customer owes (the invoice shows **Points Value**) and is booked as an expense, like a discount the company gives. With **Paid Now**, the cash taken is what the points left. Points are used oldest first.
- **Returns** take back their share of the points the invoice earned; cancelling an invoice gives back the points it spent and removes those it earned.

**Reports → Loyalty Points** shows each customer's points earned, spent, taken back, expired and left, and what they're worth.

## Accounts

Under **Setup → Company → Selling and Buying**: the **Receivable Account** (what customers owe), the **Payable Account** (what the company owes suppliers) and the **Sales Account**. They are filled in from the chart of accounts: in the Iraqi chart, 13214 مدينون قطاع خاص, 23214 دائنون قطاع خاص and 4211 إيراد مبيعات بضائع بغرض البيع. Entries to these accounts remember the customer or supplier, so each one's balance can be followed.
