<?php
/*
====================================================================================
 winget_manager - Jobs tab
 Filterable history of all jobs (buttons, computer page, catalog, schedules),
 result summary with per-machine counts, cancel button, link to the OCS
 deployment package.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');
global $protectedGet, $protectedPost;

// Always poll for fresh results when the tab is opened
WingetJobEngine::refreshJobs();

$fStatus = isset($protectedGet['fstatus']) ? (string)$protectedGet['fstatus'] : '';
$fType = isset($protectedGet['ftype']) ? (string)$protectedGet['ftype'] : '';
$page = isset($protectedGet['page']) ? max(1, (int)$protectedGet['page']) : 1;
$perPage = 25;

$where = array();
$args = array();
if ($fStatus !== '' && in_array($fStatus, array_merge(WingetJobEngine::ACTIVE_STATUSES, WingetJobEngine::FINAL_STATUSES))) {
    $where[] = "STATUS = '" . $fStatus . "'";
}
if ($fType !== '' && in_array($fType, WingetJobEngine::JOB_TYPES)) {
    $where[] = "TYPE = '" . $fType . "'";
}
$whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

$total = (int)mysqli_fetch_row(mysql2_query_secure(
    "SELECT COUNT(*) FROM winget_jobs" . $whereSql, $_SESSION['OCS']['readServer'], $args))[0];
$offset = ($page - 1) * $perPage;

$res = mysql2_query_secure(
    "SELECT * FROM winget_jobs" . $whereSql . "
     ORDER BY ID DESC LIMIT " . (int)$perPage . " OFFSET " . (int)$offset,
    $_SESSION['OCS']['readServer'], $args);

// ------------------------------------------------------------------ filters
echo '<form method="get" action="' . $_SERVER['PHP_SELF'] . '" class="form-inline" style="margin-bottom:10px;">';
echo '<input type="hidden" name="' . PAG_INDEX . '" value="ms_winget_manager">';
echo '<input type="hidden" name="tab" value="jobs">';
echo '<select name="fstatus" class="form-control">';
echo '<option value="">' . htmlspecialchars(winget_g(29700, 'All statuses')) . '</option>';
foreach (array('queued' => 29120, 'deployed' => 29121, 'running' => 29122,
               'done' => 29123, 'partial' => 29124, 'failed' => 29125, 'cancelled' => 29126) as $k => $code) {
    echo '<option value="' . $k . '"' . ($fStatus === $k ? ' selected' : '') . '>'
        . htmlspecialchars(winget_g($code, $k)) . '</option>';
}
echo '</select> ';
echo '<select name="ftype" class="form-control">';
echo '<option value="">' . htmlspecialchars(winget_g(29701, 'All types')) . '</option>';
foreach (array('upgrade_all' => 29702, 'install' => 29703, 'upgrade_pkg' => 29704) as $k => $code) {
    echo '<option value="' . $k . '"' . ($fType === $k ? ' selected' : '') . '>'
        . htmlspecialchars(winget_g($code, $k)) . '</option>';
}
echo '</select> ';
echo '<button type="submit" class="btn btn-default">' . htmlspecialchars(winget_g(29402, 'Filter')) . '</button>';
echo '</form>';

echo open_form('winget_jobrefresh', '', 'style="display:inline; margin-bottom:10px"');
echo '<input type="hidden" name="action" value="job_refresh">';
echo '<button type="submit" class="btn btn-default">' . htmlspecialchars(winget_g(29705, 'Refresh job states')) . '</button>' . close_form();

// ------------------------------------------------------------------ table
echo '<table class="table table-striped table-condensed">';
echo '<thead><tr>'
    . '<th>ID</th>'
    . '<th>' . winget_g(29706, 'Type') . '</th>'
    . '<th>' . winget_g(29707, 'Package') . '</th>'
    . '<th>' . winget_g(29708, 'Target') . '</th>'
    . '<th>' . winget_g(29709, 'Created by') . '</th>'
    . '<th>' . winget_g(29710, 'Created') . '</th>'
    . '<th>' . winget_g(29711, 'Finished') . '</th>'
    . '<th>' . winget_g(29712, 'Status') . '</th>'
    . '<th>' . winget_g(29713, 'Result') . '</th>'
    . '<th></th>'
    . '</tr></thead><tbody>';

$typeLabels = array('upgrade_all' => 29702, 'install' => 29703, 'upgrade_pkg' => 29704);
while ($row = mysqli_fetch_assoc($res)) {
    $targetDesc = htmlspecialchars(WingetJobEngine::describeTargets(
        $row['TARGET_KIND'], $row['TARGETS'], (string)$row['TARGET_LABELS']));
    echo '<tr>'
        . '<td>#' . (int)$row['ID'] . '</td>'
        . '<td>' . htmlspecialchars(winget_g($typeLabels[$row['TYPE']], $row['TYPE'])) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['PKG_ID']) . '</td>'
        . '<td>' . $targetDesc . '</td>'
        . '<td>' . htmlspecialchars($row['CREATED_BY']) . '</td>'
        . '<td>' . htmlspecialchars($row['CREATED']) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['FINISHED']) . '</td>'
        . '<td>' . winget_status_badge($row['STATUS']) . '</td>'
        . '<td>' . htmlspecialchars(winget_job_summary($row)) . '</td>'
        . '<td>';
    if (in_array($row['STATUS'], WingetJobEngine::ACTIVE_STATUSES)) {
        echo open_form('winget_jobcancel' . (int)$row['ID'], '', 'style="display:inline"')
            . '<input type="hidden" name="action" value="job_cancel">'
            . '<input type="hidden" name="job_id" value="' . (int)$row['ID'] . '">'
            . '<button type="submit" class="btn btn-xs btn-danger">'
            . htmlspecialchars(winget_g(29714, 'Cancel')) . '</button>' . close_form() . ' ';
    }
    if (!empty($row['DEPLOY_ID'])) {
        $teleUrl = 'tele_actives';
        if (isset($_SESSION['OCS']['url_service']) && method_exists($_SESSION['OCS']['url_service'], 'getUrl')) {
            $resolved = $_SESSION['OCS']['url_service']->getUrl('ms_tele_actives');
            if ($resolved) {
                $teleUrl = $resolved;
            }
        }
        echo '<a class="btn btn-xs btn-default" href="' . htmlspecialchars($_SERVER['PHP_SELF'] . '?' . PAG_INDEX . '=' . $teleUrl)
            . '" title="' . htmlspecialchars(winget_g(29715, 'OCS deployment package ID')) . ' ' . (int)$row['DEPLOY_ID'] . '">'
            . htmlspecialchars(winget_g(29716, 'Deployment')) . ' #' . (int)$row['DEPLOY_ID'] . '</a>';
    }
    echo '</td></tr>';
}
echo '</tbody></table>';
if ($total == 0) {
    echo '<p>' . winget_g(29717, 'No job recorded yet.') . '</p>';
}
echo winget_pagination($total, $perPage, $page, array('tab' => 'jobs', 'fstatus' => $fStatus, 'ftype' => $fType));
?>
