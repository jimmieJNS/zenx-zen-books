# Zen Books — instructions

## Installation

1. Back up your store files and database.
2. Unzip the download. It contains one folder: `JnsChecks/v1.0.1/`.
3. Copy that folder so the store contains:
   `zc_plugins/JnsChecks/v1.0.1/manifest.php`
   (Do not copy the GitHub repository root as the plugin folder, and do not
   rename `JnsChecks`.)
4. In Zen Cart admin go to **Modules > Plugin Manager**, find **Zen Books**,
   and click **Install**.
5. Go to **Tools > Zen Books**, open **Settings**, and set the bank account,
   opening balance/date, next check number, time zone, allowed profiles, and
   payroll tax settings before entering real money.

Requirements: Zen Cart 2.2.0-2.2.2, PHP 8.2+. FPDF 1.81 by Olivier Plathey
is bundled in `admin/includes/classes/fpdf/` with its license; no separate
PDF library is required. Time Clock hours import is optional and only appears
when compatible `jns_time_clock_*` tables exist. Store-profit product cost is
optional and only used when a `products.products_cost` column exists; on a
stock store cost coverage is shown as unknown/$0 rather than failing.
Database table prefixes (`DB_PREFIX`) are supported.

Private bill/statement/signature files are stored in `private/jns_checks`
beside the store folder, with deny/index files. If your store is in a
subfolder and that location would be inside the document root, uploads are
refused with an explanation instead of storing financial files web-accessibly;
ask your host for a non-web-accessible private directory/layout.

Seeded federal payroll figures are **2025 estimates**. Verify/update all tax
rates, wage bases, standard deductions, and brackets for the current tax year
with your accountant / IRS Pub 15-T before paying anyone.

## Upgrade

Back up first, replace `zc_plugins/JnsChecks/v1.0.1/` with the new package
contents (or use Plugin Manager upgrade when a newer version folder is
provided), then run Plugin Manager upgrade/install as prompted. Schema changes
run only during install/upgrade, not on every page load. Financial data is
preserved.

## Uninstall

In **Modules > Plugin Manager**, uninstall **Zen Books**. That removes the
Tools menu entry, admin-profile page registration, and Zen Books configuration
keys/group. By design it **keeps financial records** so an accidental uninstall
does not destroy books: the 18 `jns_checks_*` tables (with your DB prefix, if
any) and the `private/jns_checks` files remain, and reinstalling reconnects to
them.

### Complete removal / purge (only if you truly want the books gone)

Back up first. After Plugin Manager uninstall, delete the plugin folder
`zc_plugins/JnsChecks/`, delete the private folder `private/jns_checks`
beside the store folder, and run SQL like the following, replacing `PREFIX_`
with your Zen Cart `DB_PREFIX` (often blank):

```sql
DROP TABLE IF EXISTS
 PREFIX_jns_checks_pay_run_lines, PREFIX_jns_checks_pay_run_items,
 PREFIX_jns_checks_pay_runs, PREFIX_jns_checks_employee_recurring,
 PREFIX_jns_checks_employees, PREFIX_jns_checks_settings,
 PREFIX_jns_checks_audit, PREFIX_jns_checks_statement_lines,
 PREFIX_jns_checks_statement_files, PREFIX_jns_checks_reconciliations,
 PREFIX_jns_checks_register_entries, PREFIX_jns_checks_payment_allocations,
 PREFIX_jns_checks_payments, PREFIX_jns_checks_bill_files,
 PREFIX_jns_checks_bill_lines, PREFIX_jns_checks_bills,
 PREFIX_jns_checks_vendors, PREFIX_jns_checks_bank_accounts;
DELETE FROM PREFIX_configuration WHERE configuration_key LIKE 'JNS_CHECKS_%';
DELETE FROM PREFIX_configuration_group
 WHERE configuration_group_title='Zen Books'
   AND configuration_group_description='Zen Books checks and bank settings';
DELETE FROM PREFIX_admin_pages_to_profiles WHERE page_key='toolsJnsChecks';
```

This permanently deletes Zen Books financial data. It does not delete Zen Cart
orders/products/customers.

Tools > Zen Books. Dashboard: bank available balance + store profit
(month/last month/YTD) side by side; labor profit stays separate. The
Dashboard also shows the due-date tracker (open bills soonest first;
red = overdue, yellow = due within 7 days) and the Tax reserve card
(see below). Zen Books is standalone — no recurring-bills plugin is
included or required.
1. Vendors: add each payee once and set Type — Vendor (materials/supplies) or Contractor (services for your business) (paid via Bills/Pay Bills, 1099-tracked, never W-2 payroll). Remit name/address, your account # with them, terms, 1099 flag. The Payroll tab also has Vendors and Contractors fields to pick/quick-add and see open + paid-this-year. To clean up the list, use **Remove** (or **Delete**) on the Vendors tab: a vendor/contractor with bill/payment history is deactivated — hidden from every pick list, history/reports/1099 kept, reactivatable under "Removed vendors" — and one with no history is deleted. Removal is blocked while open bills remain; pay or void those first.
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

---

## Install

1. Back up your store files and database, and test on a copy of your store
   first if you can.
2. Unzip the download and copy the plugin folder so the store contains
   `zc_plugins/JnsChecks/v1.0.1/manifest.php` (that is, upload the `JnsChecks`
   folder into `zc_plugins/`, keeping the `v1.0.1` version folder inside it).
   Do not rename the `JnsChecks` folder and do not copy the files loose into
   the store root. No core files are edited.
3. In Zen Cart admin go to **Modules > Plugin Manager**, find the plugin,
   and click **Install**.
4. Go to **Tools > Zen Books > Settings** and set the bank account,
   opening balance/date, next check number, time zone, allowed profiles,
   and payroll tax settings before entering real money.

## Upgrade

Back up first. Replace `zc_plugins/JnsChecks/v1.0.1/` with the new
package contents (or add the newer version folder) and run the Plugin
Manager upgrade/install as prompted. Schema changes run only during
install/upgrade; all financial data and settings are preserved.

## Uninstall

In **Modules > Plugin Manager**, uninstall **Zen Books**. That removes
the **Tools > Zen Books** menu entry, admin-profile page registration,
and the `JNS_CHECKS_*` configuration keys/group.

## Data retained / purge (complete removal)

Retained on uninstall, on purpose, so an accidental uninstall cannot
destroy the books: the 18 `jns_checks_*` tables (with your `DB_PREFIX`,
if any) — `jns_checks_bank_accounts`, `jns_checks_vendors`,
`jns_checks_bills`, `jns_checks_bill_lines`, `jns_checks_bill_files`,
`jns_checks_payments`, `jns_checks_payment_allocations`,
`jns_checks_register_entries`, `jns_checks_reconciliations`,
`jns_checks_statement_files`, `jns_checks_statement_lines`,
`jns_checks_audit`, `jns_checks_settings`, `jns_checks_employees`,
`jns_checks_employee_recurring`, `jns_checks_pay_runs`,
`jns_checks_pay_run_items`, `jns_checks_pay_run_lines` — and the private
files (bill/statement attachments, signature image) in
`private/jns_checks` beside the store folder. Reinstalling reconnects to
them. Optional data is only read when present: Time Clock
`jns_time_clock_*` tables and a `products.products_cost` column are
detected, never required and never modified.

To purge completely after uninstalling: delete the
`zc_plugins/JnsChecks/` folder, delete the `private/jns_checks` folder
beside the store, and run the SQL below, replacing `PREFIX_` with your
Zen Cart `DB_PREFIX` (often blank). **Warning:** this permanently
deletes all Zen Books financial data. It does not delete Zen Cart
orders, products, or customers.

```sql
DROP TABLE IF EXISTS
 PREFIX_jns_checks_pay_run_lines, PREFIX_jns_checks_pay_run_items,
 PREFIX_jns_checks_pay_runs, PREFIX_jns_checks_employee_recurring,
 PREFIX_jns_checks_employees, PREFIX_jns_checks_settings,
 PREFIX_jns_checks_audit, PREFIX_jns_checks_statement_lines,
 PREFIX_jns_checks_statement_files, PREFIX_jns_checks_reconciliations,
 PREFIX_jns_checks_register_entries, PREFIX_jns_checks_payment_allocations,
 PREFIX_jns_checks_payments, PREFIX_jns_checks_bill_files,
 PREFIX_jns_checks_bill_lines, PREFIX_jns_checks_bills,
 PREFIX_jns_checks_vendors, PREFIX_jns_checks_bank_accounts;
DELETE FROM PREFIX_configuration WHERE configuration_key LIKE 'JNS_CHECKS_%';
DELETE FROM PREFIX_configuration_group
 WHERE configuration_group_title = 'Zen Books'
   AND configuration_group_description = 'Zen Books checks and bank settings';
DELETE FROM PREFIX_admin_pages_to_profiles WHERE page_key = 'toolsJnsChecks';
```

## External services

**None.** Zen Books makes no external service calls: no bank connection,
no statement download, no cloud sync. Statement files (CSV/OFX-QFX/PDF)
are uploaded by you and parsed locally; exports (CSV, QuickBooks IIF/CSV,
Xero, Sage, OFX/QFX) are files you download. PDFs are generated locally
with the bundled FPDF library. Never enter bank login credentials into
this plugin — it never asks for them.

## Multiple accounts (bank, PayPal, cash)

Settings > Accounts: add an account (Bank / PayPal / Cash / Other) with its
real opening balance on the opening date, and use **Show account** to pick
which account you are editing. The Register and Reconcile account pickers
show each account's balance and switch as soon as you pick one.

Money moving between your own accounts (for example PayPal to the bank) is
recorded once with **Register > Transfer between accounts**: it comes out of
the source account and into the destination account, netting to $0 across
accounts. Do not also add it as a deposit in the destination account, or it
counts twice. Past transfers already recorded as bank deposits stay as they
are — start the new account at today's real balance so old money is not
counted again.

Suggested deposits are account-aware: PayPal-paid orders only suggest into a
PayPal account, and bank suggestions exclude PayPal orders. Printed checks
can only come from a bank account; pay bills from PayPal with Method: PayPal.
