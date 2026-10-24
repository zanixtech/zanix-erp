---
title: Accounting basics
module: accounting
screens: [documents.list:account, documents.list:fiscal_year, documents.list:cost_center, documents.list:currency_exchange, documents.list:payment_method, documents.list:journal_entry]
---

# Accounting basics

## What a new company gets

Every company starts with:

- a **chart of accounts** (Accounting → Chart of Accounts): the **Iraqi Unified Accounting System** (2026, IFRS-aligned, in Arabic, exactly as published), which you can extend at any time;
- a **main cost center** (for example "Main - ZT");
- a **fiscal year** for the current calendar year;
- numbering for journal entries (JV-2026-00001 …).

## Fiscal years

Each company chooses its own fiscal years (**Accounting → Fiscal Year**): a name (for example "2026" or "2026-2027"), a start date and an end date, at most one year long. Fiscal years of a company can't overlap. Every entry must be dated inside a fiscal year; if none covers the date, Zanix tells you to add it.

When a year is **closed**, nothing can be posted on dates inside it, and documents dated in it can't be cancelled. Correct mistakes with a new entry dated in the open year instead.

## Chart of accounts

Accounts are arranged in a tree. **Groups** (like *Current Assets* or *Expenses*) hold other accounts; entries always go to the non-group accounts inside them.

**Accounting → Chart of Accounts** shows the chart in two styles. Switch with the buttons at the top; Zanix remembers your choice.

- **Tree:** groups open and close with a click. Each row shows the number, the name, the type and the balance, and a group's balance includes everything inside it. Hover a row for **Open** and **Add sub-account** (the new account starts with that parent filled in).
- **Tiles:** groups are folders and accounts are documents, like files on a desktop. Double-click a folder to go inside (tap once on a phone or tablet), and double-click an account to open it. The path at the top takes you back, and so does Backspace.

In both styles, search by name, or by number from the beginning (for example "134" finds all the cash accounts). Companies you can see are listed in the selector. **List view** shows the plain list with filters.

To add an account: **New account**, type the name and an optional number, choose the **parent group**, and choose the **root type**, which must match the parent (Asset, Liability, Equity, Income or Expense). Optionally choose an **account type** (Cash, Bank, Receivable, Payable, Tax …) and an **account currency** if the account is kept in another currency, for example a USD bank account.

Zanix stops mistakes: an account can't be placed under a non-group, numbers can't repeat in a company, and a group that still holds accounts can't stop being a group.

## Cost centers

Cost centers let you see spending per branch or project (**Accounting → Cost Center**). Leave a journal line's cost center empty to use the company's main one.

## Exchange rates

Your company types its **own daily rate** (**Accounting → Currency Exchange → New**): the date, *from* currency, *to* currency, and the rate. For example 1 USD = 1470 IQD, your market rate rather than the central bank's. One rate per pair per day; the opposite direction is worked out automatically.

If nobody has entered today's rate, Zanix uses the most recent earlier rate.

## Payment methods

List how money comes in (**Accounting → Payment Method**): Cash, FIB, ZainCash, FastPay, Qi Card, bank card, bank transfer … and link each to its own account (usually a Cash or Bank account). Shift closings and payments then show each method separately.

## Journal entries

A journal entry records any transaction directly in the accounts (**Accounting → Journal Entry → New**):

1. Check the **posting date** and type a **title**.
2. Add at least two lines. On each line choose an **account** (only accounts that can take entries are offered) and type a **debit** *or* a **credit**.
3. **Total debit must equal total credit exactly.** Zanix never rounds amounts, so if they differ even by 0.001, it shows the difference.
4. **Save**, then **Submit**. Submitting posts the entry to the ledger.

Lines in an account kept in another currency are converted at your daily rate. To correct a submitted entry, **cancel** it (which adds reversing entries; nothing is deleted) and **amend** it.

*Reports (general ledger, trial balance, balance sheet, income statement) come next.*
