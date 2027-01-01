<?php
/**
 * @license GNU General Public License v2.0 (GPL-2.0) — see LICENSE
 */
return [
    'pluginVersion' => 'v1.2.8',
    'pluginName' => 'zenX Zen Books',
    'pluginDescription' => 'Vendor and contractor (1099) bills with due-date tracker, check printing (voucher top/middle/bottom, 3-per-page, standard, wallet; pre-printed MICR) with watermarked preview, reprint and void-and-reissue, bank register with suggested deposits, reconciliation with CSV/OFX-QFX statement upload and match review, reports and accounting exports (CSV, QuickBooks IIF/CSV, Xero, Sage, OFX/QFX), W-2 payroll with pay stubs, bank + store-profit dashboard with sales-tax reserve, full audit log. Admin only. Money in integer cents, check numbers never reused. Bundled FPDF included. Optional Time Clock, products_cost and the standalone zenX Check Generator plugin are detected, not required; when Check Generator is installed Zen Books shows a connected Check Generator tab. No dependency on any recurring-bills plugin. Support: https://www.zen-cart.com/threads/207572',
    'pluginAuthor' => 'zenX',
    'pluginId' => 3090,
    'pluginHomePage' => 'https://www.zen-cart.com/threads/207572',
    'minZcVersion' => '2.0.0',
    'zcVersions' => ['v200', 'v201', 'v202', 'v210', 'v211', 'v220', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.2.8 2026-12-31: Bills list filter tabs Open (default) / Paid / Archived / All with counts and pagination (25 per page); paid bills can be archived (one at a time or Archive all paid) and unarchived — display only, amounts/payments/reports unchanged, voiding a payment reopens and unarchives the bill. Adds archived/archived_at columns to the bills table on upgrade; no bill data changed. v1.2.7 2026-12-30: direct-access guards on plugin PHP files (typing a plugin file URL now shows Illegal Access instead of a server error). v1.2.6 2026-12-29: a CSV statement imported with the wrong columns can now be corrected: its page offers \'Wrong columns? Choose them again\' until a line is confirmed; clearer message for a deleted or PDF statement; the audit log keeps a payee\'s old name; store markup of 1,000% or more shows correctly. No database changes.',
    'pluginGroups' => [],
];
