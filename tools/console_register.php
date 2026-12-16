<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 tools/console_register.php - CLI helper for install.sh

 Performs the exact same console-side registration as the web console's
 "Extensions" tab (ExtensionManager::installExtension / deleteExtension):
   install : inserts the `extensions` row + creates the winget_* tables
   remove  : deletes the `extensions` row + drops every winget_* table

 Bootstrap mirrors ocsreports/crontab/cron_purge_history.php.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

if (PHP_SAPI !== 'cli') {
    die('CLI only.');
}
if ($argc < 2 || !in_array($argv[1], array('install', 'remove'), true)) {
    fwrite(STDERR, "Usage: php console_register.php install|remove\n");
    exit(2);
}
$action = $argv[1];

// OCS framework bootstrap. This file lives at
// ocsreports/extensions/winget_manager/tools/ -> THREE levels up to the
// ocsreports root (var.php, dbconfig.inc.php).
require_once(__DIR__ . '/../../../var.php');
require_once(CONF_MYSQL);
require_once(ETC_DIR . '/require/function_commun.php');
require_once(ETC_DIR . '/require/config/include.php');
require_once(ETC_DIR . '/require/fichierConf.class.php');
require_once(ETC_DIR . '/require/extensions/include.php');

require_once(EXT_DL_DIR . 'winget_manager/install.php');

$_SESSION['OCS']['writeServer'] = dbconnect(SERVER_WRITE, COMPTE_BASE, PSWD_BASE, DB_NAME, SSL_KEY, SSL_CERT, CA_CERT, SERVER_PORT);
$_SESSION['OCS']['readServer']  = dbconnect(SERVER_READ, COMPTE_BASE, PSWD_BASE, DB_NAME, SSL_KEY, SSL_CERT, CA_CERT, SERVER_PORT);

// infos.json (same fields the ExtensionManager reads)
$infosFile = EXT_DL_DIR . 'winget_manager/infos.json';
if (!is_readable($infosFile)) {
    fwrite(STDERR, "infos.json not found at $infosFile\n");
    exit(1);
}
$infos = json_decode(file_get_contents($infosFile), true);
if (!is_array($infos)) {
    fwrite(STDERR, "infos.json is not valid JSON\n");
    exit(1);
}

// Is the extension already registered?
$registered = false;
$res = mysql2_query_secure("SELECT id FROM extensions WHERE id = '%s'",
    $_SESSION['OCS']['readServer'], array('winget_manager'));
if ($res && mysqli_fetch_row($res)) {
    $registered = true;
}

function winget_check_db($step) {
    if (mysqli_errno($_SESSION['OCS']['writeServer']) || mysqli_errno($_SESSION['OCS']['readServer'])) {
        fwrite(STDERR, "winget_manager: DB error during $step: "
            . mysqli_error($_SESSION['OCS']['writeServer']) . "\n");
        exit(1);
    }
}

if ($action === 'install') {
    if ($registered) {
        // Keep the extensions row in sync with infos.json (e.g. author/version
        // changes after an update-mode re-install)
        mysql2_query_secure(
            "UPDATE `extensions` SET `name` = '%s', `description` = '%s',
             `version` = '%s', `licence` = '%s', `author` = '%s', `contributor` = '%s'
             WHERE `id` = '%s'",
            $_SESSION['OCS']['writeServer'],
            array(
                $infos['displayName'],
                $infos['description']['en'],
                $infos['version'],
                $infos['licence'],
                $infos['author'][0],
                isset($infos['contributor'][0]) ? $infos['contributor'][0] : $infos['author'][0],
                'winget_manager',
            ));
        winget_check_db('metadata refresh');
        echo "winget_manager: extension row already present - metadata refreshed, tables recreated (idempotent).\n";
    } else {
        // Same column order as ExtensionManager::insertQuery, but with the
        // version properly quoted (the web UI leaves it unquoted, which
        // truncates versions like 1.0.0 to 1.0 on non-strict MySQL/MariaDB).
        mysql2_query_secure(
            "INSERT INTO `extensions`(`id`, `name`, `description`, `version`, `licence`, `author`, `contributor`)
             VALUES ('%s','%s','%s','%s','%s','%s','%s')",
            $_SESSION['OCS']['writeServer'],
            array(
                'winget_manager',
                $infos['displayName'],
                $infos['description']['en'],
                $infos['version'],
                $infos['licence'],
                $infos['author'][0],
                isset($infos['contributor'][0]) ? $infos['contributor'][0] : $infos['author'][0],
            ));
        winget_check_db('extension registration');
        echo "winget_manager: extension registered in the console database.\n";
    }
    extension_install_winget_manager();
    winget_check_db('table creation');
    echo "winget_manager: tables created (idempotent).\n";
    echo "NOTE: remember to grant 'WinGet Manager' to the user profiles\n";
    echo "      (console -> Users -> Profiles -> edit profile) and to logout/login\n";
    echo "      for the menu entry to appear.\n";
} else { // remove
    if ($registered) {
        mysql2_query_secure("DELETE FROM `extensions` WHERE id = '%s'",
            $_SESSION['OCS']['writeServer'], array('winget_manager'));
        echo "winget_manager: extension registration removed.\n";
    } else {
        echo "winget_manager: extension row not found (nothing to de-register).\n";
    }
    extension_delete_winget_manager();
    winget_check_db('table drop');
    echo "winget_manager: all winget_* tables dropped.\n";
}

@session_destroy();
exit(0);
