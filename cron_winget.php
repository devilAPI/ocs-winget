#!/usr/bin/php
<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 cron_winget.php - server-side scheduler pass.

 Evaluates due schedules (Automation tab), refreshes job results from the
 deployment feedback, refreshes the catalog cache and prunes old generated
 packages. Uses exactly the same job-engine code path as every GUI button.

 Register in cron (server local time), e.g. every 15 minutes:

   * * * * * php /usr/share/ocsinventory-reports/ocsreports/extensions/winget_manager/cron_winget.php >> /var/log/ocs_winget.log 2>&1

 GPLv2 (c) winget_manager contributors
====================================================================================
*/

// OCS framework bootstrap (same pattern as ocsreports/crontab/*.php)
require_once(__DIR__ . '/../../var.php');
require_once(CONF_MYSQL);
require_once(ETC_DIR . '/require/function_commun.php');
require_once(ETC_DIR . '/require/config/include.php');
require_once(ETC_DIR . '/require/fichierConf.class.php');

if (!defined('WINGET_MANAGER')) {
    define('WINGET_MANAGER', 1);
}
require_once(__DIR__ . '/ms_winget_manager/lib/jobengine.php');
require_once(__DIR__ . '/ms_winget_manager/lib/helpers.php');
require_once(__DIR__ . '/ms_winget_manager/lib/schedules.php');

$_SESSION['OCS']["writeServer"] = dbconnect(SERVER_WRITE, COMPTE_BASE, PSWD_BASE, DB_NAME, SSL_KEY, SSL_CERT, CA_CERT, SERVER_PORT);
$_SESSION['OCS']["readServer"] = dbconnect(SERVER_READ, COMPTE_BASE, PSWD_BASE, DB_NAME, SSL_KEY, SSL_CERT, CA_CERT, SERVER_PORT);

// CLI has no logged user and no language object: provide the minimal
// translation shims used by the plugin libs.
if (!isset($l) || !is_object($l)) {
    $l = new stdClass();
}

echo "[" . date("Y-m-d H:i:s") . "] winget_manager cron pass start\n";
$ran = winget_cron_pass();
echo "[" . date("Y-m-d H:i:s") . "] winget_manager cron pass done (" . $ran . " schedule(s) executed)\n";

@session_destroy();
?>
