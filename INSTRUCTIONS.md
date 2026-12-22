# zenX Zen Books — instructions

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

Tools > zenX Zen Books. Dashboard: bank available balance + store profit
(month/last month/YTD) side by side; labor profit stays separate. The
Dashboard also shows the due-date tracker (open bills soonest first;
red = overdue, yellow = due within 7 days) and the Tax reserve card
(see below). zenX Zen Books is standalone — no recurring-bills plugin is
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
   If a suggested day is already recorded another way, use **Already
   handled** (or **Start fresh** to clear the whole list) — nothing posts
   and that day does not come back.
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

Suggested deposits are account-aware and fresh: PayPal-paid orders only
suggest into the PayPal account, cash orders only into the cash account, and
card/Zelle orders only into the primary bank account (a second bank account
such as Savings is never offered the same sale). Nothing before the account
opening date is suggested. Check, store-credit, house-credit/on-account and
unknown-tender orders, and cancelled/refunded/quote/on-account/in-house/
awaiting-payment statuses, are never suggested — record a check deposit by
hand for the amount actually received (it may be a partial deposit). A day
you confirm or mark **Already handled** never comes back as a whole-day
total; only newer orders that same day can suggest again, on their own.
**Start fresh** clears every currently suggested day without posting. Printed checks
can only come from a bank account; pay bills from PayPal with Method: PayPal.

## Rename note (v1.0.3)

This plugin was renamed from `JnsChecks` to `ZenxChecks` in v1.0.3: folder, classes, constants, functions, admin page key, CSS/JS/session and language names now use the zenX name. Install v1.0.16 from the Plugin Manager (install or upgrade); the installer migrates the legacy plugin registration, version history, admin page/profile access and any stored set_function references. After verifying, delete the old `JnsChecks` folder. Configuration keys (`JNS_CHECKS_*`) are kept under their original names so existing settings, allowed profiles and signature choices carry over unchanged through the rename; renaming the keys would orphan those values. The `zenx_checks_*` tables and all financial data are preserved untouched. Existing private files stay in `private/jns_checks` (dual-read); new installs use `private/zenx_checks`. Legacy admin page key `toolsJnsChecks` is migrated to `toolsZenxChecks`.

## Labor Check calculator (optional, off by default)

This is a site-specific extra, **disabled by default** in the generic
package. It only appears on a site where an administrator has set
`labor_check_enabled=1` in the Zen Books settings table. Stores that do
not enable it see no Labor Check tab and no job list.

Tools → zenX Zen Books → **Labor Check**. For paying an installer/crew when
the customer labor price already includes the store markup:

**Installer check = customer labor total × % paid ÷ (1 + markup %)**

The store keeps the rest of the paid labor. Markup % is set per site/job
(customer = installer × (1 + markup)); tick **No store markup on this labor** for
labor the store does not mark up. Fill **Job total** and **Received** and
% paid figures itself (a half deposit = 50%).

Example: labor $2,000.00, job $4,000.00, received $2,000.00 (50%),
25% markup → check **$800.00**, store keeps $200.00.

**Create bill & go to Pay Bills** enters one bill to the payee (created as a
contractor if new, 1099-tracked) with the math in the memo, then lands on
Pay Bills: tick **Pay in full**, **Preview check**, then **Record & Print**.
Nothing is paid until that last step. The same work order run twice on the
same day is blocked as a duplicate bill.

### In-house job statuses

Under the calculator is the **In-house jobs** list. Statuses: **Quoted,
Scheduled, In progress, On hold, Done — awaiting customer payment,
Customer paid, Labor check written, Closed, Cancelled**. Change a status
right in the list (it saves on pick), add jobs with the form under the list,
and creating a labor bill above saves its job row automatically with the
status you picked. **Calculator** on a job row reloads its numbers above.

## Admin layout (v1.0.16)

Each tab opens with its heading, a short help line and count/access chips. The tab bar and the Search / Expand all / Collapse all toolbar stick while you scroll; search filters the cards, table rows and setting rows on the page you are on. Cards and Settings sections collapse. Settings shows labels and help on the left with fields on the right. Changing a settings or money form shows a sticky save bar with an Unsaved changes warning, and leaving the page with unsaved changes asks first. Status words show as badges, and the page is readable in admin light and dark mode. Layout only — handlers, fields, settings and all check/payroll/accounting behavior and data are unchanged.
