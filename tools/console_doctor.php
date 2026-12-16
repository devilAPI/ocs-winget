<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 tools/console_doctor.php - CLI self-check for install.sh --doctor

 Read-only checks. Nothing is modified. Exit code 0 = no FAIL,
 1 = at least one FAIL, 2 = usage error.

 Checks:
   * console registration       (extensions row, winget_* tables)
   * files                      (console dir, Map.pm, plugin conf, cron entry)
   * blank console risk         (OCS core + PHP 8 + profile restriction GUI=YES
                                 with a login that has no row in `tags`)
   * data freshness             (winget_status rows present, not stale)

 Bootstrap mirrors ocsreports/crontab/cron_purge_history.php.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

if (PHP_SAPI !== 'cli') {
    die('CLI only.');
}

require_once(__DIR__ . '/../../../var.php');
require_once(CONF_MYSQL);
require_once(ETC_DIR . '/require/function_commun.php');
require_once(ETC_DIR . '/require/config/include.php');
require_once(ETC_DIR . '/require/config/Profile.php');

$_SESSION['OCS']['readServer'] = dbconnect(SERVER_READ, COMPTE_BASE, PSWD_BASE, DB_NAME,
    SSL_KEY, SSL_CERT, CA_CERT, SERVER_PORT);

$fails = 0;
$warns = 0;

function doc_ok($msg)
{
    echo "  [ OK ]   $msg\n";
}

function doc_warn($msg, $fix = '')
{
    global $warns;
    $warns++;
    echo "  [ WARN ] $msg\n";
    if ($fix !== '') {
        echo "           fix: $fix\n";
    }
}

function doc_fail($msg, $fix = '')
{
    global $fails;
    $fails++;
    echo "  [ FAIL ] $msg\n";
    if ($fix !== '') {
        echo "           fix: $fix\n";
    }
}

function doc_query($sql, $args = array())
{
    $res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer'], $args);
    if (!$res) {
        return null;
    }
    $row = mysqli_fetch_row($res);
    return $row ? $row[0] : null;
}

echo "winget_manager doctor\n";
echo "=====================\n\n";

/* ---------------------------------------------------------------- PHP ---- */
$phpOk = version_compare(PHP_VERSION, '7.4', '>=');
echo "PHP : " . PHP_VERSION . "\n";
if (!$phpOk) {
    doc_fail("PHP " . PHP_VERSION . " is too old, 7.4+ required.");
} else {
    doc_ok("PHP version supported");
}

/* ------------------------------------------------------------ console ---- */
echo "\nconsole registration\n";
$version = doc_query("SELECT version FROM extensions WHERE id = '%s'", array('winget_manager'));
if ($version === null) {
    doc_warn("winget_manager is not registered in the extensions table "
        . "(normal after --revert; the console menu entry will be missing)");
} else {
    doc_ok("registered in the extensions table (version $version)");
}

$tables = array('winget_packages', 'winget_updates', 'winget_jobs',
    'winget_pkg_settings', 'winget_schedules', 'winget_catalog');
foreach ($tables as $t) {
    $c = doc_query("SELECT COUNT(*) FROM `$t`");
    if ($c === null) {
        if ($version === null) {
            continue; // after a revert the tables are gone on purpose
        }
        doc_fail("table $t is missing",
            "re-run the installer, or Extensions -> winget_manager -> Install");
    } else {
        doc_ok("table $t present ($c rows)");
    }
}

/* -------------------------------------------------------------- files ---- */
echo "\nfiles\n";
$extDir = EXT_DL_DIR . 'winget_manager';
if (is_dir($extDir)) {
    doc_ok("console files in $extDir");
} else {
    doc_warn("console files not installed ($extDir missing)");
}
if (is_dir($extDir)) {
    foreach (array('ms_winget_manager/ms_winget_manager.php', 'hook.xml', 'infos.json') as $f) {
        if (!is_file($extDir . '/' . $f)) {
            doc_fail("missing file $extDir/$f", "re-run install.sh");
        }
    }
}

$mappm = '/etc/ocsinventory-server/perl/Apache/Ocsinventory/Plugins/Winget_manager/Map.pm';
$conf  = '/etc/ocsinventory-server/plugins/winget_manager.conf';
if (is_file($mappm)) {
    doc_ok("communication server Map.pm installed");
} else {
    doc_warn("$mappm missing - the agent inventory will not be ingested");
}
if (is_file($conf)) {
    doc_ok("communication server conf installed");
} else {
    doc_warn("$conf missing - PerlSetVar for the plugin are not set");
}
if (is_file('/etc/cron.d/winget_manager')) {
    doc_ok("cron entry /etc/cron.d/winget_manager installed");
} else {
    doc_warn("cron entry missing - schedules will not run");
}

/* ----------------------------------------- blank console risk (NOTAG) ---- */
/*
 * OCS up to 2.12 has an unconditional array_search() in
 * require/html_header.php:
 *
 *   if (isset($_SESSION['OCS']["mesmachines"]) && $_SESSION['OCS']["mesmachines"] == "NOTAG"
 *       && !(array_search('ms_debug', $_SESSION['OCS']['TRUE_PAGES']['ms_debug']) ...
 *
 * On PHP 8 that throws "TypeError: array_search(): Argument #2 must be of
 * type array, null given" as soon as the session is marked NOTAG, and the
 * page is truncated / blank. identity.php marks a session NOTAG when the
 * user's profile restricts computers (restriction key "GUI" = YES) and the
 * login has no row in the `tags` table.
 *
 * The plugin cannot change core, so we warn the admin with the exact fix.
 */
echo "\nblank console risk (profile restrictions)\n";
$risky = array();
if (is_dir(PROFILES_DIR)) {
    foreach (glob(PROFILES_DIR . '*.xml') as $file) {
        $xml = @simplexml_load_file($file);
        if ($xml === false) {
            continue;
        }
        $gui = (string)$xml->xpath('//restrictions/restriction[@key="GUI"]')[0] ?? '';
        if (strtoupper($gui) !== 'YES') {
            continue;
        }
        $profile = basename($file, '.xml');
        $res = mysql2_query_secure(
            "SELECT id, new_accesslvl FROM operators WHERE new_accesslvl = '%s'",
            $_SESSION['OCS']['readServer'], array($profile));
        if (!$res) {
            continue;
        }
        while ($row = mysqli_fetch_assoc($res)) {
            $tags = doc_query("SELECT COUNT(*) FROM tags WHERE login = '%s'",
                array($row['id']));
            if ($tags !== null && (int)$tags === 0) {
                $risky[] = array($row['id'], $profile);
            }
        }
    }
}
if (empty($risky)) {
    doc_ok("no login is in the 'restricted but no tag' state");
} else {
    foreach ($risky as $r) {
        doc_fail("login '{$r[0]}' uses profile '{$r[1]}' with restriction GUI=YES "
            . "and has no row in the tags table - logging in will give a blank page on PHP 8",
            "either un-tick 'On computers' for profile '{$r[1]}' "
            . "(or set <restriction key=\"GUI\">NO</restriction> in "
            . PROFILES_DIR . "{$r[1]}.xml), "
            . "or give the login a tag: INSERT INTO tags (login, tag) VALUES ('{$r[0]}','YOUR-TAG');");
    }
}

/* ------------------------------------------------------- data pipeline ---- */
echo "\ninventory data\n";
$seen = doc_query("SELECT COUNT(*) FROM winget_status");
if ($seen !== null) {
    if ((int)$seen === 0) {
        doc_warn("no machine has reported winget data yet "
            . "(create + affect the collector package in Settings)");
    } else {
        doc_ok("$seen machine(s) reported winget data");
    }
    $stale = doc_query("SELECT COUNT(*) FROM winget_status WHERE LAST_SEEN IS NULL "
        . "OR LAST_SEEN < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    if ($stale !== null && (int)$stale > 0) {
        doc_warn("$stale machine(s) have winget data older than 30 days");
    }
}

echo "\n";
if ($fails > 0) {
    echo "RESULT: $fails problem(s), $warns warning(s)\n";
    exit(1);
}
echo "RESULT: no problems, $warns warning(s)\n";
exit(0);
