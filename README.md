# Zen Books (zenX)
Vendor bills, check printing, bank register, reconciliation, reports and
W-2 payroll for Zen Cart 2.2.x admin. Phases 1-3 in the v1.0.0 folder:
- Phase 1: vendors, bills (PDF/photo/email (.eml/.msg) attachments outside web root), pay-bills
  runs (one check per vendor, amount in words, invoice stubs),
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
  tax), Time Clock hours import with open-punch flags, configurable
  percentage-method federal withholding ESTIMATE (verify with your accountant /
  IRS Pub 15-T), SS/Medicare/FUTA/SUTA liability summary, payroll checks with
  pay stubs in the same register/numbering, YTD, W-2 data CSV.
- Check styles: voucher top (default) / middle / bottom, 3-per-page,
  standard top, wallet; selectable in Settings and at print time, per-style
  alignment offsets + alignment test PDF per style.
- Dashboard: bank available balance and store profit (month/last month/YTD)
  side by side, components shown; installation labor profit is kept separate
  and never combined into store profit.
Allow-listed admin profiles, append-only audit log. Money is integer cents.
Checks assume pre-printed MICR stock; no bank account/routing numbers stored.
Uninstall keeps all financial data.

## License

Licensed under the **GNU General Public License v2.0** (the same licence Zen Cart itself uses) — see [LICENSE](LICENSE).
