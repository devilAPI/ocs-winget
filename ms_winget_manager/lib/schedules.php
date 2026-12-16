<?php
/*
====================================================================================
 winget_manager - schedule helpers
 Shared by the Automation tab ("Run now") and cron_winget.php: exactly the
 same code path calls the job engine. Server local time everywhere (the
 cron runs on the OCS server's clock; NEXT_RUN is computed in server time).
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');

/**
 * Compute the next run datetime (server local time) for a schedule row.
 * INTERVAL: daily | weekly (WEEKDAY 0=Sunday..6) | monthly (DAY_OF_MONTH 1..28).
 */
function winget_schedule_next_run($interval, $weekday, $dayOfMonth, $timeStr, $from = null) {
    $from = $from ? strtotime($from) : time();
    $hms = date('H:i:s', strtotime($timeStr));
    list($h, $m, $s) = explode(':', $hms);

    if ($interval == 'daily') {
        $next = mktime($h, $m, $s, date('n', $from), date('j', $from), date('Y', $from));
        if ($next <= $from) {
            $next = mktime($h, $m, $s, date('n', $from), date('j', $from) + 1, date('Y', $from));
        }
    } elseif ($interval == 'weekly') {
        $next = strtotime('next ' . ['sunday','monday','tuesday','wednesday','thursday','friday','saturday'][(int)$weekday % 7], $from);
        $next = mktime($h, $m, $s, date('n', $next), date('j', $next), date('Y', $next));
        // if "next <weekday>" is today with the time still ahead, run today
        $today = mktime($h, $m, $s, date('n', $from), date('j', $from), date('Y', $from));
        if (date('N', $from) == (((int)$weekday + 6) % 7 + 1) && $today > $from) {
            $next = $today;
        }
    } else { // monthly
        $day = min(28, max(1, (int)$dayOfMonth));
        $next = mktime($h, $m, $s, date('n', $from), $day, date('Y', $from));
        if ($next <= $from) {
            $next = mktime($h, $m, $s, date('n', $from) + 1, $day, date('Y', $from));
        }
    }
    return date('Y-m-d H:i:s', $next);
}

/**
 * Create / update a schedule from the form post. Returns the schedule id.
 */
function winget_schedule_save($post) {
    $id = isset($post['schedule_id']) ? (int)$post['schedule_id'] : 0;
    $name = trim(winget_in($post['sched_name']));
    if ($name === '') {
        throw new WingetJobException('Schedule name is required', 29140);
    }
    $tags = array();
    if (isset($post['sched_tags']) && is_array($post['sched_tags'])) {
        $tags = $post['sched_tags'];
    } elseif (isset($post['sched_tags']) && is_string($post['sched_tags'])) {
        $tags = winget_csv_input($post['sched_tags']);
    }
    $interval = in_array($post['sched_interval'], array('daily', 'weekly', 'monthly'))
        ? $post['sched_interval'] : 'weekly';
    $weekday = ((int)$post['sched_weekday']) % 7;
    $dayOfMonth = min(28, max(1, (int)$post['sched_dayofmonth']));
    $timeStr = date('H:i:s', strtotime($post['sched_time'] ?: '03:00'));
    $enabled = empty($post['sched_enabled']) ? 0 : 1;
    $nextRun = $enabled ? winget_schedule_next_run($interval, $weekday, $dayOfMonth, $timeStr) : null;

    if ($id > 0) {
        mysql2_query_secure(
            "UPDATE winget_schedules SET NAME = '%s', TAGS = '%s', `INTERVAL` = '%s',
             WEEKDAY = '%s', DAY_OF_MONTH = '%s', TIME = '%s', ENABLED = '%s', NEXT_RUN = '%s'
             WHERE ID = '%s'",
            $_SESSION['OCS']['writeServer'],
            array($name, implode(',', $tags), $interval, $weekday, $dayOfMonth,
                  $timeStr, $enabled, $nextRun, $id));
        return $id;
    }
    mysql2_query_secure(
        "INSERT INTO winget_schedules
         (NAME, TAGS, `INTERVAL`, WEEKDAY, DAY_OF_MONTH, TIME, ENABLED, NEXT_RUN, CREATED)
         VALUES ('%s','%s','%s','%s','%s','%s','%s','%s',NOW())",
        $_SESSION['OCS']['writeServer'],
        array($name, implode(',', $tags), $interval, $weekday, $dayOfMonth,
              $timeStr, $enabled, $nextRun));
    return mysqli_insert_id($_SESSION['OCS']['writeServer']);
}

function winget_schedule_delete($id) {
    mysql2_query_secure("DELETE FROM winget_schedules WHERE ID = '%s'",
        $_SESSION['OCS']['writeServer'], array((int)$id));
}

function winget_schedule_toggle($id) {
    mysql2_query_secure(
        "UPDATE winget_schedules SET ENABLED = 1 - ENABLED WHERE ID = '%s'",
        $_SESSION['OCS']['writeServer'], array((int)$id));
    $row = mysqli_fetch_assoc(mysql2_query_secure(
        "SELECT ENABLED, `INTERVAL`, WEEKDAY, DAY_OF_MONTH, TIME FROM winget_schedules WHERE ID = '%s'",
        $_SESSION['OCS']['readServer'], array((int)$id)));
    if ($row && (int)$row['ENABLED'] === 1) {
        $next = winget_schedule_next_run($row['INTERVAL'], $row['WEEKDAY'], $row['DAY_OF_MONTH'], $row['TIME']);
        mysql2_query_secure("UPDATE winget_schedules SET NEXT_RUN = '%s' WHERE ID = '%s'",
            $_SESSION['OCS']['writeServer'], array($next, (int)$id));
    }
}

/**
 * Trigger one schedule now (Automation "Run now" and the cron use this).
 * Empty TAGS = all machines. Returns the created job id.
 */
function winget_schedule_run_now($id) {
    $id = (int)$id;
    $sched = mysqli_fetch_assoc(mysql2_query_secure(
        "SELECT * FROM winget_schedules WHERE ID = '%s'",
        $_SESSION['OCS']['readServer'], array($id)));
    if (!$sched) {
        throw new WingetJobException('Schedule not found', 29141);
    }
    $jobId = winget_schedule_execute($sched, 'schedule #' . $id);
    mysql2_query_secure(
        "UPDATE winget_schedules SET LAST_RUN = NOW(), LAST_JOB_ID = '%s' WHERE ID = '%s'",
        $_SESSION['OCS']['writeServer'], array($jobId, $id));
    return $jobId;
}

/**
 * Execute a schedule row: create the upgrade_all job. Single code path.
 */
function winget_schedule_execute($sched, $createdBy) {
    $tags = winget_csv_input((string)$sched['TAGS']);
    $opts = array(
        'type' => 'upgrade_all',
        'target_kind' => 'tags',
        'targets' => $tags,
        'created_by' => $createdBy,
        'comment' => 'scheduled upgrade_all' . ($tags ? ' tags:' . implode(',', $tags) : ' (all machines)'),
    );
    if (empty($tags)) {
        // empty TAGS = all machines: resolve to the full machine list
        $res = mysql2_query_secure(
            "SELECT ID FROM hardware WHERE " . winget_machine_filter(),
            $_SESSION['OCS']['readServer']);
        $machines = array();
        while ($row = mysqli_fetch_row($res)) {
            $machines[] = (int)$row[0];
        }
        if (empty($machines)) {
            throw new WingetJobException('No machine in fleet', 29103);
        }
        $opts['target_kind'] = 'computers';
        $opts['targets'] = $machines;
    }
    return WingetJobEngine::createJob($opts);
}

/**
 * Called by cron_winget.php: run every due schedule, then refresh job states,
 * refresh the catalog and prune old packages.
 */
function winget_cron_pass() {
    $now = date('Y-m-d H:i:s');
    $res = mysql2_query_secure(
        "SELECT * FROM winget_schedules WHERE ENABLED = 1 AND NEXT_RUN IS NOT NULL AND NEXT_RUN <= '" . $now . "'",
        $_SESSION['OCS']['readServer']);
    $schedules = array();
    while ($row = mysqli_fetch_assoc($res)) {
        $schedules[] = $row;
    }
    $ran = 0;
    foreach ($schedules as $sched) {
        try {
            $jobId = winget_schedule_execute($sched, 'schedule #' . $sched['ID']);
            $next = winget_schedule_next_run($sched['INTERVAL'], $sched['WEEKDAY'],
                $sched['DAY_OF_MONTH'], $sched['TIME']);
            mysql2_query_secure(
                "UPDATE winget_schedules SET LAST_RUN = NOW(), LAST_JOB_ID = '%s', NEXT_RUN = '%s'
                 WHERE ID = '%s'",
                $_SESSION['OCS']['writeServer'], array($jobId, $next, $sched['ID']));
            $ran++;
            echo "[" . $now . "] winget_manager: schedule #" . $sched['ID'] . " (" . $sched['NAME']
               . ") -> job #" . $jobId . "\n";
        } catch (Exception $e) {
            // never break the whole cron pass because one schedule fails
            $next = winget_schedule_next_run($sched['INTERVAL'], $sched['WEEKDAY'],
                $sched['DAY_OF_MONTH'], $sched['TIME']);
            mysql2_query_secure(
                "UPDATE winget_schedules SET NEXT_RUN = '%s' WHERE ID = '%s'",
                $_SESSION['OCS']['writeServer'], array($next, $sched['ID']));
            echo "[" . $now . "] winget_manager: schedule #" . $sched['ID'] . " FAILED: "
               . $e->getMessage() . " (next run " . $next . ")\n";
        }
    }
    WingetJobEngine::refreshJobs();
    WingetJobEngine::refreshCatalog();
    $pruned = WingetJobEngine::prunePackages();
    if ($pruned > 0) {
        echo "[" . $now . "] winget_manager: pruned " . $pruned . " old deployment package(s)\n";
    }
    return $ran;
}
