# zenX Zen Books — instructions

Support: https://www.zen-cart.com/threads/207572

## Installation

1. Back up your store files and database.
2. Unzip the download. It contains one folder: `ZenxChecks/v1.2.8/`.
3. Copy that folder so the store contains:
   `zc_plugins/ZenxChecks/v1.2.8/manifest.php`
   (Do not copy a repository root as the plugin folder, and do not
   rename `ZenxChecks`.)
4. In Zen Cart admin go to **Modules > Plugin Manager**, find **zenX Zen Books**,
   and click **Install**.
5. Go to **Tools > zenX Zen Books**, open **Settings**, and set the bank account,
   opening balance/date, next check number, time zone, allowed profiles, and
   payroll tax settings before entering real money.

Requirements: Zen Cart 2.0.0 through 2.2.3, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). FPDF 1.81 by Olivier Plathey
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

Back up first, replace the old `zc_plugins/ZenxChecks/vX.Y.Z/` folder with the new package
contents (or use Plugin Manager upgrade when a newer version folder is
provided), then run Plugin Manager upgrade/install as prompted. Schema changes
run only during install/upgrade, not on every page load. Financial data is
preserved.

## Uninstall

In **Modules > Plugin Manager**, uninstall **zenX Zen Books**. That removes the
Tools menu entry, admin-profile page registration, and zenX Zen Books configuration
keys/group. By design it **keeps financial records** so an accidental uninstall
does not destroy books: the 19 `zenx_checks_*` tables (with your DB prefix, if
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
 PREFIX_zenx_checks_vendors, PREFIX_zenx_checks_bank_accounts,
 PREFIX_zenx_checks_labor_jobs;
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
1. Vendors: add each payee once and set Type — Vendor (materials/supplies) or Contractor (services for your business) (paid via Bills/Pay Bills, 1099-tracked, never W-2 payroll). Remit name/address, your account # with them, terms, 1099 flag. The Payroll tab also has Vendors and Contractors fields to pick/quick-add and see open + paid-this-year. To clean up the list, use **Archive** (or **Delete**) on the Vendors tab: a vendor/contractor with bill/payment history is deactivated, never deleted — hidden from every pick list and Melio sync, history/reports/1099 and Melio payee mapping kept, reactivatable under "Archived vendors" — and one with no history is deleted. Archiving is blocked while open bills or live Melio payments remain; pay/void or finish/cancel those first. The same Archive/Reactivate is in the Melio Vendors tab.
2. Bills: enter invoice #, amount, dates; attach the bill PDF/photo/email (.eml/.msg) if you have it.
   Same vendor + invoice # twice is blocked. Credit memo = negative amount.
3. Pay Bills: tick "Pay in full" next to each bill to pay (or type the amount
   per bill; blank = skip, less = partial), pick account, starting check
   number, date, and check style. Preview check first if you want to see it —
   watermarked PDF in a new tab, no check number used, nothing recorded.
   Then Record & Print, open the PDF, load stock, print at 100% / Actual size.
   Already paid another way? Pick the Method instead of Check (print):
   **Credit card (vendor portal — already paid online)** for a bill paid by
   card on the vendor's own portal (type the portal confirmation # if you
   have it), or ACH / PayPal / Cash / Other. Recording then just marks the
   bill paid — nothing prints and no check number is used. For portal
   credit-card payments, first add a Credit card account (Settings > Add
   account, Type: Credit card) and record against it, so the bank register
   is only hit when you pay the card bill; a debit-card portal payment
   comes out of the bank, so record that against the bank account.
4. Register: every check/deposit/fee with running balance. Void needs a reason
   and reopens the bills; "Reprint PDF (same #)" is for a printer jam / lost
   PDF with the stock still good, "Void & reissue (new #)" burns the ruined
   number and issues the next one.
   Confirm suggested deposits only after adjusting to the real bank deposit.
   If a suggested day is already recorded another way, use **Already
   handled** (or **Start fresh** to clear the whole list) — nothing posts
   and that day does not come back.
5. Reconcile: upload the bank CSV/OFX/QFX statement (PDF stored only;
   Windows-1252 statement files — OFX/QFX declaring `CHARSET:1252`, some bank
   CSVs — import with accented letters intact), review the match suggestions
   (confirm/reject/add/ignore — nothing auto-clears), tick the cleared items,
   and the difference must be $0.00 to finalize. Save/resume anytime;
   reopening a finalized month needs a reason and is audited.
   CSV dates are read month-first (12/01/2026 is December 1; two-digit years
   read as 20xx), and only complete dates are accepted. A day-first,
   impossible or incomplete date (31/12/2026, 02/30/2026, 12/31 with no
   year, Dec 2026 with no day) stops the import with an unreadable-date
   message instead of being saved as a different date, so convert a
   day-first bank file to month-first (or YYYY-MM-DD) first. The
   column-mapping form says the same. Decimal-comma amounts (-5,00) and
   semicolon-separated CSVs (including two-column Date;Amount files, and
   files with a title or blank line above the data) import as-is. An
   OFX/QFX transaction that cannot be read stops that import with a
   message too — nothing is left out in silence.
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

**Admin-profile access, plainly:** giving a Zen Cart admin profile access to
the zenX Zen Books page does **not** by itself give that profile the money
views. Only the profile ids listed in **Settings > Allowed admin profile ids**
(Superuser, profile 1, is always allowed) may open the **Dashboard** (bank
balances and store profit), the **Register**, or **download bill attachments**
— and likewise Pay Bills, reconciliation, reports, payroll, settings and the
audit log. An admin whose profile has page access but is not on that list can
only **view and enter bills and vendors** (including attaching a file to a new
bill); they land on Bills, see no Dashboard/Register tabs, see no attachment
filenames or download links, and a direct Dashboard, Register or attachment
URL is refused. Add a profile id to the allowed list only for people who
should see bank balances and profit.

## Tax reserve

The Dashboard Tax reserve card shows sales tax collected this week (Monday–Sunday),
last week, and this month, minus tax transfers/payments recorded this month.
Transfer the amount shown at week's end so it is not spent, then record it on the
Register as Tax transfer (set aside) or Tax payment (paid). Recording it lowers
the amount to transfer. One distinction: if the money only moves into your own
savings account, the tax is still owed — record that move with Register >
**Transfer between accounts** (out of one account, into the other), not as a
Tax transfer. Tax transfer / Tax payment are for money that has left the
business for the tax authority; in the QuickBooks export they book to Sales
Tax Payable.

## Accounting-system export

Reports > Export for your accountant: pick format, bank account, and date
range. QuickBooks Desktop IIF carries checks + deposits as balanced
double-entry (File > Utilities > Import > IIF Files), plus bills when the
**Include bills** box is ticked. Without that tick, paid bills do not show as
expenses in the IIF or generic CSV (the payment is there, the bill behind it
is not); with only one account the box is ticked for you. Bills are not tied
to one account, so tick that box for only **one** account's file when you
export several accounts — ticking it on every file books each bill once per
file. Bills book to
Accounts Payable / Uncategorized Expense (or the bill category), bill
payments clear Accounts Payable, deposits to Uncategorized Income, payroll
to Payroll Expenses — re-code Uncategorized after import. A transfer between
your own accounts appears in the **source** account's IIF file (the account
the money left), booked against the other account; it is not income or
expense and is not repeated in the other account's IIF file. A credit card
account exports as a credit card account (`CCARD` in IIF, the credit-card
statement form in OFX/QFX). Accounts that share a name (for example a Chase
bank account and a Chase credit card) export under distinct names with the
type added — `Chase (Bank)` and `Chase (Credit card)`, plus the account
number if the name and type both match — the same name in every file, so a
transfer between them shows on both sides instead of cancelling itself out.
Note: adding a second account with the same name changes the first account's
exported name too (plain `Chase` becomes `Chase (Bank)`) — if QuickBooks
already has the plain name from an earlier import, rename that account in
QuickBooks first, or give the two accounts different names in Zen Books, so
QuickBooks does not create a second account. Exported account names are
capped at 31 characters, QuickBooks' account-name limit. If you imported a
longer account name in full from an older version (for example
`First National Bank Business Checking`, now exported as
`First National Bank Business Ch`), rename that account in QuickBooks to
the shortened name before importing again, or QuickBooks may create a
second account. The `(Bank)` / `(Credit card)` ending is kept when it
fits, but with several long names that start alike the ending itself may
be shortened (for example `AAAAAAAAAAAAAAAAA (Credit ca #2`) — the names
stay different, which is what keeps the accounts apart. Vendor names in
the IIF use the 41 characters QuickBooks allows for vendor names, and bill
categories (which are accounts in QuickBooks) use 31. A vendor or category
name that has to be shortened gets a short code made from its full name
(for example `Commercial Flooring Distributors #d3fe5e`), the same code in
every export, so two similar long names never land on the same name in
QuickBooks and one vendor's bills cannot end up with another vendor. The
same code is added when a bill category has the same name as a bank account
or a fixed account (a category called `Chase` beside a bank account called
`Chase` exports as `Chase #cd8e79`-style, with its own code), so the
category can never take the bank account's name in QuickBooks. If you
already imported that category under the plain name from an older version,
QuickBooks will create a second account for the coded name — rename or
merge the old one in QuickBooks after importing, or rename the category in
Zen Books so it no longer matches the bank account.
QuickBooks Online CSV (Date, Description,
Amount), Xero CSV, Sage CSV, and OFX/QFX carry bank transactions only, each
account's file showing that account's own side of a transfer; bills ride in
the generic CSV only when **Include bills** is ticked (same tick-once rule).
Re-importing the same file duplicates transactions, so back up the
accounting file first, and rename/merge accounts after import if names
differ.

---

## Data retained / purge (complete removal)

Retained on uninstall, on purpose, so an accidental uninstall cannot
destroy the books: the 19 `zenx_checks_*` tables (with your `DB_PREFIX`,
if any) — `zenx_checks_bank_accounts`, `zenx_checks_vendors`,
`zenx_checks_bills`, `zenx_checks_bill_lines`, `zenx_checks_bill_files`,
`zenx_checks_payments`, `zenx_checks_payment_allocations`,
`zenx_checks_register_entries`, `zenx_checks_reconciliations`,
`zenx_checks_statement_files`, `zenx_checks_statement_lines`,
`zenx_checks_audit`, `zenx_checks_settings`, `zenx_checks_employees`,
`zenx_checks_employee_recurring`, `zenx_checks_pay_runs`,
`zenx_checks_pay_run_items`, `zenx_checks_pay_run_lines`,
`zenx_checks_labor_jobs` — and the private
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
 PREFIX_zenx_checks_vendors, PREFIX_zenx_checks_bank_accounts,
 PREFIX_zenx_checks_labor_jobs;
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

This plugin was renamed from `JnsChecks` to `ZenxChecks` in v1.0.3: folder, classes, constants, functions, admin page key, CSS/JS/session and language names now use the zenX name. Install v1.2.0 from the Plugin Manager (install or upgrade); the installer migrates the legacy plugin registration, version history, admin page/profile access and any stored set_function references. After verifying, delete the old `JnsChecks` folder. Configuration keys (`JNS_CHECKS_*`) are kept under their original names so existing settings, allowed profiles and signature choices carry over unchanged through the rename; renaming the keys would orphan those values. The `zenx_checks_*` tables and all financial data are preserved untouched. Existing private files stay in `private/jns_checks` (dual-read); new installs use `private/zenx_checks`. Legacy admin page key `toolsJnsChecks` is migrated to `toolsZenxChecks`.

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

## Admin layout (v1.0.18)

Each tab opens with its heading, a short help line and count/access chips. The tab bar and the Search / Expand all / Collapse all toolbar stick while you scroll; search filters the cards, table rows and setting rows on the page you are on. Cards and Settings sections collapse. Settings shows labels and help on the left with fields on the right. Changing a settings or money form shows a sticky save bar with an Unsaved changes warning, and leaving the page with unsaved changes asks first. Status words show as badges, and the page is readable in admin light and dark mode. Layout only — handlers, fields, settings and all check/payroll/accounting behavior and data are unchanged.


## Check Generator connection (v1.0.19)

zenX Check Generator is a **standalone plugin**. When it is installed and
enabled, Zen Books shows a **Check Generator** tab (with the
awaiting-check count) and a dashboard card linking to it. When it is
not installed, Zen Books is unchanged.

## v1.1.0 (2026-12-23)

Fixes from the Plugins Library review of v1.0.18: admin messages escape
names (a stored vendor name can no longer run as HTML in another admin's
browser); the labor jobs table now takes the store's DB prefix like every
other table (on a prefixed store that ran v1.0.8-v1.0.20, an unprefixed
`zenx_checks_labor_jobs` table may also exist - it is not used by v1.1.0
and can be dropped after backup); complete-removal steps list all 19
tables; the Labor Check tab appears when `labor_check_enabled=1` (money
access required); `&`, quotes and accented letters in remit names,
addresses, invoice/account numbers and memos save and print as
themselves on checks, stubs, pay stubs and work orders; the Pay Bills
tab Unsaved-changes warning works; form fields sent as arrays are ignored
instead of logging PHP errors. Numbered v1.1.0 so Zen Cart 2.2.0-2.2.2
stores see the update notice. Repository:
https://github.com/jimmieJNS/zenx-zen-books

## v1.1.2 (2026-12-23)

Work orders cover all configured labor, not just one model prefix.
Settings gain **Work-order labor model prefixes** (comma list, e.g.
`INST,CAB-` so cabinet labor prints too), **Work-order labor models
(exact)** for labor models with no shared prefix, and **Installer rate
overrides** (`MODEL=rate` pairs; that rate is the installer unit price
and wins over the markup math, `0` marks a no-pay service line).
Defaults keep the previous INST-only behavior. The order-page Work
Order button (where a store has wired one) and the recent labor orders
list follow the same settings.

## Compatibility and changelog

- **v1.2.6 (2026-12-29):** a CSV statement imported with the wrong columns can now be corrected: its page offers 'Wrong columns? Choose them again' until a line is confirmed; clearer message for a deleted or PDF statement; the audit log keeps a payee's old name; store markup of 1,000% or more shows correctly. No database changes.
- **v1.2.5 (2026-12-28):** **Upgrading: please read first.** Since v1.2.4, staff whose admin profile is not on Settings > Allowed admin profile ids can only view and enter bills and vendors — they no longer see the Dashboard, Register or bill attachments, so add the profile ids of anyone who should keep those views. Also look at Allowed admin profile ids and Excluded order status ids once after upgrading: earlier versions joined numbers typed with a space instead of a comma (2 3 was saved as 23), so check both fields hold the ids you meant, separated by commas. Fixes from the Plugins Library reviews of v1.2.3 and v1.2.4: an installer rate override with nothing after the equals sign (INST-2=) is now refused in Settings instead of saving as a $0.00 no-pay rate, and one saved rate pair that cannot be read no longer switches off every other rate — the readable rates still apply on work orders, the Labor Check tab warns while such a pair is stored, and Settings refuses it on the next save (0 still marks a no-pay line); allowed profile ids and excluded order status ids typed with a space between numbers (2 3, 3 4,5) are refused with a message instead of being joined into a different id (23, 34), and both fields now say ids are separated by commas; entering a bill no longer ends in a database error when the due date would fall after the year 9999 (a vendor saved earlier with extreme terms days, or a bill dated at the end of 9999) — terms are capped at 3,650 days for the due-date calculation and the bill date is used when the result is past the last date the database holds; a comma CSV whose rows vary in column count with a semicolon in most descriptions imports again instead of being read as a semicolon file; choosing columns again for a statement that is already imported (an old form in a second tab or after Back) is refused and leaves its lines and confirmed matches untouched; an employee overtime threshold saved earlier as 1,000 hours is shown without a thousands separator so the form no longer refuses its own value; values from a refused Settings or recurring-item form come back only for the account or employee they were typed for; and the audit log now records the old and new pay-to (remit) name and address when a vendor is edited. No schema, settings or money-data changes.
- **v1.2.4 (2026-12-27):** Dashboard, Register and bill-attachment downloads are now gated by the allowed-profile list: an admin profile with page access but not on that list can only view and enter bills and vendors, lands on Bills, and direct Dashboard/Register/attachment URLs are refused (the same gate covers Pay Bills, reconciliation, reports, payroll, settings and the audit log). No schema, settings or money-data changes.
- **v1.2.3 (2026-12-27):** resubmission of v1.2.2 under a new version number - the Plugins Library would not accept v1.2.2 again because a rejected v1.2.2 release record already exists. No code, schema, settings or money-data changes from v1.2.2.
- **v1.2.2 (2026-12-25):** fixes from the Plugins Library review of v1.2.1 - a number whose shape is unclear is now refused with a message naming the field instead of being saved as a different number and reported as success: 8,125 typed for hours and 0,625 typed for a SUTA rate no longer save as 8125 hours and 625% (for three decimals use a point, like 8.125), a space inside a number is no longer removed (38 30 hours and a 12 50 amount are refused, in the forms and in a CSV import), and 0,625 as an amount is refused instead of saving 625.00, while readable thousands forms such as 1 234,50 and 1,250.00 read exactly as before; tax rates are capped at 100% and pay-run hours at 744 so a slip is caught by the limit too; in a CSV with separate debit and credit columns, an amount that cannot be read now stops the import with a message instead of importing as 0.00 beside a 0.00 in the other column, and a negative credit amount stops the import instead of flipping to money in; Settings now saves on stores whose time zone is an older name such as US/Eastern, EST or Etc/GMT+5, or typed in lower case, instead of refusing the time zone it filled in itself; rare incomplete CSV dates (Dec2026, Dec 2026 00:00, 2026123) are refused as unreadable instead of saving as a wrong date; custom vendor terms are capped at 3,650 days and payroll hourly rates, salaries and recurring percentages have generous caps, so extreme values are refused at the form instead of ending in a database error later; a CSV separator is chosen by which one gives the same number of columns on most lines, so semicolons or commas inside descriptions and quoted descriptions with line breaks no longer mislead it, a title line above the headings no longer breaks the column-mapping form, and a skipped title or undated row is noted on the statement instead of passing in silence; installer rate overrides are read the same way when Settings are saved and when a work order uses them (INST-1=$65 now saves and applies, INST-1=65% is refused); % of job paid over 100 is refused with a message instead of silently saving as 100; an OFX file with many unreadable transactions gives a capped message like the CSV import; and a refused employee, vendor, recurring or Settings form comes back with the typed values still in it. No schema, settings or money-data changes.
- **v1.2.1 (2026-12-25):** fixes from the Plugins Library review of v1.2.0 - a headerless CSV whose first transaction has an unreadable date and an unreadable amount (for example 31/12/2026 with -1.234,50) now stops the import with a message instead of leaving that transaction out, because a row is only treated as a header when its amount columns hold no digits; incomplete CSV dates (12/31 with no year, Dec 2026 with no day, Monday, 120126) are refused as unreadable instead of being saved in the current year, on the first of the month, or as today, while complete dates including Dec. 31, 2026, Dec 31st, 2026, 31 Dec 26 and 12/31/2026 10 AM read exactly as written; an amount typed into any form that cannot be read (for example 1.234,50) is now refused with a message naming the field and nothing is saved, instead of saving 0.00 and reporting success - this covers settings and opening balances, vendor credit limits, employee pay and W-4 amounts, recurring and one-time deductions, statement ending balances, and Pay Bills pay and discount amounts; hours, percentages and rates accept a decimal comma (38,5 hours is 38.5) and refuse text like 38:30 or abc instead of cutting the number off; an OFX/QFX transaction whose date or amount cannot be read stops the whole import with a message instead of being left out, and an unreadable OFX ending balance is reported at import; QuickBooks IIF vendor names now use the full 41 characters QuickBooks allows and bill categories the 31 characters for account names, with a short stable code added when a name has to be shortened so two similar vendors or categories stay distinct in every export and a category cannot take a bank or fixed account's name; a long bank reference number in a statement file no longer ends in a database error (the oversize check number is dropped and the transaction kept), and a typed check number that is not usable is refused with a message; amounts over 9,999,999,999 are refused instead of being saved as a different amount; semicolon-separated CSVs are detected from the first few lines (title or blank lines above the data are fine) and two-column Date;Amount files import, and the column-mapping form now notes that dates are read month-first. No schema, settings or money-data changes.
- **v1.2.0 (2026-12-24):** bank statement import fixes from the Plugins Library review of v1.1.10 - a Windows-1252 CSV with accented letters in the date column (for example a Solde précédent closing row, or the description column picked as the date by mistake) now stops with the plugin's own unreadable-date message instead of a database error; Add entry & confirm no longer stops with a database error when a statement description is longer than 200 characters, and every text field is now limited to its column length in the form and cut to fit before saving (a long vendor postcode included); a CSV with no header row no longer loses a transaction - Excel's UTF-8 byte order mark is skipped, and a first row with an amount but a Pending or unreadable date stops the import with a message instead of being treated as a header; CSV dates are no longer saved as the wrong date - two-digit years read as 20xx, and day-first or impossible dates (31/12/2026, 02/30/2026) are refused with an unreadable-date message instead of rolling over into another month or year; amounts with a decimal comma read correctly (-5,00 is -5.00, in CSV and OFX including the ending balance, and in amounts typed into the forms), while European thousands-and-comma amounts (1.234,50) are refused as unreadable instead of being saved wrong; semicolon-separated European CSVs import too; one bad character in a UTF-8 OFX file no longer garbles accented letters elsewhere in the file, and &amp; codes in OFX names and memos are stored as &; a refused register entry returns with its values still in the form; exported account names are capped at 31 characters with the (Bank)/(Credit card) suffix kept, and the instructions explain renaming in QuickBooks when a second same-name account changes the first account's exported name. No schema, settings or money-data changes.
- **v1.1.10 (2026-12-24):** fixes from the Plugins Library review of v1.1.9 - a negative register adjustment now lowers the balance by that amount instead of raising it (an adjustment keeps the sign you type), and a negative deposit is refused with a message instead of being flipped to a positive entry; bank statement files in the Windows-1252 character set (OFX/QFX files declaring CHARSET:1252, and some bank CSVs) import accented letters correctly instead of stopping with a database error or turning them into question marks; accounts that share a name (for example a Chase bank account and a Chase credit card) export to QuickBooks IIF and the generic CSV under distinct names - Chase (Bank) and Chase (Credit card), with the account number added when the name and type both match - so a transfer between them no longer cancels itself out, and the bank balance and the card payment both show; Include bills is ticked for you when you have only one account, and the export page now says paid bills do not show as expenses without that tick; on Pay Bills, changing the method away from Credit card (vendor portal) puts back the account you had picked before it; apostrophes export to OFX/QFX as apostrophes (O'Brien, not O&#039;Brien); the instructions clarify that moving tax money into your own savings account is a transfer between accounts, not a tax transfer. No schema, settings or money-data changes.
- **v1.1.9 (2026-12-24):** accounting-export fixes from the Plugins Library review of v1.1.7: a transfer between your own accounts books in the QuickBooks IIF against the other account (never Uncategorized expense/income) and appears only in the source account's IIF file; bills ride in an IIF/generic CSV file only when the new **Include bills** box is ticked (tick it for one account's file only, so exporting several accounts cannot book every bill once per file); PayPal and portal-card payments export under their real names (PayPal / Portal card) in every format; a credit card account exports as `CCARD` in IIF and uses the credit-card statement form in OFX/QFX; a long confirmation number with accented letters no longer stops the payment with a database error; Pay Bills switching back to Check re-picks a bank account; void wording matches the payment type; Melio/Check Generator tab order fixed; the 1099 report notes card payments are generally reported by the processor on Form 1099-K. No schema, settings or money-data changes.
- **v1.1.8 (2026-12-23):** follow-up to the v1.1.7 Library review: Check Generator detection prefers the renamed plugin and only links to a page that exists; direct-access guards on the menu-label observer and PDF text class; request values printed through `htmlspecialchars()` directly; changelog order corrected. No schema, settings or money-data changes.
- **v1.1.7 (2026-12-23):** Plugins Library review fixes for v1.1.3: vendor archive/delete works without the Melio plugin; page works on DB_PREFIX stores; accented letters print in check memos and work order lines; Tools menu entry shows on Zen Cart 2.0.x in non-English admin languages; supported versions now list 2.0.2, 2.1.1 and 2.2.0.
- **v1.1.6 (2026-12-23):** Pay Bills method selector fixed: **How are you paying? (Method)** is now the first, boxed, clearly labeled control, and its label stays with the dropdown when the row wraps (before, the Method label stranded at the end of the line and the dropdown wrapped unlabeled). Account, date and check fields are labeled groups too. Layout only.
- **v1.1.5 (2026-12-23):** Pay Bills gains an explicit **Credit card (vendor portal — already paid online)** method: pick it, tick the bill, optionally type the portal confirmation #, and Record — nothing prints, no check number is used, and the confirmation page says Payment recorded instead of offering a check PDF. New **Credit card** account type (Settings > Add account) so portal card payments sit on the card account until the card bill is paid from the bank; choosing the portal method auto-picks a credit-card account when one exists. Payment methods are now validated server-side.
- **v1.1.4 (2026-12-23):** connected tab renamed Check Composer -> Check Generator (detects zenX Check Generator, still detects the pre-rename plugin and links to its page).


## v1.2.7 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.

## v1.2.8 (2026-12-31)

- Bills list filter tabs: **Open** (default — open and partially paid, soonest due first), **Paid**, **Archived** and **All**, each with its count, 25 bills per page with page links. Paid bills gain an **Archive** button (and **Archive all paid** on the Paid tab) to clear them off the working list; Archived bills can be **Unarchived**. Archiving is display only: status, amounts and payments do not change, nothing is deleted, and reports/exports still include archived bills. Only a paid bill can be archived, and if a payment on an archived bill is voided the bill reopens and unarchives itself. Adds two columns to the bills table (`archived`, `archived_at`) via the Plugin Manager upgrade; no bill data is changed by upgrading.
