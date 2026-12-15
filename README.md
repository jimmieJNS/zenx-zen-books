# Zen Books (zenX)
Vendor bills, check printing, bank register, reconciliation, reports and
W-2 payroll for Zen Cart 2.2.x admin. Phases 1-3 in the v1.0.0 folder:
- Phase 1: vendors + contractors doing work (payee Type; contractors 1099-tracked via bills, shown as fields on Payroll), bills (PDF/photo/email (.eml/.msg) attachments outside web root), pay-bills
  runs (one check per vendor, amount in words, invoice stubs; tick
  "Pay in full" per bill or type a partial amount; watermarked preview
  PDF uses no check number and records nothing),
  print-confirm/void/reissue (check numbers never reused), bank register with
  running balance, suggested deposits from store sales (confirm before posting).
- Phase 2: reconciliation (begin/tick/live difference/finalize only at $0.00,
  save-resume, history, audited reopen, outstanding lists), statement upload
  CSV (remembered column mapping) / OFX-QFX (FITID dedupe, LEDGERBAL) / PDF
  stored-only, auto-match suggestions with review buckets (never auto-clear),
  reports: AP aging, vendor history, 1099 totals, outstanding checks,
  reconciliation history, CSV exports for your accountant.
- Phase 3: proper W-2 payroll in employees' own names (SSN last-4 only),
  hourly/salary, overtime, recurring + per-run earnings/deductions (pre/post
  tax), optional Time Clock hours import (when compatible tables exist) with open-punch flags, configurable
  percentage-method federal withholding ESTIMATE (verify with your accountant /
  IRS Pub 15-T), SS/Medicare/FUTA/SUTA liability summary, payroll checks with
  pay stubs in the same register/numbering, YTD, W-2 data CSV.
- Check styles: voucher top (default) / middle / bottom, 3-per-page,
  standard top, wallet; selectable in Settings and at print time, per-style
  alignment offsets + alignment test PDF per style.
- Dashboard: bank available balance and store profit (month/last month/YTD)
  side by side, components shown; service labor profit is kept separate
  and never combined into store profit. Also a due-date tracker (open bills
  soonest first, overdue / due-within-7-days flagged) and a sales-tax
  reserve card (tax collected this week / last week / this month, less tax
  transfers/payments recorded, so the amount to set aside is shown).
- Exports for your accountant: generic CSV, QuickBooks Desktop IIF,
  QuickBooks Online CSV, Xero CSV, Sage CSV and OFX/QFX (see INSTRUCTIONS).
  Zen Books is standalone: it does not include, and does not require, any
  recurring-bills plugin.
Allow-listed admin profiles, append-only audit log. Money is integer cents.
Checks assume pre-printed MICR stock; no bank account/routing numbers stored.

## Installation

1. Back up your store files and database.
2. Unzip the download. It contains one folder: `JnsChecks/v1.0.0/`.
3. Copy that folder so the store contains:
   `zc_plugins/JnsChecks/v1.0.0/manifest.php`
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

Back up first, replace `zc_plugins/JnsChecks/v1.0.0/` with the new package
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

## License

Licensed under the **GNU General Public License v2.0** (the same licence Zen Cart itself uses) — see [LICENSE](LICENSE).

---

## Install

1. Back up your store files and database, and test on a copy of your store
   first if you can.
2. Unzip the download and copy the plugin folder so the store contains
   `zc_plugins/JnsChecks/v1.0.0/manifest.php` (that is, upload the `JnsChecks`
   folder into `zc_plugins/`, keeping the `v1.0.0` version folder inside it).
   Do not rename the `JnsChecks` folder and do not copy the files loose into
   the store root. No core files are edited.
3. In Zen Cart admin go to **Modules > Plugin Manager**, find the plugin,
   and click **Install**.
4. Go to **Tools > Zen Books > Settings** and set the bank account,
   opening balance/date, next check number, time zone, allowed profiles,
   and payroll tax settings before entering real money.

## Upgrade

Back up first. Replace `zc_plugins/JnsChecks/v1.0.0/` with the new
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
