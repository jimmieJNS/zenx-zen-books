# zenX Zen Books (zenX)
Vendor bills, check printing, bank register, reconciliation, reports and
W-2 payroll for Zen Cart 2.2.x admin. Phases 1-3 in the v1.0.16 folder:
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
  zenX Zen Books is standalone: it does not include, and does not require, any
  recurring-bills plugin.
Allow-listed admin profiles, append-only audit log. Money is integer cents.
Checks assume pre-printed MICR stock; no bank account/routing numbers stored.

Support: https://www.zen-cart.com/threads/207572

## Installation

1. Back up your store files and database.
2. Unzip the download. It contains one folder: `ZenxChecks/v1.0.16/`.
3. Copy that folder so the store contains:
   `zc_plugins/ZenxChecks/v1.0.16/manifest.php`
   (Do not copy a repository root as the plugin folder, and do not
   rename `ZenxChecks`.)
4. In Zen Cart admin go to **Modules > Plugin Manager**, find **zenX Zen Books**,
   and click **Install**.
5. Go to **Tools > zenX Zen Books**, open **Settings**, and set the bank account,
   opening balance/date, next check number, time zone, allowed profiles, and
   payroll tax settings before entering real money.

Requirements: Zen Cart 2.2.0-2.2.2, PHP 8.2+. FPDF 1.81 by Olivier Plathey
is bundled in `admin/includes/classes/fpdf/` with its license; no separate
PDF library is required. Time Clock hours import is optional and only appears
when compatible `zenx_time_clock_*` tables exist. Store-profit product cost is
optional and only used when a `products.products_cost` column exists; on a
stock store cost coverage is shown as unknown/$0 rather than failing.
Database table prefixes (`DB_PREFIX`) are supported.

Private bill/statement/signature files are stored in `private/zenx_checks`
beside the store folder, with deny/index files. If your store is in a
subfolder and that location would be inside the document root, uploads are
refused with an explanation instead of storing financial files web-accessibly;
ask your host for a non-web-accessible private directory/layout.

Seeded federal payroll figures are **2025 estimates**. Verify/update all tax
rates, wage bases, standard deductions, and brackets for the current tax year
with your accountant / IRS Pub 15-T before paying anyone.

## Upgrade

Back up first, replace `zc_plugins/ZenxChecks/v1.0.16/` with the new package
contents (or use Plugin Manager upgrade when a newer version folder is
provided), then run Plugin Manager upgrade/install as prompted. Schema changes
run only during install/upgrade, not on every page load. Financial data is
preserved.

## Uninstall

In **Modules > Plugin Manager**, uninstall **zenX Zen Books**. That removes the
Tools menu entry, admin-profile page registration, and zenX Zen Books configuration
keys/group. By design it **keeps financial records** so an accidental uninstall
does not destroy books: the 18 `zenx_checks_*` tables (with your DB prefix, if
any) and the `private/zenx_checks` files remain, and reinstalling reconnects to
them.

### Complete removal / purge (only if you truly want the books gone)

Back up first. After Plugin Manager uninstall, delete the plugin folder
`zc_plugins/ZenxChecks/`, delete the private folders `private/zenx_checks` and, if present from a pre-rename install, `private/jns_checks`
beside the store folder, and run SQL like the following, replacing `PREFIX_`
with your Zen Cart `DB_PREFIX` (often blank):

```sql
DROP TABLE IF EXISTS
 PREFIX_zenx_checks_pay_run_lines, PREFIX_zenx_checks_pay_run_items,
 PREFIX_zenx_checks_pay_runs, PREFIX_zenx_checks_employee_recurring,
 PREFIX_zenx_checks_employees, PREFIX_zenx_checks_settings,
 PREFIX_zenx_checks_audit, PREFIX_zenx_checks_statement_lines,
 PREFIX_zenx_checks_statement_files, PREFIX_zenx_checks_reconciliations,
 PREFIX_zenx_checks_register_entries, PREFIX_zenx_checks_payment_allocations,
 PREFIX_zenx_checks_payments, PREFIX_zenx_checks_bill_files,
 PREFIX_zenx_checks_bill_lines, PREFIX_zenx_checks_bills,
 PREFIX_zenx_checks_vendors, PREFIX_zenx_checks_bank_accounts;
DELETE FROM PREFIX_configuration WHERE configuration_key LIKE 'JNS_CHECKS_%';
DELETE FROM PREFIX_configuration_group
 WHERE configuration_group_title='zenX Zen Books'
   AND configuration_group_description='zenX Zen Books checks and bank settings';
DELETE FROM PREFIX_admin_pages_to_profiles WHERE page_key='toolsZenxChecks';
```

This permanently deletes zenX Zen Books financial data. It does not delete Zen Cart
orders/products/customers.

## License

Licensed under the **GNU General Public License v2.0** (the same licence Zen Cart itself uses) — see [LICENSE](LICENSE).

---

## Data retained / purge (complete removal)

Retained on uninstall, on purpose, so an accidental uninstall cannot
destroy the books: the 18 `zenx_checks_*` tables (with your `DB_PREFIX`,
if any) — `zenx_checks_bank_accounts`, `zenx_checks_vendors`,
`zenx_checks_bills`, `zenx_checks_bill_lines`, `zenx_checks_bill_files`,
`zenx_checks_payments`, `zenx_checks_payment_allocations`,
`zenx_checks_register_entries`, `zenx_checks_reconciliations`,
`zenx_checks_statement_files`, `zenx_checks_statement_lines`,
`zenx_checks_audit`, `zenx_checks_settings`, `zenx_checks_employees`,
`zenx_checks_employee_recurring`, `zenx_checks_pay_runs`,
`zenx_checks_pay_run_items`, `zenx_checks_pay_run_lines` — and the private
files (bill/statement attachments, signature image) in
`private/zenx_checks` beside the store folder. Reinstalling reconnects to
them. Optional data is only read when present: Time Clock
`zenx_time_clock_*` tables and a `products.products_cost` column are
detected, never required and never modified.

To purge completely after uninstalling: delete the
`zc_plugins/ZenxChecks/` folder, delete the `private/zenx_checks` folder and, if present from a pre-rename install, the `private/jns_checks` folder
beside the store, and run the SQL below, replacing `PREFIX_` with your
Zen Cart `DB_PREFIX` (often blank). **Warning:** this permanently
deletes all zenX Zen Books financial data. It does not delete Zen Cart
orders, products, or customers.

```sql
DROP TABLE IF EXISTS
 PREFIX_zenx_checks_pay_run_lines, PREFIX_zenx_checks_pay_run_items,
 PREFIX_zenx_checks_pay_runs, PREFIX_zenx_checks_employee_recurring,
 PREFIX_zenx_checks_employees, PREFIX_zenx_checks_settings,
 PREFIX_zenx_checks_audit, PREFIX_zenx_checks_statement_lines,
 PREFIX_zenx_checks_statement_files, PREFIX_zenx_checks_reconciliations,
 PREFIX_zenx_checks_register_entries, PREFIX_zenx_checks_payment_allocations,
 PREFIX_zenx_checks_payments, PREFIX_zenx_checks_bill_files,
 PREFIX_zenx_checks_bill_lines, PREFIX_zenx_checks_bills,
 PREFIX_zenx_checks_vendors, PREFIX_zenx_checks_bank_accounts;
DELETE FROM PREFIX_configuration WHERE configuration_key LIKE 'JNS_CHECKS_%';
DELETE FROM PREFIX_configuration_group
 WHERE configuration_group_title = 'zenX Zen Books'
   AND configuration_group_description = 'zenX Zen Books checks and bank settings';
DELETE FROM PREFIX_admin_pages_to_profiles WHERE page_key = 'toolsZenxChecks';
```

## External services

**None.** zenX Zen Books makes no external service calls: no bank connection,
no statement download, no cloud sync. Statement files (CSV/OFX-QFX/PDF)
are uploaded by you and parsed locally; exports (CSV, QuickBooks IIF/CSV,
Xero, Sage, OFX/QFX) are files you download. PDFs are generated locally
with the bundled FPDF library. Never enter bank login credentials into
this plugin — it never asks for them.

## Rename note (v1.0.3)

This plugin was renamed from `JnsChecks` to `ZenxChecks` in v1.0.3: folder, classes, constants, functions, admin page key, CSS/JS/session and language names now use the zenX name. Install v1.0.16 from the Plugin Manager (install or upgrade); the installer migrates the legacy plugin registration, version history, admin page/profile access and any stored set_function references. After verifying, delete the old `JnsChecks` folder. Configuration keys (`JNS_CHECKS_*`) are kept under their original names so existing settings, allowed profiles and signature choices carry over unchanged through the rename; renaming the keys would orphan those values. The `zenx_checks_*` tables and all financial data are preserved untouched. Existing private files stay in `private/jns_checks` (dual-read); new installs use `private/zenx_checks`. Legacy admin page key `toolsJnsChecks` is migrated to `toolsZenxChecks`.

## Admin layout (v1.0.16)

Each tab opens with its heading, a short help line and count/access chips. The tab bar and the Search / Expand all / Collapse all toolbar stick while you scroll; search filters the cards, table rows and setting rows on the page you are on. Cards and Settings sections collapse. Settings shows labels and help on the left with fields on the right. Changing a settings or money form shows a sticky save bar with an Unsaved changes warning, and leaving the page with unsaved changes asks first. Status words show as badges, and the page is readable in admin light and dark mode. Layout only — handlers, fields, settings and all check/payroll/accounting behavior and data are unchanged.
