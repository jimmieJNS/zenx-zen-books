# Zen Books — instructions
Tools > Zen Books. Dashboard: bank available balance + store profit
(month/last month/YTD) side by side; labor profit stays separate. The
Dashboard also shows the due-date tracker (open bills soonest first;
red = overdue, yellow = due within 7 days) and the Tax reserve card
(see below). Zen Books is standalone — no recurring-bills plugin is
included or required.
1. Vendors: add each payee once and set Type — Vendor (materials/supplies) or Contractor (services for your business) (paid via Bills/Pay Bills, 1099-tracked, never W-2 payroll). Remit name/address, your account # with them, terms, 1099 flag. The Payroll tab also has Vendors and Contractors fields to pick/quick-add and see open + paid-this-year.
2. Bills: enter invoice #, amount, dates; attach the bill PDF/photo/email (.eml/.msg) if you have it.
   Same vendor + invoice # twice is blocked. Credit memo = negative amount.
3. Pay Bills: tick "Pay in full" next to each bill to pay (or type the amount
   per bill; blank = skip, less = partial), pick account, starting check
   number, date, and check style. Preview check first if you want to see it —
   watermarked PDF in a new tab, no check number used, nothing recorded.
   Then Record & Print, open the PDF, load stock, print at 100% / Actual size.
4. Register: every check/deposit/fee with running balance. Void needs a reason
   and reopens the bills; "Reprint PDF (same #)" is for a printer jam / lost
   PDF with the stock still good, "Void & reissue (new #)" burns the ruined
   number and issues the next one.
   Confirm suggested deposits only after adjusting to the real bank deposit.
5. Reconcile: upload the bank CSV/OFX/QFX statement (PDF stored only), review
   match suggestions (confirm/reject/add/ignore — nothing auto-clears), tick
   cleared items, difference must be $0.00 to finalize. Save/resume anytime;
   reopening a finalized month needs a reason and is audited.
6. Reports: AP aging, vendor history, 1099 totals, outstanding checks,
   reconciliation history, CSV exports for your accountant (audited downloads).
7. Payroll: add employees (own names, W-4, rate/salary, frequency, overtime),
   recurring earnings/deductions, create a pay run, import Time Clock hours or
   type them, add bonus/commission, review gross-to-net + tax liability,
   Preview checks (watermarked, no check number used, run stays draft), then
   finalize to issue payroll checks with pay stubs. Federal withholding is an
   ESTIMATE — verify tax settings with your accountant / IRS Pub 15-T.
8. Settings: allowed profiles, signature on/off, opening balance, next check
   number, default check style + per-style alignment offsets/tests, statement
   retention months, payroll tax settings/brackets.
Blank check stock is cash — keep it locked up.

## Tax reserve

The Dashboard Tax reserve card shows sales tax collected this week (Monday–Sunday),
last week, and this month, minus tax transfers/payments recorded this month.
Transfer the amount shown at week's end so it is not spent, then record it on the
Register as Tax transfer (set aside) or Tax payment (paid). Recording it lowers
the amount to transfer.

## Accounting-system export

Reports > Export for your accountant: pick format, bank account, and date
range. QuickBooks Desktop IIF carries bills + checks + deposits as balanced
double-entry (File > Utilities > Import > IIF Files); bills book to Accounts
Payable / Uncategorized Expense (or the bill category), bill payments clear
Accounts Payable, deposits to Uncategorized Income, payroll to Payroll
Expenses — re-code Uncategorized after import. QuickBooks Online CSV
(Date, Description, Amount), Xero CSV, Sage CSV, and OFX/QFX carry bank
transactions only; open bills ride in the IIF and generic CSV. Import each
date range once only (re-importing duplicates), back up the accounting file
first, and rename/merge accounts after import if names differ.
