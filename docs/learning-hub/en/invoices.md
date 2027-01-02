---
title: Sales and purchase invoices
module: selling
screens: [d/quotation, d/sales_invoice, d/sales_return, d/purchase_invoice, d/payment_terms_template]
---

# Sales and purchase invoices

## Sales Invoice

**Selling → Sales Invoice → New.** Work from top to bottom: the customer, the items, the payment. The dark bar at the bottom always shows the **total**, what is **paid now** and what is **left to pay**. Press **1. Save** to keep a draft, check it, then **2. Submit** to post it.

1. **Customer.** Type a name or phone number. Under it you see what they already owe and how much of it is late. Check the **date** and the **currency**.
2. **Items.** Scan a barcode or type an item's name, and choose it. Scanning the same item again adds one to its quantity. Each line shows what is in stock.
3. **Payment.** Say whether they pay now, and when the rest is due.

More about the lines:

- **Prices** come from the price list: the customer's, or *Standard Selling*. You can type another price. When there is none, the text under the box says why, for example that the item only has a price in *Standard Buying*. **Total** is the quantity times the price after discount.
- **Discount:** type a percent, or an amount off the **row's total**; the other box follows. For example 10 bottles at 2,500 are 25,000; with a discount of 7,500 the row comes to 17,500. An item without a price in the price list can't take a discount: type its price with the discount already taken off.
- **Free:** how many you give free on top of the quantity sold. They leave stock and aren't charged. For an item with several units you can choose the unit of the free ones. Free goods count as a discount against your limit. For items with serial numbers, add the free one on a line of its own with a 100% discount.
- **Unit:** any of the item's units, for example 2 cartons.
- The **pencil** opens the line's other details (warehouse, accounts, serial numbers). Most sales don't need it.

Under **More options**:

- **Goods leave from:** the warehouse. Left empty, it is the customer's territory's, or the item's default for the company.
- **Who delivers?** shows when your company has sales vans. Choose the van that takes the goods, or leave **Customer collects**. It doesn't move stock: the goods still leave from the warehouse above. In the invoice list, filter by **Delivery Van** to see what a van has to deliver. A user restricted to some warehouses can only choose, and only sees invoices of, the vans they have access to.
- **Price list**, **sales person** and a **note** printed on the invoice.
- **Update Stock** (on by default): the invoice also takes the goods out of the warehouse and posts what they cost. A **product bundle** takes its component items out of stock. Services just appear on the invoice.
- **Taxes:** when the company has taxes switched on, the default sales tax template is filled in. Items with their own tax rates (for example recharge cards at 20%) are taxed at those rates. You can change the rates on one invoice without changing the template.

For a currency other than the company's, the **exchange rate** is your rate for the day (change it on the invoice if needed); the accounts are posted in the company's currency.

**Accounting details** is filled in by Zanix. If you may open the General Ledger, it also shows the entries the invoice will post. The **Account for goods given free** is where the cost of free goods goes; empty, it goes with the cost of goods sold.

When you submit, the customer owes what is left to pay, the sale goes to the sales account (the item's for this company, or the company's), taxes go to their accounts, and the stock and its cost leave the warehouse. Cancelling reverses everything.

### Find an invoice and see what is late

**Selling → Sales Invoice** lists your invoices. The tabs on top say how many there are **To collect**, **Late**, in **Drafts** and so on. Search by invoice number or customer; **Filters** has dates, currency and more.

Each row ends with its next step:

- **Continue** opens a draft to finish it.
- **Receive** opens the invoice and asks how much they pay and how.
- **Review** opens a till sale a manager should look at.
- **Print** opens the printed invoice.

Under the table you see what is left to pay on every invoice found, not only those on the page. Under **More** you can **Export to Excel** or **Choose columns**, for example to add the sales person.

### Choose what your invoice shows

Press **Change this form** at the top of an invoice. Switch off what you don't use and choose what new invoices start with, for example your warehouse or *Cash*. It changes the form for you only. **Use the simple form** keeps just the essentials.

### Paid now or later

**Are they paying now?**

- **Yes, all of it:** choose the payment method, for example Cash or FIB. When you submit, Zanix makes the **Payment** by itself and the invoice shows **Paid**.
- **Yes, part of it:** type the amount; the rest stays owed.
- **No, later:** the whole invoice stays owed.

The payment is a normal Payment (it shows which invoice made it), so reports and the cash account are the same as when you enter it yourself. Cancelling the invoice cancels its payment too. What is paid now doesn't count against the customer's credit limit. The method must be in the invoice's currency.

**When will they pay?** By their usual terms (if the customer has payment terms), **In 7 days**, **In 30 days**, **On a date**, or **In parts**.

Purchase invoices have **Paid Now → Paid With** for paying a supplier at once.

### Selling in parts (instalments)

Choose **In parts** to sell, for example, a 1,200,000 IQD fridge with 200,000 now and 10 monthly payments of 100,000:

1. Choose **Yes, part of it** and type 200,000.
2. Choose **In parts**. Type **10** under **Equal monthly payments**, check the date of the first one, and press **Fill in the payments**.
3. Change any date or amount, or add and remove payments. They must add up to what is left to pay; the text under them says how much is missing.

Three days before each payment, the people who handle payments are reminded in Zanix and on Telegram, with the customer's phone number. The customer is emailed too when they have an email address, your email is set up and **Email the customer before each payment is due** is ticked. Payments settle the oldest parts first. **Reports → Late Payers** lists customers with payments past due: how many, how much, the oldest due date and how many days late.

### Van sales

A sales van is a warehouse that sells from its own stock. Open the van's warehouse (or create one) and tick **Sales Van**; fill in the **Sales Rep**, the warehouse it **Loads From**, and **Cash Collected With**: a payment method on the van's own cash account (for example *Van 1 Cash*, on an account like *Cash - Van 1*). Restrict the rep to the van's warehouse under **Users → Restrictions**, so their invoices use it.

- **Load van** (on the van) opens a stock transfer from its warehouse into the van: add the items and submit.
- The rep sells with normal sales invoices from the van; the goods always leave the van's stock. When the customer pays on the spot, choose the van's cash method as the payment method; later collections are Payments with the same method.
- At the end of the day, **Unload van** makes a draft transfer of everything left back to its warehouse, and **Hand in cash** makes a draft journal entry moving the van's cash to the main cash or bank. Submit them when the goods and money are counted.

**Reports → Van Sales** shows a van's day per item (opening, loaded, sold, returned by customers, unloaded, adjusted, closing), its sales, the cash collected and the cash it still holds. Routes, visit plans and GPS will come with the mobile app.

### Sales commission

Add your salespeople under **Selling → Sales Person**, each with their **Commission (%)**, and choose each customer's usual **Sales Person**. A sales invoice starts with the customer's salesperson and their rate; change either under **More options** on the invoice. The invoice shows the **Commission**: the rate times its net total (before taxes), in the company's currency. If you change the salesperson after the rate was filled in, the rate stays as it was: clear **Commission (%)** and save to take the new salesperson's rate.

**Reports → Sales Commission** lists, per salesperson and period, their invoices, net sales, returns (which take their share of the commission back) and the commission. Switch on **Only invoices fully paid** to pay commission on collected sales only. Pay it through payroll or a journal entry.

### Discount on the whole invoice

Orders and delivery notes have **Discount (%)** and **Discount Amount** under the items. Quotations and sales invoices have **Discount on the whole quotation** or **invoice**: a discount off the whole document, before taxes, spread over the lines. Leave both empty to take the territory's usual discount. An invoice made from an order keeps the order's discount (an amount in proportion to what is billed). It counts against a role's maximum discount like a line discount. When the territory has a discount account, the invoice shows it as **Discount Account** and books the sale at its full amount with the discount apart; a return takes back its share the same way.

### Territories

Quotations, sales orders, delivery notes, sales invoices and sales returns have a **Territory**. Leave it empty and it is filled with the customer's territory (see *Customers, suppliers and prices*). Change it on one document when that sale belongs to another area. Documents made from it (an order from a quotation, an invoice from an order) keep it, and a return keeps its invoice's territory.

**Reports → Sales by Territory** shows, per territory and period, what was quoted, ordered, invoiced and returned, and the net sales, before taxes and in the company's currency. Choose a territory to see only it and the zones inside it, for example *Erbil* with all its zones. Sales with no territory appear under *No territory*.

## Quotation

**Selling → Quotation → New quotation.** Give a customer a price before they buy. A quotation changes no stock and no money.

1. **Customer.** Type a name or phone number. For someone who isn't a customer yet, type their name and choose *"…", not a customer yet*. Zanix adds them as a customer when they say yes.
2. **How long is the offer good for?** 7, 15 or 30 days from its date, or until a date you choose.
3. **Items**, as on a sales invoice. Under each item you see what you have in all your warehouses.
4. **1. Save**, then **2. Submit**. Submitting locks the prices. Then press **Print**, or **Send** it by email or WhatsApp.

When the customer answers, open the quotation:

- **Yes, they agree**: press **Make the invoice**, or **Make a sales order** when the goods still have to come. Everything is copied. If Zanix doesn't know where the goods are, choose the warehouse first.
- **No, they refused**: choose why, if they said it, and press **Close the quotation**. If they come back, press **They changed their mind**.

An offer nobody answered by its last day is **Expired**. Press **Give 7 more days**, or **Use today's prices** to make it again from today. To change a submitted offer, press **Change the offer**: you get a new draft, and the old offer is kept as cancelled.

The list shows each quotation under its tab: **Waiting**, **Said yes**, **Expired**, **Said no** and **Done**. **Waiting for an answer** at the bottom is the total of the offers still open.

## From quotation to invoice

You can sell in one step (an invoice), or in the steps your business uses:

**Quotation → Sales Order → Delivery Note → Sales Invoice**

Each document is made from the one before with one click: **Make a sales order** or **Make the invoice** on a quotation the customer said yes to, **Deliver it** or **Make the invoice** on a sales order, **Make the invoice** on a delivery note. The new document opens as a draft with everything copied (customer, prices, taxes) and only what is still left: a second delivery from an order offers what wasn't delivered yet. Change quantities for a partial delivery or invoice, but keep each line's item and unit.

- A **Sales Order** shows how much is delivered and invoiced, and what is still to deliver. See *Sales orders* below.
- A **Delivery Note** takes the goods out of stock and posts their cost. The invoice made from it posts the sale and doesn't touch stock again. See *Delivery notes* below.
- A **Quotation** is done once an order or invoice is made from it (for example a contractor going straight from quotation to invoice).
- You can't deliver or invoice more than was ordered, and an order or delivery that was already used can't be cancelled until the later documents are.

**Uses Delivery Notes** (Setup → Company → Selling and Buying): switch it on when goods always leave stock with a delivery note (wholesalers). Then invoices made from orders don't move stock. Leave it off for shops, where the invoice takes the goods out of stock itself; an invoice that does so also counts as delivered on its order.

Stock and accounting are always posted exactly once, whichever path you use.

## Sales orders

Write down what a customer wants before it leaves your stock: **Selling → Sales Orders → New order**.

1. Choose the customer and **when they want it**: tomorrow, in 3 days, in 7 days, or on a date.
2. Add the items. Each line says how much is in stock.
3. **Are they paying a deposit?** Press **Yes**, type the amount and choose how they paid. It is recorded when you submit, and stays on the customer's account as credit. The order's invoice takes it off by itself.
4. **Save**, then **Submit**. An order doesn't change stock.

Open the order any time to see how far it is:

- **Deliver it** makes a delivery note with what is still left. Lower the quantities to deliver a part now; **Deliver the rest** does the others later.
- **Invoice what was delivered** makes one invoice for everything that left and isn't invoiced yet. **Make the invoice** invoices goods before they are delivered. If you don't use delivery notes, the invoice takes the goods out of stock.
- **Change the order** makes a new draft to change, while nothing is delivered or invoiced. The old order is kept as cancelled.

**The customer doesn't want the rest?** Press **Close the order**. What was delivered stays and can still be invoiced. If they paid a deposit, say what happens to what is left of it:

- **Use it on the invoice** for the goods they already have;
- **Keep it as credit** for their next order;
- **Give it back**: a manager must approve it, and the payment to the customer is recorded.

**Open it again** undoes the closing. A deposit that was given back stays given back.

An invoice in another currency takes the deposit off only if it keeps the order's exchange rate. Otherwise the invoice tells you.

The list shows which orders are **late**, and how much is still to deliver.

## Delivery notes

When goods leave for a customer: **Selling → Delivery Notes → New delivery**, or press **Deliver it** on the order.

1. Find the **order** by its number or customer. Zanix fills in everything that is left to deliver. For goods nobody ordered first, choose **No order**, then the customer and the items.
2. Lower **Goes now** to deliver a part. The free goods follow when their share is a whole number; otherwise type how many go.
3. Choose who delivers: **Customer collects**, or one of your sales vans. Check the warehouse the goods leave from.
4. **Save**, then **Submit**. The goods leave your stock now.

Prices come from the order and can't be changed here. Press **Show prices** to see them.

**When the customer has the goods**, open the delivery, type who received them and press **They received it**. If they didn't take everything, choose **Not all of it** and type what came back: it goes back to your stock, stays to be delivered on the order and isn't invoiced. If everything came back, cancel the delivery instead.

**Make the invoice** is for what the customer took. You can press it before they confirm. Once it is invoiced, use a sales return for goods that come back.

The list shows what is **On the way**, and **To invoice** what was received and has no invoice yet.

## Purchase Invoice

**Buying → Purchase Invoice → New**, the same way, with the **supplier**, their invoice number and date, and the buying price list. With **Update Stock**, the goods are added to the warehouse at their net cost (taxes that are recovered go to the tax account, not the stock cost). Items that don't keep stock go to their **expense account** from the item's defaults.

If the supplier has a **Tax Withholding** category (for example 3%), the tax is deducted: you owe the supplier the total less the tax, and the tax goes to the withholding account to be paid to the tax office.

## From purchase request to invoice

Buying can also go step by step: **Purchase Request → Purchase Order → Purchase Receipt → Purchase Invoice**.

- A **Purchase Request** (Buying → Purchase Request) says what is needed and for which warehouse, without supplier or prices. **Make Purchase Order** asks for the supplier and opens the order as a draft; fill in the prices and submit. The request shows *Pending*, *Partly Ordered* or *Ordered*.
- A **Purchase Order** shows **Received (%)** and **Billed (%)**, with a status such as *To Receive and Bill* or *Completed*. **Make Purchase Receipt** and **Make Purchase Invoice** copy what is left.
- A **Purchase Receipt** adds the goods to stock at their cost. Until the supplier's invoice arrives, that value waits on the **Received Not Billed** account (in the Iraqi chart, 23263 مصاريف مستحقة).
- The **Purchase Invoice** made from a receipt moves that value to what you owe the supplier. If the invoice price differs from the receipt, the difference goes to the stock adjustment account. It doesn't add the goods to stock again.

**Uses Purchase Receipts** (Setup → Company → Selling and Buying): switch it on when goods are always received with a receipt. Leave it off when the purchase invoice adds the goods (**Update Stock**); such an invoice also counts as received on its order.

You can't receive or bill more than was ordered, and documents used by later ones can't be cancelled until those are.

Drafts can be saved without prices; every line needs a price when the document is submitted.

## Returns

When a customer brings goods back, open **Selling → Sales Return → New return**, or open their invoice and click **Make Return**. The page asks four things, from top to bottom.

**1. Which sale is it?** Type the invoice number or the customer's name or phone, and choose the invoice. You see what it came to, what they paid and what is left to pay.

**2. What came back?** Type how many of each item came back, or click **Everything came back**. Prices and taxes are the invoice's. You can never return more than was sold (earlier returns count).

If the goods were sold with free ones, Zanix works out how many free ones belong to what came back and asks **Do the free goods come back too?** For example, they got 36 free with 720, so for 100 that is 5. If the answer is No, they can keep them free, or keep them and pay: the price is taken off what you give back. Free goods that were paid for this way can't come back on that invoice later.

**3. What happens to the money?**

- **Take it off what they owe:** the return lowers what is left to pay on that invoice. Anything beyond that stays as credit on their account (a negative amount in Accounts Receivable).
- **Give money back now:** the money is paid from the payment method you choose, for example Cash. A manager must approve it. If the invoice was only partly paid, you choose what goes first: **Money back first** gives back up to what they paid, and the rest lowers their debt; **Their debt first** lowers the debt, and gives cash only for what is over.

**4. Where do the goods go?**

- **Back to stock:** into the warehouse you choose, at the cost they left at.
- **All damaged:** into the **Damaged Goods** warehouse. Zanix makes it the first time, and nothing can be sold from it (see *Stock basics*).
- **Some of each:** type how many of each item are damaged.
- **Not with us:** stock stays the same.

The dark bar shows the total, what comes off their debt and what you give back. Click **1. Save**, then **2. Submit**. Cancelling a return undoes everything.

**Without a receipt:** choose **No receipt** and add the items; they're priced at today's price. A manager must type their PIN to approve it, always. If you don't choose a customer for a refund, it is recorded for the walk-in customer. Batch items need their receipt.

**The list** of sales returns shows which invoice each one is for and whether the money came off their debt or was given back. Choose a tab, search by return, invoice or customer, or open **Filters** to see only those without a receipt.

**Purchase returns** work the same way from a purchase invoice: the goods go back to the supplier and leave stock, and what you owe the supplier goes down (or the supplier refunds you). If the goods' current cost differs from what was paid, the difference goes to stock adjustment.

## Manager approval

Some sales need a manager's approval before they can be submitted:

- a line with a bigger discount than the user's roles allow (see *Users, roles and permissions*);
- a sales order or invoice that would take the customer over their **credit limit** for the company (set on the customer, under Credit Limits; what they already owe counts);
- a return that **refunds** money.

Zanix says which rule was passed. A manager types their PIN in **Manager PIN** (on a sales invoice, beside **Approve** above the dark bar), then save and submit. The manager's name is kept on the document (the PIN never is) and the approval goes into the security log. On a sales invoice, the approval is for the invoice the manager saw: changing the customer, an item, a discount or the payment asks again. Managers approve their own sales without a PIN.

When an invoice sells an item for less than its current cost, Zanix warns you (**Selling below cost**) but lets you go on.

## Item defaults

On an item, **Defaults per Company** sets, for each company, the item's usual **warehouse**, **sales account** and **expense account**. Empty values use the company's.

## Payment terms

**Accounting → Payment Terms Template:** rows of a portion (%) and the number of days after the invoice it is due, for example *50% after 0 days* and *50% after 30 days*. The portions must add up to 100%. Set the usual terms on each customer and supplier.

## Payments

**Accounting → Payment → New.** Choose **Receive** (money from a customer) or **Pay** (money to a supplier), and the customer or supplier. The form shows their **Outstanding Balance** (what they still owe on their invoices, in the company's currency) and how many **Open Invoices** they have.

- **Money:** one row per payment method and currency. For example a customer pays $100 in cash and 50,000 IQD by FIB: two rows. Each method's account decides its currency; amounts in another currency are converted at your rate for the day (or the rate you type).
- **Invoices:** click **Auto allocate** to share the money out over their unpaid invoices, oldest due first (then oldest invoice): it adds the rows itself, and the last invoice it reaches may be paid in part. Or add rows yourself: the **Invoice** field lists their unpaid and partly paid invoices as soon as you click it, with each one's date, total, outstanding amount and currency, and fills in the total and outstanding when you choose one. You can change any amount, or add and remove rows. **Received / Paid**, **Allocated** and **Unallocated** follow as you type. Changing the customer asks first, then empties the rows, since they belong to the old customer.
- **Paying on account:** a customer often pays part of what they owe, not a particular invoice. For example they owe 5,000 across eleven invoices and pay 3,000 now: enter 3,000 and click **Auto allocate**. Whatever isn't allocated stays on their account as **credit**. To use it later, open the submitted payment and click **Allocate credit to invoices**: it pays their oldest unpaid invoices (in the company's currency) without recording the money a second time. The invoice's **Use advances and credit** does the same from the invoice.
- **Tax withheld by the customer:** when a customer pays less because they withheld tax (for example 3.3%), enter it here. It counts towards the invoices and goes to the customer's withholding account.

When you submit, the invoices' **Outstanding** amounts go down and they show **Partly Paid** or **Paid**; the payment schedule is paid oldest part first. An invoice in another currency is settled at the rate it was invoiced at; if today's rate gives more or less in the company's currency, the difference goes to the company's **exchange gain** or **exchange loss** account (in the Iraqi chart, 4355 and 3355).

An invoice can't be cancelled while payments are allocated to it; cancel the payments first, and the invoice becomes unpaid again. Cancelling a payment gives back everything it paid, including credit used later. The **Customer Statement** shows each payment once, at its full amount, with the invoices it paid.

Every company starts with a **Cash** payment method on its cash account. Add others (FIB, ZainCash, bank transfer…) under **Accounting → Payment Method**.

## Cheques

To receive or pay by cheque, add a money row on the Payment with the bank's payment method and type the **Cheque No.**, the **Cheque Date** written on it (empty: the payment date) and the bank it is drawn on. The cheque settles the invoices straight away, but the money waits in the company's **Cheques Received** account (or **Cheques Issued** for cheques you give) until the bank pays it. In the Iraqi chart these are 13441 (cheques under collection) and 23224.

Each cheque appears under **Accounting → Cheque**, **In Hand** until you mark it:

- **Cleared:** the bank paid it. Choose the date; the money moves into the bank account.
- **Bounced:** the bank refused it. Its payment is cancelled, so the invoices it paid are owed again (also after it was marked Cleared). When the payment also had other money, cancel and amend the payment yourself instead.

Three days before a cheque's date, the people who handle payments are reminded (in Zanix and on Telegram) to deposit it, or to make sure the bank has the money for a cheque you issued. Cheques are kept in the company's currency.

## Using advances and credit

Money a customer paid before an invoice existed (an **advance**) and credit left on their account by a return are both kept on the customer. When a later invoice is submitted, click **Use advances and credit** on it: Zanix takes them off what the invoice still owes, oldest first, and lists them under **Advances and Credit Used**. Nothing is posted again; the money was already on the customer's account. Supplier invoices work the same way with advances paid to the supplier.

If the invoice is cancelled, the advances and credit become free again. If the payment or return is cancelled, the invoices it was used on owe that amount again.

This works for invoices in the company's currency. For an invoice in another currency, use a Payment, which handles the exchange difference.

## Who owes what

**Reports → Accounts Receivable** lists what each customer still owes, invoice by invoice, with the due date, days overdue and the amount in each age column (not due yet, 1–30, 31–60, 61–90 and over 90 days). Advances appear as negative amounts. Switch on **One line per customer** for a summary, and choose a **Territory** to see only the customers in it and in its zones. **Accounts Payable** does the same for what the company owes suppliers.
