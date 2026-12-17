<?php
/**
 * @license GNU General Public License v2.0 (GPL-2.0) — see LICENSE
 */
return [
    'pluginVersion' => 'v1.0.1',
    'pluginName' => 'Zen Books',
    'pluginDescription' => 'Vendor and contractor (1099) bills with due-date tracker, check printing (voucher top/middle/bottom, 3-per-page, standard, wallet; pre-printed MICR) with watermarked preview, reprint and void-and-reissue, bank register with suggested deposits, reconciliation with CSV/OFX-QFX statement upload and match review, reports and accounting exports (CSV, QuickBooks IIF/CSV, Xero, Sage, OFX/QFX), W-2 payroll with pay stubs, bank + store-profit dashboard with sales-tax reserve, full audit log. Admin only. Money in integer cents, check numbers never reused. Bundled FPDF included. Optional Time Clock and products_cost are detected, not required. No dependency on any recurring-bills plugin.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v2.2.0', 'v2.2.1', 'v2.2.2'],
    'changelog' => 'v1.0.1 2026-12-16: DB_PREFIX rewrite no longer alters saved text; impossible dates rejected (checkdate); damaged signature image rejected on upload and check PDFs degrade gracefully; zip layout JnsChecks/v1.0.1; FPDF provenance documented; private-folder realpath check; .htaccess IfModule guards; old signature deleted on replace; Void & reissue only on check payments. v1.0.0 2026-12-12: bills/checks/register, reconciliation/statements/reports, payroll, check styles, profit dashboard. 2026-12-13/14 (still v1.0.0): pay-in-full tick on Pay Bills, watermarked check/payroll preview, reprint (same #) vs void-and-reissue (new #), vendor/contractor payee types with 1099 tracking and Payroll-tab vendor/contractor fields, suggested deposits, sales-tax reserve card, due-date tracker, accounting-system exports. Resubmission fix 2026-12-14 (still v1.0.1, never published): bundled FPDF+license, optional products_cost/Time Clock guards, DB_PREFIX support, generic timezone/status/service-prefix settings, superuser lockout fix, brackets JSON fix, private-folder safety, PHP 8.4/8.5 CSV fixes, install/uninstall documentation.',
    'github_repo' => 'https://github.com/jimmieJNS/zenx-zen-books',
    'pluginGroups' => [],
];
