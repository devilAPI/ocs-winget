<?php
/*
====================================================================================
 winget_manager - Dashboard tab
 Two clickable SVG pies (fleet status / updates missing by tag), click-through
 drill-down to the Computers tab, top 10 most outdated packages.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');
global $protectedGet, $protectedPost;

$staleDays = (int)WingetJobEngine::getSetting('stale_days', '30');
$statusCase = winget_status_case($staleDays);

// ---- aggregate fleet status (single query) -------------------------------
$sql = "SELECT " . $statusCase . " AS st, COUNT(*) AS cnt
        FROM hardware h
        LEFT JOIN winget_status ws ON ws.HARDWARE_ID = h.ID
        WHERE " . winget_machine_filter() . "
        GROUP BY st";
$res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer']);
$fleet = array('missing' => 0, 'uptodate' => 0, 'nodata' => 0);
while ($row = mysqli_fetch_assoc($res)) {
    $fleet[$row['st']] = (int)$row['cnt'];
}

$computersUrl = function ($params) {
    return winget_url(array_merge(array('tab' => 'computers'), $params));
};

$pie1 = array(
    array('label' => winget_g(29300, 'Updates missing'), 'value' => $fleet['missing'],
          'href' => $computersUrl(array('status' => 'missing')), 'color' => '#d9534f'),
    array('label' => winget_g(29301, 'Up to date'), 'value' => $fleet['uptodate'],
          'href' => $computersUrl(array('status' => 'uptodate')), 'color' => '#5cb85c'),
    array('label' => winget_g(29302, 'No winget data'), 'value' => $fleet['nodata'],
          'href' => $computersUrl(array('status' => 'nodata')), 'color' => '#f0ad4e'),
);

// ---- updates missing by tag ----------------------------------------------
$sql = "SELECT COALESCE(NULLIF(a.TAG, ''), '" . mysqli_real_escape_string($_SESSION['OCS']['readServer'], winget_g(29303, '(no tag)')) . "') AS tag,
               COUNT(*) AS cnt
        FROM hardware h
        JOIN accountinfo a ON a.HARDWARE_ID = h.ID
        LEFT JOIN winget_status ws ON ws.HARDWARE_ID = h.ID
        WHERE " . winget_machine_filter() . "
          AND ws.SUPPORTED = 1
          AND (ws.LAST_SEEN IS NULL OR ws.LAST_SEEN >= NOW() - INTERVAL " . (int)$staleDays . " DAY)
          AND EXISTS (SELECT 1 FROM winget_updates u WHERE u.HARDWARE_ID = h.ID)
        GROUP BY tag
        ORDER BY cnt DESC";
$res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer']);
$pie2 = array();
$colors = array('#d9534f', '#e67e22', '#f0ad4e', '#5bc0de', '#5cb85c',
                '#9b59b6', '#34495e', '#16a085', '#c0392b', '#2980b9');
$i = 0;
while ($row = mysqli_fetch_assoc($res)) {
    // "(no tag)" placeholder cannot match a real accountinfo.TAG: drill
    // down with the explicit empty-tag filter instead.
    $noTagLabel = winget_g(29303, '(no tag)');
    $pie2[] = array(
        'label' => $row['tag'],
        'value' => (int)$row['cnt'],
        'href' => $row['tag'] === $noTagLabel
            ? $computersUrl(array('status' => 'missing', 'emptytag' => 1))
            : $computersUrl(array('status' => 'missing', 'tags' => $row['tag'])),
        'color' => $colors[$i % count($colors)],
    );
    $i++;
}

// ---- render ---------------------------------------------------------------
echo '<div class="row">';

echo '<div class="col-md-6">';
echo '<h4>' . winget_g(29304, 'Fleet update status') . '</h4>';
echo '<p class="text-muted">' . winget_g(29305, 'Click a segment or legend entry to open the affected computers.') . '</p>';
echo winget_svg_pie($pie1, array('width' => 620, 'height' => 220));
echo '</div>';

echo '<div class="col-md-6">';
echo '<h4>' . winget_g(29306, 'Updates missing by tag') . '</h4>';
if (empty($pie2)) {
    echo '<p>' . winget_g(29307, 'No missing updates.') . '</p>';
} else {
    echo winget_svg_pie($pie2, array('width' => 620, 'height' => 220));
}
echo '</div>';

echo '</div>'; // row

// ---- top 10 most outdated packages ---------------------------------------
echo '<h4 style="margin-top:20px;">' . winget_g(29308, 'Top 10 most outdated packages') . '</h4>';
$sql = "SELECT u.PKG_ID, MAX(u.NAME) AS NAME, COUNT(DISTINCT u.HARDWARE_ID) AS machines
        FROM winget_updates u
        JOIN winget_status ws ON ws.HARDWARE_ID = u.HARDWARE_ID AND ws.SUPPORTED = 1
        GROUP BY u.PKG_ID
        ORDER BY machines DESC, NAME
        LIMIT 10";
$res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer']);
echo '<table class="table table-striped table-condensed">';
echo '<thead><tr><th>' . winget_g(29309, 'Package ID') . '</th><th>' . winget_g(29310, 'Name')
    . '</th><th>' . winget_g(29311, 'Affected machines') . '</th><th></th></tr></thead><tbody>';
while ($row = mysqli_fetch_assoc($res)) {
    echo '<tr><td>' . htmlspecialchars($row['PKG_ID']) . '</td>'
        . '<td>' . htmlspecialchars($row['NAME']) . '</td>'
        . '<td>' . (int)$row['machines'] . '</td>'
        . '<td>'
        . open_form('winget_fleet' . md5($row['PKG_ID']))
        . '<input type="hidden" name="action" value="upgrade_pkg_fleet">'
        . '<input type="hidden" name="pkg_id" value="' . htmlspecialchars($row['PKG_ID']) . '">'
        . '<button type="submit" class="btn btn-xs btn-primary" title="'
        . htmlspecialchars(winget_g(29203, 'The action runs on the next agent contact cycle.')) . '">'
        . htmlspecialchars(winget_g(29312, 'Upgrade package fleet-wide')) . '</button>'
        . close_form()
        . '</td></tr>';
}
echo '</tbody></table>';
if (mysqli_num_rows($res) == 0) {
    echo '<p>' . winget_g(29307, 'No missing updates.') . '</p>';
}
?>
