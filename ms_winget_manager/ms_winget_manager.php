<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 Main console page: tabs Dashboard / Computers / Catalog & deploy /
 Automation / Jobs / Settings. One job engine, one result path behind
 every button and schedule (see lib/jobengine.php).

 GPLv2 (c) winget_manager contributors
====================================================================================
*/

if (!defined('WINGET_MANAGER')) {
    define('WINGET_MANAGER', 1);
}
require_once(__DIR__ . '/lib/jobengine.php');
require_once(__DIR__ . '/lib/helpers.php');
require_once(__DIR__ . '/lib/chart.php');
require_once(__DIR__ . '/lib/schedules.php');

global $l, $protectedPost, $protectedGet;

/* ----------------------------------------------------------------------
 * POST actions. Every mutation goes through the job engine
 * (or the schedules/settings helpers that call it).
 * Two-step confirmation: first post renders a confirmation box with the
 * resolved machine count, the confirmed post executes.
 * -------------------------------------------------------------------- */
$winget_action = isset($protectedPost['action']) ? $protectedPost['action'] : '';
$winget_confirmed = isset($protectedPost['confirm']) && $protectedPost['confirm'] === '1';

if ($winget_action !== '') {
    try {
        switch ($winget_action) {

            // ---- upgrade all: single machine -------------------------------
            case 'upgrade_all_computer':
                $mid = (int)$protectedPost['machine_id'];
                if (!$winget_confirmed) {
                    $machines = WingetJobEngine::resolveTargets('computers', array($mid));
                    $name = mysqli_fetch_row(mysql2_query_secure(
                        "SELECT NAME FROM hardware WHERE ID = " . $mid,
                        $_SESSION['OCS']['readServer']));
                    winget_confirm_box(
                        winget_g(29200, 'Upgrade all winget packages'),
                        '<p>' . htmlspecialchars(winget_g(29201, 'Computer')) . ': <b>'
                        . htmlspecialchars($name[0]) . '</b></p><p>'
                        . winget_g(29202, 'Machines concerned') . ': <b>1</b></p>'
                        . '<p class="text-muted">' . winget_g(29203, 'The action runs on the next agent contact cycle.') . '</p>',
                        array('machine_id' => $mid),
                        'upgrade_all_computer',
                        winget_g(29200, 'Upgrade all winget packages'));
                    break;
                }
                $jobId = WingetJobEngine::createJob(array(
                    'type' => 'upgrade_all',
                    'target_kind' => 'computers',
                    'targets' => array($mid),
                    'created_by' => $_SESSION['OCS']['loggeduser'],
                    'comment' => 'upgrade_all single machine'));
                msg_success(winget_g(29210, 'Job created') . ' #' . $jobId
                    . ' - ' . winget_g(29203, 'The action runs on the next agent contact cycle.'));
                break;

            // ---- upgrade all: one or many tags -----------------------------
            case 'upgrade_all_tags':
                $tags = winget_csv_input($protectedPost['tags']);
                if (empty($tags)) {
                    msg_error(winget_g(29101, 'Empty target list'));
                    break;
                }
                if (!$winget_confirmed) {
                    $machines = WingetJobEngine::resolveTargets('tags', $tags);
                    winget_confirm_box(
                        winget_g(29204, 'Upgrade all (selected tags)'),
                        '<p>' . winget_g(29205, 'Tags') . ': <b>' . htmlspecialchars(implode(', ', $tags)) . '</b></p>'
                        . '<p>' . winget_g(29202, 'Machines concerned') . ': <b>' . count($machines) . '</b></p>'
                        . '<p class="text-muted">' . winget_g(29203, 'The action runs on the next agent contact cycle.') . '</p>',
                        array('tags' => implode(',', $tags)),
                        'upgrade_all_tags',
                        winget_g(29204, 'Upgrade all (selected tags)'));
                    break;
                }
                $jobId = WingetJobEngine::createJob(array(
                    'type' => 'upgrade_all',
                    'target_kind' => 'tags',
                    'targets' => $tags,
                    'created_by' => $_SESSION['OCS']['loggeduser'],
                    'comment' => 'upgrade_all tags'));
                msg_success(winget_g(29210, 'Job created') . ' #' . $jobId);
                break;

            // ---- upgrade all: explicit machine list (filtered set) ----------
            case 'upgrade_all_filtered':
                $machines = winget_csv_input($protectedPost['machines']);
                if (!$winget_confirmed) {
                    $resolved = WingetJobEngine::resolveTargets('computers', $machines);
                    winget_confirm_box(
                        winget_g(29206, 'Upgrade all (filtered machines)'),
                        '<p>' . winget_g(29202, 'Machines concerned') . ': <b>' . count($resolved) . '</b></p>'
                        . '<p class="text-muted">' . winget_g(29203, 'The action runs on the next agent contact cycle.') . '</p>',
                        array('machines' => implode(',', $machines)),
                        'upgrade_all_filtered',
                        winget_g(29206, 'Upgrade all (filtered machines)'));
                    break;
                }
                $jobId = WingetJobEngine::createJob(array(
                    'type' => 'upgrade_all',
                    'target_kind' => 'computers',
                    'targets' => $machines,
                    'created_by' => $_SESSION['OCS']['loggeduser'],
                    'comment' => 'upgrade_all filtered'));
                msg_success(winget_g(29210, 'Job created') . ' #' . $jobId);
                break;

            // ---- upgrade a single package on one machine --------------------
            case 'upgrade_pkg':
                $mid = (int)$protectedPost['machine_id'];
                $pkgId = winget_in($protectedPost['pkg_id']);
                if (!$winget_confirmed) {
                    winget_confirm_box(
                        winget_g(29207, 'Upgrade package'),
                        '<p>' . winget_g(29150, 'Package') . ': <b>' . htmlspecialchars($pkgId) . '</b></p>'
                        . '<p>' . winget_g(29202, 'Machines concerned') . ': <b>1</b></p>',
                        array('machine_id' => $mid, 'pkg_id' => $pkgId),
                        'upgrade_pkg',
                        winget_g(29207, 'Upgrade package'));
                    break;
                }
                $jobId = WingetJobEngine::createJob(array(
                    'type' => 'upgrade_pkg',
                    'pkg_id' => $pkgId,
                    'target_kind' => 'computers',
                    'targets' => array($mid),
                    'created_by' => $_SESSION['OCS']['loggeduser'],
                    'comment' => 'upgrade_pkg ' . $pkgId));
                msg_success(winget_g(29210, 'Job created') . ' #' . $jobId);
                break;

            // ---- upgrade one package on every machine that misses it -------
            case 'upgrade_pkg_fleet':
                $pkgId = winget_in($protectedPost['pkg_id']);
                if (!$winget_confirmed) {
                    $res = mysql2_query_secure(
                        "SELECT COUNT(DISTINCT HARDWARE_ID) FROM winget_updates WHERE PKG_ID = '%s'",
                        $_SESSION['OCS']['readServer'], array($pkgId));
                    $cnt = (int)mysqli_fetch_row($res)[0];
                    winget_confirm_box(
                        winget_g(29208, 'Upgrade package fleet-wide'),
                        '<p>' . winget_g(29150, 'Package') . ': <b>' . htmlspecialchars($pkgId) . '</b></p>'
                        . '<p>' . winget_g(29202, 'Machines concerned') . ': <b>' . $cnt . '</b></p>',
                        array('pkg_id' => $pkgId),
                        'upgrade_pkg_fleet',
                        winget_g(29208, 'Upgrade package fleet-wide'));
                    break;
                }
                $res = mysql2_query_secure(
                    "SELECT DISTINCT HARDWARE_ID FROM winget_updates WHERE PKG_ID = '%s'",
                    $_SESSION['OCS']['readServer'], array($pkgId));
                $targets = array();
                while ($row = mysqli_fetch_row($res)) {
                    $targets[] = (int)$row[0];
                }
                $jobId = WingetJobEngine::createJob(array(
                    'type' => 'upgrade_pkg',
                    'pkg_id' => $pkgId,
                    'target_kind' => 'computers',
                    'targets' => $targets,
                    'created_by' => $_SESSION['OCS']['loggeduser'],
                    'comment' => 'upgrade_pkg fleet ' . $pkgId));
                msg_success(winget_g(29210, 'Job created') . ' #' . $jobId);
                break;

            // ---- catalog deploy ---------------------------------------------
            case 'deploy_install':
                $pkgId = winget_in($protectedPost['pkg_id']);
                $scope = $protectedPost['scope'] === 'user' ? 'user' : 'machine';
                $notify = !empty($protectedPost['notify_user']);
                $kill = winget_in($protectedPost['kill_processes']);
                $tags = winget_csv_input(isset($protectedPost['deploy_tags']) ? $protectedPost['deploy_tags'] : '');
                $machines = winget_csv_input($protectedPost['deploy_machines']);
                if (empty($tags) && empty($machines)) {
                    msg_error(winget_g(29101, 'Empty target list'));
                    break;
                }
                if (!$winget_confirmed) {
                    $resolved = array();
                    if (!empty($tags)) {
                        $resolved = array_merge($resolved, WingetJobEngine::resolveTargets('tags', $tags));
                    }
                    if (!empty($machines)) {
                        $resolved = array_merge($resolved, WingetJobEngine::resolveTargets('computers', $machines));
                    }
                    $resolved = array_values(array_unique($resolved));
                    $body = '<p>' . winget_g(29150, 'Package') . ': <b>' . htmlspecialchars($pkgId) . '</b></p>';
                    if (!empty($tags)) {
                        $body .= '<p>' . winget_g(29205, 'Tags') . ': <b>' . htmlspecialchars(implode(', ', $tags)) . '</b></p>';
                    }
                    $body .= '<p>' . winget_g(29202, 'Machines concerned') . ': <b>' . count($resolved) . '</b></p>'
                        . '<p>' . winget_g(29209, 'Scope') . ': ' . htmlspecialchars($scope) . '</p>';
                    winget_confirm_box(
                        winget_g(29211, 'Deploy package'),
                        $body,
                        array(
                            'pkg_id' => $pkgId, 'scope' => $scope,
                            'notify_user' => $notify ? 1 : 0,
                            'kill_processes' => $kill,
                            'save_pkg_settings' => !empty($protectedPost['save_pkg_settings']) ? 1 : 0,
                            'deploy_tags' => implode(',', $tags),
                            'deploy_machines' => implode(',', $machines),
                        ),
                        'deploy_install',
                        winget_g(29211, 'Deploy package'));
                    break;
                }
                // Persist per-package settings for future deployments
                if (!empty($protectedPost['save_pkg_settings'])) {
                    WingetJobEngine::setPkgSettings($pkgId, $kill, $scope, $notify ? 1 : 0);
                }
                $jobId = WingetJobEngine::createJob(array(
                    'type' => 'install',
                    'pkg_id' => $pkgId,
                    'target_kind' => !empty($tags) ? 'tags' : 'computers',
                    'targets' => !empty($tags) ? $tags : $machines,
                    'scope' => $scope,
                    'notify_user' => $notify,
                    'kill_processes' => $kill,
                    'created_by' => $_SESSION['OCS']['loggeduser'],
                    'comment' => 'install ' . $pkgId));
                msg_success(winget_g(29210, 'Job created') . ' #' . $jobId);
                break;

            // ---- jobs --------------------------------------------------------
            case 'job_cancel':
                WingetJobEngine::cancelJob((int)$protectedPost['job_id']);
                msg_success(winget_g(29212, 'Job cancelled'));
                break;
            case 'job_refresh':
                WingetJobEngine::refreshJobs();
                msg_success(winget_g(29213, 'Job states refreshed'));
                break;

            // ---- schedules ---------------------------------------------------
            case 'schedule_save':
                $schedId = winget_schedule_save($protectedPost);
                msg_success(winget_g(29214, 'Schedule saved') . ($schedId ? ' #' . $schedId : ''));
                break;
            case 'schedule_delete':
                winget_schedule_delete((int)$protectedPost['schedule_id']);
                msg_success(winget_g(29215, 'Schedule deleted'));
                break;
            case 'schedule_toggle':
                winget_schedule_toggle((int)$protectedPost['schedule_id']);
                msg_success(winget_g(29216, 'Schedule updated'));
                break;
            case 'schedule_runnow':
                $jobId = winget_schedule_run_now((int)$protectedPost['schedule_id']);
                msg_success(winget_g(29217, 'Schedule triggered') . ' - ' . winget_g(29210, 'Job created') . ' #' . $jobId);
                break;

            // ---- settings ----------------------------------------------------
            case 'settings_save':
                WingetJobEngine::setSetting('default_scope', $protectedPost['default_scope'] === 'user' ? 'user' : 'machine');
                WingetJobEngine::setSetting('default_notify_user', !empty($protectedPost['default_notify_user']) ? '1' : '0');
                WingetJobEngine::setSetting('default_close_before_install',
                    WingetJobEngine::sanitizeProcessList(winget_in($protectedPost['default_close_before_install'])));
                if (isset($protectedPost['collector_plugins_path'])) {
                    WingetJobEngine::setSetting('collector_plugins_path',
                        str_replace('"', '', trim(winget_in($protectedPost['collector_plugins_path']))));
                }
                WingetJobEngine::setSetting('stale_days', (int)$protectedPost['stale_days']);
                WingetJobEngine::setSetting('job_timeout_days', (int)$protectedPost['job_timeout_days']);
                WingetJobEngine::setSetting('prune_days', (int)$protectedPost['prune_days']);
                WingetJobEngine::setSetting('package_priority', (int)$protectedPost['package_priority']);
                WingetJobEngine::setSetting('winget_source_name', trim(winget_in($protectedPost['winget_source_name'])));
                msg_success(winget_g(29218, 'Settings saved'));
                break;
            case 'pkg_settings_row_save':
                $r = (int)$protectedPost['pkg_row'];
                $pkgIds = isset($protectedPost['pkg_id']) && is_array($protectedPost['pkg_id']) ? $protectedPost['pkg_id'] : array();
                if (isset($pkgIds[$r])) {
                    $closes = isset($protectedPost['close_before_install']) && is_array($protectedPost['close_before_install']) ? $protectedPost['close_before_install'] : array();
                    $scopes = isset($protectedPost['scope']) && is_array($protectedPost['scope']) ? $protectedPost['scope'] : array();
                    $notifs = isset($protectedPost['notify_user']) && is_array($protectedPost['notify_user']) ? $protectedPost['notify_user'] : array();
                    WingetJobEngine::setPkgSettings(
                        winget_in($pkgIds[$r]),
                        isset($closes[$r]) ? winget_in($closes[$r]) : '',
                        isset($scopes[$r]) ? winget_in($scopes[$r]) : 'machine',
                        isset($notifs[$r]) && $notifs[$r] == '1');
                    msg_success(winget_g(29218, 'Settings saved'));
                }
                break;
            case 'pkg_settings_save':
                WingetJobEngine::setPkgSettings(
                    winget_in($protectedPost['pkg_id']),
                    winget_in($protectedPost['close_before_install']),
                    $protectedPost['scope'],
                    !empty($protectedPost['notify_user']));
                msg_success(winget_g(29218, 'Settings saved'));
                break;
            case 'build_collector_pkg':
                if (isset($protectedPost['collector_plugins_path'])) {
                    WingetJobEngine::setSetting('collector_plugins_path',
                        str_replace('"', '', trim(winget_in($protectedPost['collector_plugins_path']))));
                }
                $fileId = WingetJobEngine::buildCollectorPackage();
                msg_success(winget_g(29219, 'Collector deployment package created') . ' ('
                    . winget_g(29220, 'Package ID') . ' ' . $fileId . '). '
                    . winget_g(29221, 'Activate and affect it from the Teledeploy menu.'));
                break;

            default:
                msg_error('Unknown action');
        }
    } catch (Exception $e) {
        msg_error(htmlspecialchars(winget_error_message($e)));
    }
}

/* ----------------------------------------------------------------------
 * Tab dispatch
 * -------------------------------------------------------------------- */
$tab = isset($protectedGet['tab']) ? $protectedGet['tab'] : 'dashboard';
if (!in_array($tab, array('dashboard', 'computers', 'catalog', 'automation', 'jobs', 'settings'))) {
    $tab = 'dashboard';
}

echo '<div class="panel panel-default"><div class="panel-body">';
winget_tabs($tab);
require_once(__DIR__ . '/lib/pages/' . $tab . '.php');
echo '</div></div>';
?>
