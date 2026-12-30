<?php
if (!defined('IS_ADMIN_FLAG')) { die('Illegal Access'); }
/**
 * zenX Zen Books admin observer.
 *
 * Menu-label fallback (F15): the BOX_TOOLS_ZENX_CHECKS label is defined
 * in this plugin's English extra_definitions file. Zen Cart 2.0.x loads
 * a plugin's extra_definitions for the admin's current language only,
 * with no fallback to English, and the admin menu omits any page whose
 * label is not defined - so on 2.0.x an admin working in another
 * language had no Zen Books menu entry. Language files load before
 * observers, so by the time this constructor runs a store translation
 * (if any) is already defined and wins; only when nothing defined the
 * label do we supply the English default. Zen Cart 2.1.0+ falls back
 * to English itself, making this a no-op there.
 *
 * @license GNU General Public License v2.0
 */
class zcObserverZenxChecks extends base
{
    public function __construct()
    {
        if (!defined('BOX_TOOLS_ZENX_CHECKS')) {
            define('BOX_TOOLS_ZENX_CHECKS', 'zenX Zen Books');
        }
        if (!defined('BOX_TOOLS_JNS_CHECKS')) {
            define('BOX_TOOLS_JNS_CHECKS', 'zenX Zen Books');
        }
    }
}
