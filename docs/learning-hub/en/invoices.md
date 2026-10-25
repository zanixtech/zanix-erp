---
title: Sales and purchase invoices
module: selling
screens: [d/sales_invoice, d/purchase_invoice, d/payment_terms_template]
---

# Sales and purchase invoices

## Sales Invoice

**Selling → Sales Invoice → New.** Choose the **customer** and add the items with their quantities. Then **Save**: Zanix fills in the rest, and you can check it before you **Submit**.

- **Prices** come from the price list: the customer's, or *Standard Selling*. Type a **Discount (%)** to take a percentage off the list price, or type the **Rate** yourself. Quantities can be in any of the item's units (for example 2 cartons).
- **Currency:** the invoice is in the price list's currency unless you choose another. For a currency other than the company's, the **exchange rate** is your rate for the day (change it on the invoice if needed); the accounts are posted in the company's currency.
- **Taxes:** when the company has taxes switched on, the default sales tax template is filled in. Items with their own tax rates (for example recharge cards at 20%) are taxed at those rates. You can change the rates on one invoice without changing the template.
- **Payment terms:** the customer's terms (or those you choose) make the **payment schedule** and the **due date**, for example half now and half in 30 days. Without terms the invoice is due on its date, or on the due date you enter.
- **Update Stock** (on by default): the invoice also takes the goods out of the **warehouse** (set it above the table, per row, or as the item's default for the company) and posts what they cost. A **product bundle** takes its component items out of stock. Items that don't keep stock, such as services, just appear on the invoice.

When you submit, the customer owes the **grand total** (the **Outstanding** amount, which payments will reduce), the sale goes to the sales account (the item's for this company, or the company's), taxes go to their accounts, and the stock and its cost leave the warehouse. The invoice shows **Unpaid**. Cancelling reverses everything.

## Purchase Invoice

**Buying → Purchase Invoice → New**, the same way, with the **supplier**, their invoice number and date, and the buying price list. With **Update Stock**, the goods are added to the warehouse at their net cost (taxes that are recovered go to the tax account, not the stock cost). Items that don't keep stock go to their **expense account** from the item's defaults.

If the supplier has a **Tax Withholding** category (for example 3%), the tax is deducted: you owe the supplier the total less the tax, and the tax goes to the withholding account to be paid to the tax office.

## Item defaults

On an item, **Defaults per Company** sets, for each company, the item's usual **warehouse**, **sales account** and **expense account**. Empty values use the company's.

## Payment terms

**Accounting → Payment Terms Template:** rows of a portion (%) and the number of days after the invoice it is due, for example *50% after 0 days* and *50% after 30 days*. The portions must add up to 100%. Set the usual terms on each customer and supplier.
