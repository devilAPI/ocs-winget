<?php
/*
====================================================================================
 winget_manager - Computers tab
 Per-computer view with tag multi-select filter, status filter, bulk
 "Upgrade all (selected tags)", per-row "Upgrade all" and a per-machine
 detail drawer (packages + pending updates + per-update upgrade).
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');
global $protectedGet, $protectedPost;

$staleDays = (int)WingetJobEngine::getSetting('stale_days', '30');
$statusCase = winget_status_case($staleDays);

$search   = isset($protectedGet['q']) ? trim(winget_in($protectedGet['q'])) : '';
$status    = isset($protectedGet['status']) && in_array($protectedGet['status'], array('missing', 'uptodate', 'nodata'))
    ? (string)$protectedGet['status'] : '';
$emptyTag  = !empty($protectedGet['emptytag']);
$selTags   = isset($protectedGet['tags'])
    ? (is_array($protectedGet['tags']) ? winget_in($protectedGet['tags']) : winget_csv_input($protectedGet['tags']))
    : array();
$details   = isset($protectedGet['details']) ? (int)$protectedGet['details'] : 0;
$page      = isset($protectedGet['page']) ? max(1, (int)$protectedGet['page']) : 1;
$perPage   = 25;

$allTags = winget_all_tags();

// ------------------------------------------------------------------ filters
echo '<form method="get" action="' . $_SERVER['PHP_SELF'] . '" class="form-inline" style="margin-bottom:12px;">';
echo '<input type="hidden" name="' . PAG_INDEX . '" value="ms_winget_manager">';
echo '<input type="hidden" name="tab" value="computers">';
echo '<div class="form-group"><input type="text" class="form-control" name="q" placeholder="'
    . htmlspecialchars(winget_g(29400, 'Search computer name')) . '" value="' . htmlspecialchars($search) . '"></div> ';
echo '<div class="form-group"><select name="status" class="form-control">';
echo '<option value="">' . htmlspecialchars(winget_g(29401, 'All statuses')) . '</option>';
foreach (array('missing' => 29300, 'uptodate' => 29301, 'nodata' => 29302) as $st => $code) {
    $sel = ($status === $st) ? ' selected' : '';
    echo '<option value="' . $st . '"' . $sel . '>' . htmlspecialchars(winget_g($code)) . '</option>';
}
echo '</select></div> ';
echo '<div class="form-group">';
echo '<select name="tags[]" class="form-control" multiple size="' . min(6, max(3, count($allTags))) . '" style="min-width:160px;">';
foreach ($allTags as $tag) {
    $sel = in_array($tag, $selTags) ? ' selected' : '';
    echo '<option value="' . htmlspecialchars($tag) . '"' . $sel . '>' . htmlspecialchars($tag) . '</option>';
}
echo '</select></div> ';
echo '<button type="submit" class="btn btn-default">' . htmlspecialchars(winget_g(29402, 'Filter')) . '</button>';
echo '</form>';

// ------------------------------------------------------------------ query
$where = array(winget_machine_filter());
$args = array();
if ($search !== '') {
    $where[] = "h.NAME LIKE '%s'";
    $args[] = '%' . $search . '%';
}
if ($status !== '') {
    $where[] = $statusCase . " = '" . $status . "'";
}
if ($emptyTag) {
    $where[] = "(a.TAG IS NULL OR a.TAG = '')";
} elseif (!empty($selTags)) {
    $prepared = mysql2_prepare("a.TAG IN", array(), $selTags);
    $where[] = '(' . $prepared['SQL'] . ')';
    $args = array_merge($args, $prepared['ARG']);
}
$whereSql = implode(' AND ', $where);

$countSql = "SELECT COUNT(*) FROM hardware h
    LEFT JOIN accountinfo a ON a.HARDWARE_ID = h.ID
    LEFT JOIN winget_status ws ON ws.HARDWARE_ID = h.ID
    WHERE " . $whereSql;
$res = mysql2_query_secure($countSql, $_SESSION['OCS']['readServer'], $args);
$total = (int)mysqli_fetch_row($res)[0];
$offset = ($page - 1) * $perPage;

$sql = "SELECT h.ID, h.NAME, a.TAG, ws.SUPPORTED, ws.WINGET_VERSION, ws.LAST_SEEN,
        " . $statusCase . " AS st,
        (SELECT COUNT(*) FROM winget_packages p WHERE p.HARDWARE_ID = h.ID) AS pkgcnt,
        (SELECT COUNT(*) FROM winget_updates u WHERE u.HARDWARE_ID = h.ID) AS updcnt
        FROM hardware h
        LEFT JOIN accountinfo a ON a.HARDWARE_ID = h.ID
        LEFT JOIN winget_status ws ON ws.HARDWARE_ID = h.ID
        WHERE " . $whereSql . "
        ORDER BY updcnt DESC, h.NAME
        LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;
$res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer'], $args);

// ------------------------------------------------------------ bulk actions
if (!empty($selTags)) {
    // Multi-tag bulk button (targets the union of machines across the tags)
    echo open_form('winget_bulk_tags', '', 'style="margin-bottom:10px;display:inline"');
    echo '<input type="hidden" name="action" value="upgrade_all_tags">';
    echo '<input type="hidden" name="tags" value="' . htmlspecialchars(implode(',', $selTags)) . '">';
    echo '<button type="submit" class="btn btn-primary">'
        . htmlspecialchars(winget_g(29403, 'Upgrade all (selected tags)')) . '</button> ';
    echo '<span class="text-muted">' . htmlspecialchars(winget_g(29404, 'Targets the union of all machines across the selected tags.')) . '</span>';
    echo close_form();
} elseif ($total > 0) {
    // Bulk action on the filtered set: resolve the machine ids server side
    $resIds = mysql2_query_secure(
        "SELECT h.ID FROM hardware h
         LEFT JOIN accountinfo a ON a.HARDWARE_ID = h.ID
         LEFT JOIN winget_status ws ON ws.HARDWARE_ID = h.ID
         WHERE " . $whereSql, $_SESSION['OCS']['readServer'], $args);
    $ids = array();
    while ($row = mysqli_fetch_row($resIds)) {
        $ids[] = (int)$row[0];
    }
    if (!empty($ids)) {
        echo open_form('winget_bulk_filtered', '', 'style="margin-bottom:10px;display:inline"');
        echo '<input type="hidden" name="action" value="upgrade_all_filtered">';
        echo '<input type="hidden" name="machines" value="' . implode(',', $ids) . '">';
        echo '<button type="submit" class="btn btn-primary">'
            . htmlspecialchars(winget_g(29405, 'Upgrade all (filtered machines)')) . '</button>';
        echo ' <span class="text-muted">' . count($ids) . ' ' . htmlspecialchars(winget_g(29406, 'machines')) . '</span>';
        echo close_form();
    }
}

// ------------------------------------------------------------------ table
echo '<table class="table table-striped table-condensed">';
echo '<thead><tr>'
    . '<th>' . winget_g(29407, 'Computer') . '</th>'
    . '<th>' . winget_g(29408, 'Tag') . '</th>'
    . '<th>' . winget_g(29409, 'Packages') . '</th>'
    . '<th>' . winget_g(29410, 'Missing updates') . '</th>'
    . '<th>' . winget_g(29411, 'Last winget scan') . '</th>'
    . '<th>' . winget_g(29412, 'Status') . '</th>'
    . '<th></th><th></th>'
    . '</tr></thead><tbody>';

$statusLabels = array('missing' => 29300, 'uptodate' => 29301, 'nodata' => 29302);
$statusBadge = array('missing' => 'label-danger', 'uptodate' => 'label-success', 'nodata' => 'label-warning');

while ($row = mysqli_fetch_assoc($res)) {
    $stCode = $statusLabels[$row['st']];
    echo '<tr>';
    // OCS page URLs use the URL VALUE from urls.xml (machine view = 'computer'),
    // NOT the page key: ?function=ms_computer yields ACCESS DENIED.
    $machineUrl = 'computer';
    if (isset($_SESSION['OCS']['url_service']) && method_exists($_SESSION['OCS']['url_service'], 'getUrl')) {
        $resolved = $_SESSION['OCS']['url_service']->getUrl('ms_computer');
        if ($resolved) {
            $machineUrl = $resolved;
        }
    }
    echo '<td><a href="' . htmlspecialchars($_SERVER['PHP_SELF'] . '?' . PAG_INDEX . '=' . $machineUrl . '&head=1&systemid=' . (int)$row['ID']) . '">'
        . htmlspecialchars($row['NAME']) . '</a></td>';
    echo '<td>' . htmlspecialchars((string)$row['TAG']) . '</td>';
    echo '<td>' . (int)$row['pkgcnt'] . '</td>';
    echo '<td>' . (int)$row['updcnt'] . '</td>';
    echo '<td>' . htmlspecialchars((string)$row['LAST_SEEN']) . '</td>';
    echo '<td><span class="label ' . $statusBadge[$row['st']] . '">' . htmlspecialchars(winget_g($stCode)) . '</span></td>';
    echo '<td>';
    if ((int)$row['updcnt'] > 0) {
        echo open_form('winget_row' . (int)$row['ID'], '', 'style="display:inline"')
            . '<input type="hidden" name="action" value="upgrade_all_computer">'
            . '<input type="hidden" name="machine_id" value="' . (int)$row['ID'] . '">'
            . '<button type="submit" class="btn btn-xs btn-primary" title="'
            . htmlspecialchars(winget_g(29203, 'The action runs on the next agent contact cycle.')) . '">'
            . htmlspecialchars(winget_g(29200, 'Upgrade all winget packages')) . '</button>' . close_form();
    }
    echo '</td>';
    echo '<td><a class="btn btn-xs btn-default" href="' . winget_url(array(
            'tab' => 'computers', 'q' => $search, 'status' => $status,
            'tags' => implode(',', $selTags), 'details' => (int)$row['ID'], 'page' => $page))
        . '">' . htmlspecialchars(winget_g(29413, 'Details')) . '</a></td>';
    echo '</tr>';

    // ---- detail drawer -----------------------------------------------------
    if ($details == (int)$row['ID']) {
        echo '<tr><td colspan="8" style="background:#fafafa;">';
        winget_render_machine_details((int)$row['ID']);
        echo '</td></tr>';
    }
}
echo '</tbody></table>';
if ($total == 0) {
    echo '<p>' . winget_g(29414, 'No computer matches the filter.') . '</p>';
}
echo winget_pagination($total, $perPage, $page, array(
    'tab' => 'computers', 'q' => $search, 'status' => $status,
    'tags' => implode(',', $selTags), 'details' => $details));

/**
 * Inline drawer: installed packages + pending updates of one machine.
 */
function winget_render_machine_details($machineId) {
    $machineId = (int)$machineId;
    echo '<div class="row"><div class="col-md-6">';
    // installed packages
    echo '<h5>' . winget_g(29415, 'Installed packages') . '</h5>';
    $res = mysql2_query_secure(
        "SELECT PKG_ID, NAME, VERSION FROM winget_packages
         WHERE HARDWARE_ID = " . $machineId . " ORDER BY NAME",
        $_SESSION['OCS']['readServer']);
    echo '<table class="table table-condensed"><thead><tr><th>ID</th><th>' . winget_g(29310, 'Name') . '</th><th>Version</th></tr></thead><tbody>';
    while ($row = mysqli_fetch_assoc($res)) {
        echo '<tr><td><code>' . htmlspecialchars($row['PKG_ID']) . '</code></td>'
            . '<td>' . htmlspecialchars($row['NAME']) . '</td>'
            . '<td>' . htmlspecialchars($row['VERSION']) . '</td></tr>';
    }
    echo '</tbody></table>';
    echo '</div><div class="col-md-6">';
    // pending updates
    echo '<h5>' . winget_g(29416, 'Pending updates') . '</h5>';
    $res = mysql2_query_secure(
        "SELECT PKG_ID, NAME, CURRENT_VERSION, AVAILABLE_VERSION, IS_UNKNOWN
         FROM winget_updates WHERE HARDWARE_ID = " . $machineId . " ORDER BY NAME",
        $_SESSION['OCS']['readServer']);
    echo '<table class="table table-condensed"><thead><tr><th>ID</th><th>' . winget_g(29310, 'Name')
        . '</th><th>Cur</th><th>Avail</th><th></th></tr></thead><tbody>';
    while ($row = mysqli_fetch_assoc($res)) {
        $settings = WingetJobEngine::getPkgSettings($row['PKG_ID']);
        $badge = '';
        if ((string)$settings['close_before_install'] !== '') {
            $badge = ' <span class="label label-info" title="'
                . htmlspecialchars(winget_g(29417, 'These processes are closed before install') . ': '
                    . $settings['close_before_install']) . '">'
                . htmlspecialchars(winget_g(29418, 'close-before-install')) . '</span>';
        }
        echo '<tr>'
            . '<td><code>' . htmlspecialchars($row['PKG_ID']) . '</code>' . $badge . '</td>'
            . '<td>' . htmlspecialchars($row['NAME']) . '</td>'
            . '<td>' . htmlspecialchars((string)$row['CURRENT_VERSION']) . '</td>'
            . '<td>' . htmlspecialchars((string)$row['AVAILABLE_VERSION'])
            . ((int)$row['IS_UNKNOWN'] ? ' <span class="label label-warning">?</span>' : '') . '</td>'
            . '<td>' . open_form('winget_updpkg' . md5($row['PKG_ID']), '', 'style="display:inline"')
            . '<input type="hidden" name="action" value="upgrade_pkg">'
            . '<input type="hidden" name="machine_id" value="' . $machineId . '">'
            . '<input type="hidden" name="pkg_id" value="' . htmlspecialchars($row['PKG_ID']) . '">'
            . '<button type="submit" class="btn btn-xs btn-primary">'
            . htmlspecialchars(winget_g(29207, 'Upgrade package')) . '</button>' . close_form() . '</td>'
            . '</tr>';
    }
    echo '</tbody></table>';
    echo '</div></div>';
}
?>
