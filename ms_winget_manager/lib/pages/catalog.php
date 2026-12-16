<?php
/*
====================================================================================
 winget_manager - Catalog & deploy tab
 Search the cached catalog (built from collected inventories, zero external
 dependencies), deploy a package to computers/tags with per-package
 close-before-install settings and suggestions for known offenders.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');
global $protectedGet, $protectedPost;

// Lazy catalog refresh if empty (cron does it regularly)
$cnt = (int)mysqli_fetch_row(mysql2_query_secure(
    "SELECT COUNT(*) FROM winget_catalog", $_SESSION['OCS']['readServer']))[0];
if ($cnt == 0) {
    WingetJobEngine::refreshCatalog();
}

$q = isset($protectedGet['q']) ? trim(winget_in($protectedGet['q'])) : '';
$selPkg = isset($protectedGet['pkg']) ? trim(winget_in($protectedGet['pkg'])) : '';
$allTags = winget_all_tags();

// ---------------------------------------------------------------- search box
echo '<form method="get" action="' . $_SERVER['PHP_SELF'] . '" class="form-inline" style="margin-bottom:12px;">';
echo '<input type="hidden" name="' . PAG_INDEX . '" value="ms_winget_manager">';
echo '<input type="hidden" name="tab" value="catalog">';
echo '<div class="form-group"><input type="text" class="form-control" name="q" placeholder="'
    . htmlspecialchars(winget_g(29500, 'Search by name or package id')) . '" value="' . htmlspecialchars($q) . '"></div> ';
echo '<button type="submit" class="btn btn-default">' . htmlspecialchars(winget_g(29501, 'Search')) . '</button>';
echo '</form>';

// ---------------------------------------------------------------- deploy dialog
if ($selPkg !== '') {
    $pkg = mysqli_fetch_assoc(mysql2_query_secure(
        "SELECT * FROM winget_catalog WHERE PKG_ID = '%s'",
        $_SESSION['OCS']['readServer'], array($selPkg)));
    if ($pkg) {
        $settings = WingetJobEngine::getPkgSettings($selPkg);
        $suggestions = array();
        $knownFile = dirname(__DIR__) . '/known_processes.json';
        if (file_exists($knownFile)) {
            $known = json_decode(file_get_contents($knownFile), true);
            if (is_array($known)) {
                foreach ($known as $k => $v) {
                    if ($k !== '_comment' && stripos($k, $selPkg) === 0) {
                        $suggestions[$k] = $v;
                    }
                }
                // also offer all known offenders not matching this package
                foreach ($known as $k => $v) {
                    if ($k !== '_comment' && !isset($suggestions[$k])) {
                        $suggestions[$k] = $v;
                    }
                }
            }
        }
        $defaultScope = WingetJobEngine::getSetting('default_scope', 'machine');
        $defaultNotify = (bool)WingetJobEngine::getSetting('default_notify_user', '0');

        echo '<div class="panel panel-primary">';
        echo '<div class="panel-heading"><b>' . htmlspecialchars(winget_g(29502, 'Deploy')) . ': '
            . htmlspecialchars($pkg['NAME'] . ' (' . $pkg['PKG_ID'] . ')') . '</b></div>';
        echo '<div class="panel-body">';
        echo open_form('winget_deploy');
        echo '<input type="hidden" name="action" value="deploy_install">';
        echo '<input type="hidden" name="pkg_id" value="' . htmlspecialchars($selPkg) . '">';

        // target picker: tags + machine ids
        echo '<div class="form-group"><label>' . winget_g(29408, 'Tag') . ' (' . winget_g(29503, 'multi-select') . ')</label><br>';
        echo '<select name="deploy_tags" class="form-control" multiple size="5">';
        foreach ($allTags as $tag) {
            echo '<option value="' . htmlspecialchars($tag) . '">' . htmlspecialchars($tag) . '</option>';
        }
        echo '</select></div>';
        echo '<div class="form-group"><label>' . winget_g(29504, 'Computer IDs (CSV, optional)') . '</label> ';
        echo '<input type="text" class="form-control" name="deploy_machines" placeholder="12,34,56"></div>';

        // options
        echo '<div class="form-group"><label>' . winget_g(29209, 'Scope') . '</label> ';
        echo '<select name="scope" class="form-control">';
        echo '<option value="machine"' . ($settings['scope'] == 'machine' ? ' selected' : '') . '>machine</option>';
        echo '<option value="user"' . ($settings['scope'] == 'user' ? ' selected' : '') . '>user</option>';
        echo '</select></div>';
        echo '<div class="checkbox"><label><input type="checkbox" name="notify_user" value="1"'
            . ($settings['notify_user'] ? ' checked' : '') . '> '
            . winget_g(29505, 'Notify user before install (OCS deployment notification with countdown)') . '</label></div>';

        // close-before-install editor for this package
        echo '<div class="form-group"><label>' . winget_g(29506, 'Close before install (CSV of process names)') . '</label>';
        echo '<input type="text" class="form-control" name="kill_processes" id="winget_kill_input" value="'
            . htmlspecialchars($settings['close_before_install']) . '">';
        echo '<div style="margin-top:4px;">';
        foreach (array_slice($suggestions, 0, 10, true) as $sugPkg => $procs) {
            echo '<button type="button" class="btn btn-xs btn-default" onclick="winget_add_suggestion(\''
                . htmlspecialchars($procs, ENT_QUOTES) . '\')">&quot;' . htmlspecialchars($sugPkg) . '&quot;: '
                . htmlspecialchars($procs) . '</button> ';
        }
        echo '</div></div>';
        echo '<div class="checkbox"><label><input type="checkbox" name="save_pkg_settings" value="1" checked> '
            . winget_g(29507, 'Remember these settings for this package') . '</label></div>';

        echo '<button type="submit" class="btn btn-primary">' . htmlspecialchars(winget_g(29502, 'Deploy')) . '</button> ';
        echo '<a class="btn btn-default" href="' . winget_url(array('tab' => 'catalog', 'q' => $q)) . '">'
            . htmlspecialchars(winget_g(29135, 'Cancel')) . '</a>';
        echo close_form();
        echo '</div></div>';
        echo '<script>
function winget_add_suggestion(procs) {
    var el = document.getElementById("winget_kill_input");
    if (el.value.trim() === "") { el.value = procs; }
    else if (("," + el.value + ",").indexOf("," + procs + ",") === -1) { el.value = el.value.replace(/\\s*$/, "") + "," + procs; }
}
</script>';
    }
}

// ---------------------------------------------------------------- results table
$sqlArgs = array();
$sql = "SELECT c.PKG_ID, c.NAME, c.LAST_KNOWN_VERSION,
        (SELECT COUNT(*) FROM winget_packages p WHERE p.PKG_ID = c.PKG_ID) AS installed_cnt,
        (SELECT COUNT(*) FROM winget_updates u WHERE u.PKG_ID = c.PKG_ID) AS upd_cnt
        FROM winget_catalog c";
if ($q !== '') {
    $sql .= " WHERE c.NAME LIKE '%s' OR c.PKG_ID LIKE '%s'";
    $sqlArgs = array('%' . $q . '%', '%' . $q . '%');
}
$sql .= " ORDER BY c.NAME LIMIT 100";
$res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer'], $sqlArgs);

echo '<table class="table table-striped table-condensed">';
echo '<thead><tr>'
    . '<th>' . winget_g(29309, 'Package ID') . '</th>'
    . '<th>' . winget_g(29310, 'Name') . '</th>'
    . '<th>' . winget_g(29508, 'Last known version') . '</th>'
    . '<th>' . winget_g(29509, 'Installed on N machines') . '</th>'
    . '<th>' . winget_g(29410, 'Missing updates') . '</th>'
    . '<th></th></tr></thead><tbody>';
while ($row = mysqli_fetch_assoc($res)) {
    echo '<tr>'
        . '<td><code>' . htmlspecialchars($row['PKG_ID']) . '</code></td>'
        . '<td>' . htmlspecialchars((string)$row['NAME']) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['LAST_KNOWN_VERSION']) . '</td>'
        . '<td>' . (int)$row['installed_cnt'] . '</td>'
        . '<td>' . (int)$row['upd_cnt'] . '</td>'
        . '<td><a class="btn btn-xs btn-primary" href="' . winget_url(array('tab' => 'catalog', 'q' => $q, 'pkg' => $row['PKG_ID'])) . '">'
        . htmlspecialchars(winget_g(29502, 'Deploy')) . '</a></td>'
        . '</tr>';
}
echo '</tbody></table>';
?>
