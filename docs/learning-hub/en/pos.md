---
title: Point of sale (POS)
module: pos
screens: [d/pos_profile, d/pos_shift]
---

# Point of sale (POS)

## POS profiles

A POS profile describes one till or shop: **POS → POS Profile → New**.

- **Sells From:** the warehouse the till's goods leave.
- **Cash Method:** the cash drawer's payment method. Sales made while the internet is down are cash only.
- **Other Payment Methods:** FIB, ZainCash, card and so on accepted at this till.
- Optionally a **Walk-in Customer** (used when the cashier doesn't choose one), a price list and a branch.

## Cashier shifts

Every cashier works in a **shift**.

1. **Open:** **POS → POS Shift → New**, choose the till, and type the **Opening** money in the drawer for each method (usually only cash). Saving opens the shift. A cashier can have one open shift per till.
2. **Sell:** sales made at the till are counted in the shift: what each payment method took, and refunds paid back.
3. **Close:** count the money and type the **Counted** amount for every method (0 where there is nothing), then **submit** the shift. Zanix shows for each method the **Expected** amount (opening + money taken − money paid back) and the **Difference**. A negative difference is money missing; explain it under Remarks.

**Reports → Cashier Shifts** lists the shifts of a period with their sales and, per payment method, the opening, expected and counted money and the differences.
