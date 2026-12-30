<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_CHECKS')) define('FILENAME_ZENX_CHECKS', 'zenx_checks');
// Legacy alias for cross-plugin/template references (dual-read).
if (!defined('FILENAME_JNS_CHECKS')) define('FILENAME_JNS_CHECKS', 'zenx_checks');
// Preserved configuration keys keep their legacy names; zenX-named aliases dual-read them.
foreach (['ALLOWED_PROFILES','DEFAULT_ACCOUNT_ID','SIGNATURE_ENABLED','SIGNATURE_FILE','STATEMENT_RETENTION_MONTHS'] as $zenxChecksKey) { if (!defined('ZENX_CHECKS_' . $zenxChecksKey) && defined('JNS_CHECKS_' . $zenxChecksKey)) define('ZENX_CHECKS_' . $zenxChecksKey, constant('JNS_CHECKS_' . $zenxChecksKey)); }
