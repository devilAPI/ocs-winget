<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 Computer detail section: "WinGet: upgrade all" button for this machine,
 status of its last job, installed packages and pending updates.

 Included by the OCS machine view with $systemid set.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

if (!defined('WINGET_MANAGER')) {
    define('WINGET_MANAGER', 1);
}
require_once(dirname(__DIR__) . '/ms_winget_manager/lib/jobengine.php');
require_once(dirname(__DIR__) . '/ms_winget_manager/lib/helpers.php');

global $l, $protectedPost, $systemid;

$systemid = (int)$systemid;

// POST actions from this page (same job engine as everywhere else)
$action = isset($protectedPost['action']) ? $protectedPost['action'] : '';
if ($action === 'winget_upgrade_all_machine' && $systemid > 0) {
    try {
        if (isset($protectedPost['confirm']) && $protectedPost['confirm'] === '1') {
            $jobId = WingetJobEngine::createJob(array(
                'type' => 'upgrade_all',
                'target_kind' => 'computers',
                'targets' => array($systemid),
                'created_by' => $_SESSION['OCS']['loggeduser'],
                'comment' => 'upgrade_all from computer page'));
            msg_success(htmlspecialchars(winget_g(29210, 'Job created') . ' #' . $jobId . ' - '
                . winget_g(29203, 'The action runs on the next agent contact cycle.')));
        } else {
            // inline confirmation
            echo '<div class="panel panel-warning"><div class="panel-body">';
            echo open_form('winget_cd_confirm');
            echo '<input type="hidden" name="action" value="winget_upgrade_all_machine">';
            echo '<input type="hidden" name="confirm" value="1">';
            echo '<p><b>' . htmlspecialchars(winget_g(29200, 'Upgrade all winget packages')) . '</b> - '
                . winget_g(29202, 'Machines concerned') . ': <b>1</b></p>';
            echo '<p class="text-muted">' . winget_g(29203, 'The action runs on the next agent contact cycle.') . '</p>';
            echo '<button type="submit" class="btn btn-warning">' . htmlspecialchars(winget_g(29200, 'Upgrade all winget packages')) . '</button> ';
            echo close_form() . '</div></div>';
        }
    } catch (Exception $e) {
        msg_error(htmlspecialchars(winget_error_message($e)));
    }
}

// capability status of this machine
$status = mysqli_fetch_assoc(mysql2_query_secure(
    "SELECT * FROM winget_status WHERE HARDWARE_ID = " . $systemid,
    $_SESSION['OCS']['readServer']));

// last job for this machine
$lastJob = WingetJobEngine::lastJobForMachine($systemid);

print_item_header(winget_g(29000, 'WinGet Manager'));

// ------------------------------------------------------------------ header
if (!$status || !(int)$status['SUPPORTED']) {
    echo '<p><span class="label label-warning">' . htmlspecialchars(winget_g(29302, 'No winget data')) . '</span> '
        . htmlspecialchars(winget_g(29900, 'winget is not available on this machine (or the collector plugin is not installed).'))
        . '</p>';
} else {
    $updRes = mysql2_query_secure("SELECT COUNT(*) FROM winget_updates WHERE HARDWARE_ID = " . $systemid,
        $_SESSION['OCS']['readServer']);
    $updCnt = (int)mysqli_fetch_row($updRes)[0];
    echo '<p>' . htmlspecialchars(winget_g(29901, 'winget version')) . ': <b>' . htmlspecialchars((string)$status['WINGET_VERSION']) . '</b>'
        . ' | ' . htmlspecialchars(winget_g(29902, 'Last winget scan')) . ': <b>' . htmlspecialchars((string)$status['LAST_SEEN']) . '</b>'
        . ' | ' . htmlspecialchars(winget_g(29410, 'Missing updates')) . ': <b>' . $updCnt . '</b></p>';
}

// last job line
if ($lastJob) {
    echo '<p>' . htmlspecialchars(winget_g(29903, 'Last job')) . ': #' . (int)$lastJob['ID']
        . ' (' . htmlspecialchars(winget_job_status_label($lastJob['STATUS'])) . ')'
        . ' - ' . htmlspecialchars((string)$lastJob['FINISHED'])
        . '</p>';
}

// "WinGet: upgrade all" button (machine menu area)
echo open_form('winget_cd_upgrade', '', 'style="margin-bottom:12px"');
echo '<input type="hidden" name="action" value="winget_upgrade_all_machine">';
echo '<button type="submit" class="btn btn-primary" title="'
    . htmlspecialchars(winget_g(29203, 'The action runs on the next agent contact cycle.')) . '">'
    . htmlspecialchars(winget_g(29200, 'Upgrade all winget packages')) . '</button>';
echo close_form();

// ------------------------------------------------------------------ tables
echo '<div class="row"><div class="col-md-6">';
echo '<h5>' . htmlspecialchars(winget_g(29415, 'Installed packages')) . '</h5>';
$res = mysql2_query_secure(
    "SELECT PKG_ID, NAME, VERSION FROM winget_packages
     WHERE HARDWARE_ID = " . $systemid . " ORDER BY NAME",
    $_SESSION['OCS']['readServer']);
echo '<table class="table table-condensed table-striped">';
echo '<thead><tr><th>ID</th><th>' . htmlspecialchars(winget_g(29310, 'Name')) . '</th><th>Version</th></tr></thead><tbody>';
while ($row = mysqli_fetch_assoc($res)) {
    echo '<tr><td><code>' . htmlspecialchars($row['PKG_ID']) . '</code></td>'
        . '<td>' . htmlspecialchars($row['NAME']) . '</td>'
        . '<td>' . htmlspecialchars($row['VERSION']) . '</td></tr>';
}
echo '</tbody></table>';
if (mysqli_num_rows($res) == 0) {
    echo '<p class="text-muted">' . htmlspecialchars(winget_g(29904, 'No winget package reported.')) . '</p>';
}
echo '</div><div class="col-md-6">';

echo '<h5>' . htmlspecialchars(winget_g(29416, 'Pending updates')) . '</h5>';
$res = mysql2_query_secure(
    "SELECT PKG_ID, NAME, CURRENT_VERSION, AVAILABLE_VERSION, IS_UNKNOWN
     FROM winget_updates WHERE HARDWARE_ID = " . $systemid . " ORDER BY NAME",
    $_SESSION['OCS']['readServer']);
echo '<table class="table table-condensed table-striped">';
echo '<thead><tr><th>ID</th><th>' . htmlspecialchars(winget_g(29310, 'Name'))
    . '</th><th>Cur</th><th>Avail</th></tr></thead><tbody>';
while ($row = mysqli_fetch_assoc($res)) {
    echo '<tr><td><code>' . htmlspecialchars($row['PKG_ID']) . '</code></td>'
        . '<td>' . htmlspecialchars($row['NAME']) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['CURRENT_VERSION']) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['AVAILABLE_VERSION'])
        . ((int)$row['IS_UNKNOWN'] ? ' <span class="label label-warning">?</span>' : '') . '</td></tr>';
}
echo '</tbody></table>';
if (mysqli_num_rows($res) == 0) {
    echo '<p class="text-muted">' . htmlspecialchars(winget_g(29905, 'No pending update. Up to date.')) . '</p>';
}
echo '</div></div>';
?>
