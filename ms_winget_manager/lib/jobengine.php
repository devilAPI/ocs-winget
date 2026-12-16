<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 Job engine: the single code path behind every button, schedule and page.

 Creates OCS deployment packages (download_available / download_enable /
 devices rows + zip fragment + info file), tracks their results in
 winget_jobs, and is used by the console pages and by cron_winget.php.

 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');

/**
 * Thrown on any job engine error; message is already translation-ready
 * (a raw $l->g() code is passed in the UI, a plain string in CLI).
 */
class WingetJobException extends Exception {
    public $langCode = null;
    public function __construct($message, $langCode = null) {
        parent::__construct($message);
        $this->langCode = $langCode;
    }
}

class WingetJobEngine {

    const T_STATUS   = 'winget_status';
    const T_PACKAGES = 'winget_packages';
    const T_UPDATES  = 'winget_updates';
    const T_JOBS     = 'winget_jobs';
    const T_PKGSET   = 'winget_pkg_settings';
    const T_SCHED    = 'winget_schedules';
    const T_CATALOG  = 'winget_catalog';
    const T_CONFIG   = 'winget_config';

    const JOB_TYPES       = array('upgrade_all', 'install', 'upgrade_pkg');
    const TARGET_KINDS    = array('computers', 'tags', 'groups');
    const ACTIVE_STATUSES  = array('queued', 'deployed', 'running');
    const FINAL_STATUSES   = array('done', 'partial', 'failed', 'cancelled');

    /* ---------------------------------------------------------------------
     * Settings (winget_config)
     * ------------------------------------------------------------------- */

    public static function getSetting($key, $default = null) {
        $res = mysql2_query_secure(
            "SELECT `VALUE` FROM " . self::T_CONFIG . " WHERE `KEY` = '%s'",
            $_SESSION['OCS']['readServer'], array($key));
        if ($row = mysqli_fetch_row($res)) {
            return $row[0];
        }
        return $default;
    }

    public static function setSetting($key, $value) {
        mysql2_query_secure(
            "INSERT INTO " . self::T_CONFIG . " (`KEY`,`VALUE`) VALUES ('%s','%s')
             ON DUPLICATE KEY UPDATE `VALUE` = VALUES(`VALUE`)",
            $_SESSION['OCS']['writeServer'], array($key, $value));
    }

    /* ---------------------------------------------------------------------
     * Target resolution
     * ------------------------------------------------------------------- */

    /**
     * Resolve a target specification into a de-duplicated list of machine IDs.
     * $kind: computers | tags | groups ; $targets: array of ids / tag names.
     * Never returns group pseudo machines (DEVICEID like '_SYSTEMGROUP%').
     */
    public static function resolveTargets($kind, $targets) {
        if (!in_array($kind, self::TARGET_KINDS)) {
            throw new WingetJobException('Invalid target kind: ' . $kind);
        }
        if (!is_array($targets)) {
            $targets = array($targets);
        }
        $targets = array_values(array_filter(array_map('trim', $targets), function ($t) {
            return $t !== '';
        }));
        if (empty($targets)) {
            throw new WingetJobException('Empty target list', 29101);
        }

        // NB: LEFT(...) instead of LIKE to keep queries free of literal '%'
        // (they are sprintf-formatted by mysql2_query_secure).
        $machines = array();
        if ($kind == 'computers') {
            $ids = array();
            foreach ($targets as $t) {
                if (!ctype_digit((string)$t)) {
                    throw new WingetJobException('Invalid computer id: ' . $t);
                }
                $ids[] = (int)$t;
            }
            $chunks = array_chunk($ids, 500);
            foreach ($chunks as $chunk) {
                $sql = "SELECT ID FROM hardware
                         WHERE ID IN (" . implode(',', $chunk) . ")
                           AND LEFT(DEVICEID, 12) <> '_SYSTEMGROUP'";
                $res = mysql2_query_secure($sql, $_SESSION['OCS']['readServer']);
                while ($row = mysqli_fetch_row($res)) {
                    $machines[] = (int)$row[0];
                }
            }
        } elseif ($kind == 'tags') {
            $prepared = mysql2_prepare(
                "SELECT a.HARDWARE_ID FROM accountinfo a
                 JOIN hardware h ON h.ID = a.HARDWARE_ID
                 WHERE a.TAG IN", array(), $targets);
            $res = mysql2_query_secure(
                $prepared['SQL'] . " AND LEFT(h.DEVICEID, 12) <> '_SYSTEMGROUP'",
                $_SESSION['OCS']['readServer'], $prepared['ARG']);
            while ($row = mysqli_fetch_row($res)) {
                $machines[] = (int)$row[0];
            }
        } else { // groups
            $exists = mysqli_fetch_row(mysql2_query_secure(
                "SHOW TABLES LIKE 'group_cache'", $_SESSION['OCS']['readServer']));
            if (!$exists) {
                throw new WingetJobException('Group targeting requires the group_cache table (OCS groups feature)', 29102);
            }
            $prepared = mysql2_prepare(
                "SELECT gc.HARDWARE_ID FROM group_cache gc
                 JOIN hardware h ON h.ID = gc.HARDWARE_ID
                 WHERE gc.GROUP_ID IN", array(), $targets);
            $res = mysql2_query_secure(
                $prepared['SQL'] . " AND LEFT(h.DEVICEID, 12) <> '_SYSTEMGROUP'",
                $_SESSION['OCS']['readServer'], $prepared['ARG']);
            while ($row = mysqli_fetch_row($res)) {
                $machines[] = (int)$row[0];
            }
        }
        $machines = array_values(array_unique($machines));
        if (empty($machines)) {
            throw new WingetJobException('No machine matches the selected targets', 29103);
        }
        return $machines;
    }

    /**
     * Human-readable description of a job target. Never throws: a job whose
     * machines have been deleted since must not break the Jobs tab.
     */
    public static function describeTargets($kind, $targetsCsv, $labelsCsv = '', $limit = 3) {
        $targets = $targetsCsv === '' || $targetsCsv === null ? array() : explode(',', $targetsCsv);
        if ($kind == 'tags' || $kind == 'groups') {
            $labels = $labelsCsv === '' || $labelsCsv === null ? $targets : explode(',', $labelsCsv);
            return $kind . ': ' . implode(', ', $labels);
        }
        try {
            $machines = self::resolveTargets('computers', $targets);
        } catch (Exception $e) {
            return $kind . ': ' . implode(',', $targets);
        }
        $names = array();
        $chunks = array_chunk($machines, 500);
        foreach ($chunks as $chunk) {
            $res = mysql2_query_secure(
                "SELECT ID, NAME FROM hardware WHERE ID IN (" . implode(',', $chunk) . ")",
                $_SESSION['OCS']['readServer']);
            while ($row = mysqli_fetch_row($res)) {
                $names[$row[0]] = $row[1];
            }
        }
        $out = array();
        foreach ($machines as $m) {
            $out[] = isset($names[$m]) ? $names[$m] : ('#' . $m);
            if (count($out) >= $limit) {
                $out[] = '...';
                break;
            }
        }
        return implode(', ', $out);
    }

    /* ---------------------------------------------------------------------
     * Package settings (winget_pkg_settings)
     * ------------------------------------------------------------------- */

    public static function getPkgSettings($pkgId) {
        $res = mysql2_query_secure(
            "SELECT CLOSE_BEFORE_INSTALL, SCOPE, NOTIFY_USER FROM " . self::T_PKGSET . "
             WHERE PKG_ID = '%s'",
            $_SESSION['OCS']['readServer'], array($pkgId));
        if ($row = mysqli_fetch_assoc($res)) {
            return array(
                'close_before_install' => $row['CLOSE_BEFORE_INSTALL'],
                'scope' => $row['SCOPE'],
                'notify_user' => (int)$row['NOTIFY_USER'],
            );
        }
        return array(
            'close_before_install' => self::getSetting('default_close_before_install', ''),
            'scope' => self::getSetting('default_scope', 'machine'),
            'notify_user' => (int)self::getSetting('default_notify_user', '0'),
        );
    }

    public static function setPkgSettings($pkgId, $closeBeforeInstall, $scope, $notifyUser) {
        if (!preg_match('/^[\w.+~\/-]{1,255}$/', $pkgId)) {
            throw new WingetJobException('Invalid package id: ' . $pkgId, 29104);
        }
        if (!in_array($scope, array('machine', 'user'))) {
            $scope = 'machine';
        }
        $closeBeforeInstall = self::sanitizeProcessList($closeBeforeInstall);
        mysql2_query_secure(
            "INSERT INTO " . self::T_PKGSET . "
             (PKG_ID, CLOSE_BEFORE_INSTALL, SCOPE, NOTIFY_USER, UPDATED)
             VALUES ('%s','%s','%s','%s', NOW())
             ON DUPLICATE KEY UPDATE CLOSE_BEFORE_INSTALL = VALUES(CLOSE_BEFORE_INSTALL),
               SCOPE = VALUES(SCOPE), NOTIFY_USER = VALUES(NOTIFY_USER), UPDATED = NOW()",
            $_SESSION['OCS']['writeServer'],
            array($pkgId, $closeBeforeInstall, $scope, $notifyUser ? 1 : 0));
    }

    /**
     * Process list CSV used for -KillProcesses: no spaces, no quotes,
     * letters/digits/dots/dashes/underscores/commas only.
     */
    public static function sanitizeProcessList($csv) {
        $items = preg_split('/[,;]/', (string)$csv);
        $clean = array();
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (!preg_match('/^[\w.+-]+$/u', $item)) {
                throw new WingetJobException('Invalid process name: ' . $item, 29105);
            }
            $clean[] = $item;
        }
        return implode(',', $clean);
    }

    public static function sanitizePkgId($pkgId) {
        $pkgId = trim((string)$pkgId);
        if ($pkgId === '' || !preg_match('/^[\w.+~\/-]{1,255}$/', $pkgId)) {
            throw new WingetJobException('Invalid package id: ' . $pkgId, 29104);
        }
        return $pkgId;
    }

    /* ---------------------------------------------------------------------
     * Deployment package generation (standard OCS deployment, no core edits)
     * ------------------------------------------------------------------- */

    private static function downloadBaseDir() {
        $values = look_config_default_values(array('DOWNLOAD_PACK_DIR'));
        if (!empty($values['tvalue']['DOWNLOAD_PACK_DIR'])) {
            return rtrim($values['tvalue']['DOWNLOAD_PACK_DIR'], '/');
        }
        if (!defined('VARLIB_DIR')) {
            define('VARLIB_DIR', '/var/lib/ocsinventory-reports');
        }
        return rtrim(VARLIB_DIR, '/');
    }

    /**
     * Plugin root dir (works from the console context and from cron).
     */
    public static function pluginDir() {
        if (defined('EXT_DL_DIR')) {
            return rtrim(EXT_DL_DIR, '/') . '/winget_manager';
        }
        // lib/ -> ms_winget_manager/ -> plugin root
        return dirname(__DIR__) . '/..';
    }

    /**
     * Build an OCS deployment package. Returns array(FILEID, deploy_path).
     *
     * $package: array with keys:
     *   name, comment, command (EXECUTE) or path (STORE), files (local files to zip),
     *   notify_user (bool), notify_text (string, no double quotes)
     */
    /**
     * Package FILEIDs are timestamps; if several jobs are created within the
     * same second (e.g. schedule batches), bump until the id is unused.
     */
    private static function uniqueFileId() {
        $fileId = time();
        while (true) {
            $exists = mysqli_fetch_row(mysql2_query_secure(
                "SELECT FILEID FROM download_available WHERE FILEID = " . (int)$fileId,
                $_SESSION['OCS']['readServer']));
            if (!$exists) {
                return $fileId;
            }
            $fileId++;
        }
    }

    private static function buildPackage($package) {
        if (!class_exists('ZipArchive')) {
            throw new WingetJobException('PHP zip extension is required on the console server', 29106);
        }

        $values = look_config_default_values(array('DOWNLOAD_URI_INFO', 'DOWNLOAD_URI_FRAG'));
        $infoLoc = isset($values['tvalue']['DOWNLOAD_URI_INFO']) ? $values['tvalue']['DOWNLOAD_URI_INFO'] : null;
        $packLoc = isset($values['tvalue']['DOWNLOAD_URI_FRAG']) ? $values['tvalue']['DOWNLOAD_URI_FRAG'] : null;
        if (empty($infoLoc) || empty($packLoc)) {
            throw new WingetJobException('DOWNLOAD_URI_INFO / DOWNLOAD_URI_FRAG are not configured (Deployment config missing)', 29107);
        }

        $timestamp = self::uniqueFileId();
        $downloadPath = self::downloadBaseDir() . '/download/' . $timestamp;
        if (!is_dir($downloadPath) && !@mkdir($downloadPath, 0750, true)) {
            throw new WingetJobException('Cannot create package dir: ' . $downloadPath, 29108);
        }

        // Zip the payload
        $zipPath = $downloadPath . '/build.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new WingetJobException('Cannot create zip: ' . $zipPath, 29108);
        }
        foreach ($package['files'] as $localPath => $zipName) {
            if (!file_exists($localPath)) {
                $zip->close();
                throw new WingetJobException('Package payload missing: ' . $localPath, 29109);
            }
            $zip->addFile($localPath, $zipName);
        }
        $zip->close();

        $digest = md5_file($zipPath);
        $size = filesize($zipPath);
        $frags = 1; // winget_manager payloads are tiny; one fragment is enough

        // Fragment <timestamp>-1
        if (!@copy($zipPath, $downloadPath . '/' . $timestamp . '-1')) {
            throw new WingetJobException('Cannot write package fragment', 29108);
        }
        unlink($zipPath);

        // Make sure the web server can read the package even when this runs
        // from CLI/cron as root (root:root 0750 would 403 every fragment
        // download). Best effort: no-op when permissions already allow it.
        @chmod($downloadPath, 0755);
        @chmod($downloadPath . '/' . $timestamp . '-1', 0644);

        // info file
        $info = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $info .= '<DOWNLOAD ID="' . $timestamp . '" '
               . 'PRI="' . (int)self::getSetting('package_priority', '5') . '" '
               . 'ACT="' . $package['act'] . '" '
               . 'DIGEST="' . $digest . '" '
               . 'PROTO="HTTP" '
               . 'FRAGS="' . $frags . '" '
               . 'DIGEST_ALGO="MD5" '
               . 'DIGEST_ENCODE="Hexa" ';
        if ($package['act'] == 'STORE') {
            $info .= 'PATH="' . $package['path'] . '" ';
        } else {
            $info .= 'COMMAND="' . $package['command'] . '" ';
        }
        $notifyText = isset($package['notify_text']) ? str_replace('"', "'", $package['notify_text']) : '';
        $info .= 'NOTIFY_USER="' . (!empty($package['notify_user']) ? 1 : 0) . '" '
               . 'NOTIFY_TEXT="' . $notifyText . '" '
               . 'NOTIFY_COUNTDOWN="' . (!empty($package['notify_user']) ? 60 : '') . '" '
               . 'NOTIFY_CAN_ABORT="0" '
               . 'NOTIFY_CAN_DELAY="0" '
               . 'NEED_DONE_ACTION="0" '
               . 'NEED_DONE_ACTION_TEXT="" '
               . 'GARDEFOU="rien" />' . "\n";
        file_put_contents($downloadPath . '/info', $info);

        // download_available
        mysql2_query_secure(
            "DELETE FROM download_available WHERE FILEID = '%s'",
            $_SESSION['OCS']['writeServer'], array($timestamp));
        mysql2_query_secure(
            "INSERT INTO download_available (FILEID, NAME, PRIORITY, FRAGMENTS, SIZE, OSNAME, COMMENT)
             VALUES ('%s','%s','%s','%s','%s','WINDOWS','%s')",
            $_SESSION['OCS']['writeServer'],
            array($timestamp, $package['name'], (int)self::getSetting('package_priority', '5'),
                  $frags, $size, $package['comment']));

        // download_enable (activation)
        mysql2_query_secure(
            "INSERT INTO download_enable (FILEID, INFO_LOC, PACK_LOC, CERT_FILE, CERT_PATH)
             VALUES ('%s','%s','%s','INSTALL_PATH/cacert.pem','INSTALL_PATH')",
            $_SESSION['OCS']['writeServer'], array($timestamp, $infoLoc, $packLoc));
        $enableId = mysqli_insert_id($_SESSION['OCS']['writeServer']);

        return array('fileid' => $timestamp, 'path' => $downloadPath, 'enable_id' => $enableId);
    }

    /**
     * Affect an activated package to machines (devices rows).
     * devices.IVALUE = download_enable.ID (NOT the FILEID).
     */
    private static function affectPackage($enableId, $machines) {
        foreach (array_chunk($machines, 500) as $chunk) {
            $ids = implode(',', $chunk);
            mysql2_query_secure(
                "INSERT INTO devices (HARDWARE_ID, NAME, IVALUE, TVALUE)
                 SELECT ID, 'DOWNLOAD', " . (int)$enableId . ", NULL
                 FROM hardware WHERE ID IN (" . $ids . ")",
                $_SESSION['OCS']['writeServer']);
        }
    }

    /* ---------------------------------------------------------------------
     * Job creation - the single entry point used by all GUI actions + cron
     * ------------------------------------------------------------------- */

    /**
     * $opts:
     *  type          upgrade_all | install | upgrade_pkg
     *  pkg_id        (install / upgrade_pkg)
     *  target_kind   computers | tags | groups
     *  targets       array
     *  scope         machine | user (optional, per-deployment override)
     *  notify_user   bool (optional)
     *  kill_processes CSV (optional, overrides pkg settings)
     *  created_by    string
     *  comment       string (optional)
     * @return int job id
     */
    public static function createJob($opts) {
        $type = isset($opts['type']) ? $opts['type'] : '';
        if (!in_array($type, self::JOB_TYPES)) {
            throw new WingetJobException('Invalid job type: ' . $type);
        }
        $pkgId = null;
        if ($type == 'install' || $type == 'upgrade_pkg') {
            $pkgId = self::sanitizePkgId(isset($opts['pkg_id']) ? $opts['pkg_id'] : '');
        }
        $kind = isset($opts['target_kind']) ? $opts['target_kind'] : 'computers';
        $targets = isset($opts['targets']) ? $opts['targets'] : array();
        $machines = self::resolveTargets($kind, $targets);
        $createdBy = isset($opts['created_by']) ? substr((string)$opts['created_by'], 0, 64) : 'unknown';
        $comment = isset($opts['comment']) ? substr((string)$opts['comment'], 0, 255) : '';

        // Per-package settings + overrides
        $settings = $pkgId ? self::getPkgSettings($pkgId) : array(
            'close_before_install' => '', 'scope' => 'machine', 'notify_user' => 0);
        $scope = !empty($opts['scope']) ? $opts['scope'] : $settings['scope'];
        if (!in_array($scope, array('machine', 'user'))) {
            $scope = 'machine';
        }
        $kill = isset($opts['kill_processes'])
            ? self::sanitizeProcessList($opts['kill_processes'])
            : $settings['close_before_install'];
        $notify = array_key_exists('notify_user', $opts)
            ? (int)(bool)$opts['notify_user']
            : (int)(bool)$settings['notify_user'];

        // 1) job row. TARGETS always holds the resolved machine IDs so that
        // result tracking (refreshJob) works for every target kind; the
        // original tag / group / id spec is kept in TARGET_LABELS for display.
        mysql2_query_secure(
            "INSERT INTO " . self::T_JOBS . "
             (TYPE, PKG_ID, TARGET_KIND, TARGETS, TARGET_LABELS, STATUS, CREATED_BY, CREATED)
             VALUES ('%s','%s','%s','%s','%s','queued','%s',NOW())",
            $_SESSION['OCS']['writeServer'],
            array($type, $pkgId, $kind, implode(',', $machines), implode(',', $targets), $createdBy));
        $jobId = mysqli_insert_id($_SESSION['OCS']['writeServer']);

        try {
            // 2) deployment package
            $updater = self::pluginDir() . '/deploy/winget_updater.ps1';
            $cmd = 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File winget_updater.ps1'
                 . ' -Mode ' . $type
                 . ($pkgId ? ' -PkgId ' . escapeshellarg_cmd($pkgId) : '')
                 . ' -Scope ' . $scope
                 . ($kill !== '' ? ' -KillProcesses ' . escapeshellarg_cmd($kill) : '')
                 . ' -Notify ' . $notify
                 . ' -JobId ' . $jobId;
            $pkg = self::buildPackage(array(
                'name' => 'winget_manager job #' . $jobId . ' (' . $type . ')',
                'comment' => $comment !== '' ? $comment : ('winget_manager ' . $type),
                'act' => 'EXECUTE',
                'command' => $cmd,
                'files' => array($updater => 'winget_updater.ps1'),
                'notify_user' => $notify,
                'notify_text' => $pkgId ? ' winget package update: ' . $pkgId : ' winget update',
            ));

            // 3) affect machines
            self::affectPackage($pkg['enable_id'], $machines);

            // 4) job -> deployed
            mysql2_query_secure(
                "UPDATE " . self::T_JOBS . " SET STATUS = 'deployed', DEPLOY_ID = '%s'
                 WHERE ID = '%s'",
                $_SESSION['OCS']['writeServer'], array($pkg['fileid'], $jobId));
        } catch (Exception $e) {
            mysql2_query_secure(
                "UPDATE " . self::T_JOBS . " SET STATUS = 'failed', FINISHED = NOW(),
                 RESULT_SUMMARY = '%s' WHERE ID = '%s'",
                $_SESSION['OCS']['writeServer'],
                array(json_encode(array('error' => $e->getMessage())), $jobId));
            if ($e instanceof WingetJobException) {
                throw $e;
            }
            throw new WingetJobException($e->getMessage());
        }

        // Invalidate OCS download cache if present (best effort)
        unset($_SESSION['OCS']['DATA_CACHE']['LIST_PACK']);

        return $jobId;
    }

    /* ---------------------------------------------------------------------
     * Result tracking
     * ------------------------------------------------------------------- */

    /**
     * Poll devices rows for every active job; update STATUS + RESULT_SUMMARY.
     * Terminal when all machines reported, or after job_timeout_days.
     */
    public static function refreshJobs() {
        $timeoutDays = (int)self::getSetting('job_timeout_days', '14');
        $res = mysql2_query_secure(
            "SELECT ID, DEPLOY_ID, TARGET_KIND, TARGETS, STATUS, CREATED
             FROM " . self::T_JOBS . "
             WHERE STATUS IN ('" . implode("','", self::ACTIVE_STATUSES) . "')",
            $_SESSION['OCS']['readServer']);
        $jobs = array();
        while ($row = mysqli_fetch_assoc($res)) {
            $jobs[] = $row;
        }
        foreach ($jobs as $job) {
            self::refreshJob($job, $timeoutDays);
        }
    }

    private static function refreshJob($job, $timeoutDays) {
        $machines = array_filter(explode(',', $job['TARGETS']), function ($m) {
            return ctype_digit((string)$m);
        });
        if (empty($machines) || empty($job['DEPLOY_ID'])) {
            return;
        }
        $counts = array('success' => 0, 'failed' => 0, 'pending' => 0);
        $codes = array();
        foreach (array_chunk($machines, 500) as $chunk) {
            $ids = implode(',', array_map('intval', $chunk));
            $sql = "SELECT d.HARDWARE_ID, d.TVALUE
                    FROM devices d
                    JOIN download_enable e ON e.ID = d.IVALUE AND e.FILEID = " . (int)$job['DEPLOY_ID'] . "
                    WHERE d.NAME = 'DOWNLOAD' AND d.HARDWARE_ID IN (" . $ids . ")";
            $r = mysql2_query_secure($sql, $_SESSION['OCS']['readServer']);
            $seen = array();
            while ($row = mysqli_fetch_assoc($r)) {
                $seen[(int)$row['HARDWARE_ID']] = $row['TVALUE'];
            }
            foreach ($chunk as $mid) {
                $tv = isset($seen[$mid]) ? $seen[$mid] : null;
                if ($tv === null || $tv === '') {
                    $counts['pending']++;
                } elseif ($tv == 'SUCCESS' || $tv == 'SUCCESS_ALREADY_SETUP') {
                    $counts['success']++;
                    $codes[$tv] = (isset($codes[$tv]) ? $codes[$tv] : 0) + 1;
                } else {
                    $counts['failed']++;
                    $codes[$tv] = (isset($codes[$tv]) ? $codes[$tv] : 0) + 1;
                }
            }
        }
        $total = count($machines);
        $summary = array(
            'machines' => $total,
            'success' => $counts['success'],
            'failed' => $counts['failed'],
            'pending' => $counts['pending'],
            'codes' => $codes,
            'timeout' => false,
        );

        $old = strtotime($job['CREATED']);
        $timedOut = (time() - $old) > ($timeoutDays * 86400);
        if ($counts['pending'] == 0) {
            $status = $counts['failed'] == 0 ? 'done'
                : ($counts['success'] > 0 ? 'partial' : 'failed');
        } elseif ($timedOut) {
            $status = $counts['success'] > 0 ? 'partial' : 'failed';
            $summary['timeout'] = true;
        } elseif ($counts['success'] + $counts['failed'] > 0) {
            $status = 'running';
        } else {
            $status = $job['STATUS'] == 'queued' ? 'queued' : 'deployed';
        }

        $set = "STATUS = '" . $status . "', RESULT_SUMMARY = '%s'";
        $args = array(json_encode($summary));
        if (in_array($status, self::FINAL_STATUSES)) {
            $set .= ", FINISHED = NOW()";
        }
        mysql2_query_secure(
            "UPDATE " . self::T_JOBS . " SET " . $set . " WHERE ID = '%s'",
            $_SESSION['OCS']['writeServer'], array_merge($args, array($job['ID'])));
    }

    /**
     * Refresh one job by id (used by the Jobs page detail view).
     */
    public static function refreshJobById($jobId) {
        $res = mysql2_query_secure(
            "SELECT ID, DEPLOY_ID, TARGET_KIND, TARGETS, STATUS, CREATED
             FROM " . self::T_JOBS . " WHERE ID = '%s'",
            $_SESSION['OCS']['readServer'], array((int)$jobId));
        if ($job = mysqli_fetch_assoc($res)) {
            self::refreshJob($job, (int)self::getSetting('job_timeout_days', '14'));
        }
    }

    /**
     * Last job for a machine (computer detail page).
     */
    public static function lastJobForMachine($machineId) {
        $res = mysql2_query_secure(
            "SELECT j.* FROM " . self::T_JOBS . " j
             WHERE j.TARGET_KIND = 'computers'
               AND FIND_IN_SET('%s', j.TARGETS)
             ORDER BY j.ID DESC LIMIT 1",
            $_SESSION['OCS']['readServer'], array((int)$machineId));
        return mysqli_fetch_assoc($res);
    }

    public static function cancelJob($jobId) {
        $jobId = (int)$jobId;
        $res = mysql2_query_secure(
            "SELECT * FROM " . self::T_JOBS . " WHERE ID = '%s'",
            $_SESSION['OCS']['readServer'], array($jobId));
        $job = mysqli_fetch_assoc($res);
        if (!$job) {
            throw new WingetJobException('Job not found: ' . $jobId, 29110);
        }
        if (!in_array($job['STATUS'], self::ACTIVE_STATUSES)) {
            throw new WingetJobException('Only queued/deployed/running jobs can be cancelled', 29111);
        }
        if (!empty($job['DEPLOY_ID'])) {
            mysql2_query_secure(
                "DELETE FROM devices
                 WHERE NAME = 'DOWNLOAD'
                   AND IVALUE IN (SELECT ID FROM download_enable WHERE FILEID = '%s')",
                $_SESSION['OCS']['writeServer'], array($job['DEPLOY_ID']));
        }
        mysql2_query_secure(
            "UPDATE " . self::T_JOBS . " SET STATUS = 'cancelled', FINISHED = NOW()
             WHERE ID = '%s'",
            $_SESSION['OCS']['writeServer'], array($jobId));
    }

    /* ---------------------------------------------------------------------
     * Pruning + catalog
     * ------------------------------------------------------------------- */

    /**
     * Remove finished jobs' deployment packages and rows older than prune_days.
     */
    public static function prunePackages() {
        $days = (int)self::getSetting('prune_days', '60');
        $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);

        $res = mysql2_query_secure(
            "SELECT ID, DEPLOY_ID FROM " . self::T_JOBS . "
             WHERE DEPLOY_ID IS NOT NULL
               AND CREATED < '%s'
               AND STATUS IN ('" . implode("','", self::FINAL_STATUSES) . "')",
            $_SESSION['OCS']['readServer'], array($cutoff));
        $removed = 0;
        while ($job = mysqli_fetch_assoc($res)) {
            self::dropPackage($job['DEPLOY_ID']);
            $removed++;
        }

        // Drop winget_jobs history rows beyond retention
        mysql2_query_secure(
            "DELETE FROM " . self::T_JOBS . " WHERE CREATED < '%s'
             AND STATUS IN ('" . implode("','", self::FINAL_STATUSES) . "')",
            $_SESSION['OCS']['writeServer'], array($cutoff));
        return $removed;
    }

    /**
     * Delete one deployment package (files + download_* rows + devices rows).
     */
    private static function dropPackage($fileId) {
        $fileId = (int)$fileId;
        // devices rows first (they reference download_enable.ID)
        mysql2_query_secure(
            "DELETE FROM devices WHERE NAME = 'DOWNLOAD'
             AND IVALUE IN (SELECT ID FROM download_enable WHERE FILEID = '%s')",
            $_SESSION['OCS']['writeServer'], array($fileId));
        mysql2_query_secure(
            "DELETE FROM download_enable WHERE FILEID = '%s'",
            $_SESSION['OCS']['writeServer'], array($fileId));
        mysql2_query_secure(
            "DELETE FROM download_available WHERE FILEID = '%s'",
            $_SESSION['OCS']['writeServer'], array($fileId));
        mysql2_query_secure(
            "DELETE FROM download_history WHERE PKG_ID = '%s'",
            $_SESSION['OCS']['writeServer'], array($fileId));

        // package files
        $dir = self::downloadBaseDir() . '/download/' . $fileId;
        if (is_dir($dir)) {
            self::rrmdir($dir);
        }
    }

    private static function rrmdir($dir) {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $item) {
            if ($item == '.' || $item == '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Rebuild the cached catalog from collected inventories
     * (union of installed packages and pending updates). No network access.
     */
    public static function refreshCatalog() {
        mysql2_query_secure(
            "INSERT INTO " . self::T_CATALOG . " (PKG_ID, NAME, LAST_KNOWN_VERSION, SOURCE, UPDATED)
             SELECT p.PKG_ID, MAX(p.NAME), MAX(p.VERSION), 'winget', NOW()
             FROM " . self::T_PACKAGES . " p
             GROUP BY p.PKG_ID
             ON DUPLICATE KEY UPDATE NAME = VALUES(NAME),
               LAST_KNOWN_VERSION = VALUES(LAST_KNOWN_VERSION), UPDATED = NOW()",
            $_SESSION['OCS']['writeServer']);
        mysql2_query_secure(
            "INSERT INTO " . self::T_CATALOG . " (PKG_ID, NAME, LAST_KNOWN_VERSION, SOURCE, UPDATED)
             SELECT u.PKG_ID, MAX(u.NAME), MAX(u.AVAILABLE_VERSION), 'winget', NOW()
             FROM " . self::T_UPDATES . " u
             GROUP BY u.PKG_ID
             ON DUPLICATE KEY UPDATE NAME = VALUES(NAME), UPDATED = NOW()",
            $_SESSION['OCS']['writeServer']);
    }

    /**
     * Build (but do not affect) the STORE package that drops the collector
     * plugin into the agent Plugins folder. Returns the FILEID so the admin
     * can activate/affect it from the standard Teledeploy UI.
     */
    public static function buildCollectorPackage() {
        $values = look_config_default_values(array('DOWNLOAD_URI_INFO', 'DOWNLOAD_URI_FRAG'));
        if (empty($values['tvalue']['DOWNLOAD_URI_INFO']) || empty($values['tvalue']['DOWNLOAD_URI_FRAG'])) {
            throw new WingetJobException('DOWNLOAD_URI_INFO / DOWNLOAD_URI_FRAG are not configured (Deployment config missing)', 29107);
        }
        $collector = self::pluginDir() . '/agent/winget_inventory.ps1';
        if (!file_exists($collector)) {
            throw new WingetJobException('Collector script missing: ' . $collector, 29109);
        }
        $timestamp = self::uniqueFileId();
        $downloadPath = self::downloadBaseDir() . '/download/' . $timestamp;
        if (!is_dir($downloadPath) && !@mkdir($downloadPath, 0750, true)) {
            throw new WingetJobException('Cannot create package dir: ' . $downloadPath, 29108);
        }
        $zipPath = $downloadPath . '/build.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new WingetJobException('Cannot create zip: ' . $zipPath, 29108);
        }
        $zip->addFile($collector, 'winget_inventory.ps1');
        $zip->close();

        $digest = md5_file($zipPath);
        $size = filesize($zipPath);
        copy($zipPath, $downloadPath . '/' . $timestamp . '-1');
        unlink($zipPath);

        // see buildPackage(): keep the package readable for the web server
        @chmod($downloadPath, 0755);
        @chmod($downloadPath . '/' . $timestamp . '-1', 0644);

        // The Windows agent replaces INSTALL_PATH with its actual install
        // folder (Package.cpp), so the collector always lands in the Plugins
        // folder of the agent that executes the package - regardless of the
        // agent's install location.
        $pluginsPath = str_replace('"', '',
            (string)self::getSetting('collector_plugins_path', 'INSTALL_PATH\\Plugins'));

        $info = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
              . '<DOWNLOAD ID="' . $timestamp . '" '
              . 'PRI="' . (int)self::getSetting('package_priority', '5') . '" '
              . 'ACT="STORE" '
              . 'DIGEST="' . $digest . '" '
              . 'PROTO="HTTP" '
              . 'FRAGS="1" '
              . 'DIGEST_ALGO="MD5" '
              . 'DIGEST_ENCODE="Hexa" '
              . 'PATH="' . $pluginsPath . '" '
              . 'NOTIFY_USER="0" NOTIFY_TEXT="" NOTIFY_COUNTDOWN="" '
              . 'NOTIFY_CAN_ABORT="0" NOTIFY_CAN_DELAY="0" '
              . 'NEED_DONE_ACTION="0" NEED_DONE_ACTION_TEXT="" '
              . 'GARDEFOU="rien" />' . "\n";
        file_put_contents($downloadPath . '/info', $info);

        mysql2_query_secure(
            "DELETE FROM download_available WHERE FILEID = '%s'",
            $_SESSION['OCS']['writeServer'], array($timestamp));
        mysql2_query_secure(
            "INSERT INTO download_available (FILEID, NAME, PRIORITY, FRAGMENTS, SIZE, OSNAME, COMMENT)
             VALUES ('%s','%s','%s','1','%s','WINDOWS','%s')",
            $_SESSION['OCS']['writeServer'],
            array($timestamp, 'WinGet Manager - collector plugin',
                  (int)self::getSetting('package_priority', '5'), $size,
                  'Installs winget_inventory.ps1 into the agent Plugins folder'));

        // invalidate the Teledeploy package list cache (same as the core
        // PackageBuilder does), so the package shows up immediately
        unset($_SESSION['OCS']['DATA_CACHE']['LIST_PACK']);
        unset($_SESSION['OCS']['NUM_ROW']['LIST_PACK']);
        return $timestamp;
    }
}

/**
 * escapeshellarg-like helper that does not depend on the OS (values are also
 * validated by sanitize*() before they get here; this is defense in depth).
 */
function escapeshellarg_cmd($value) {
    return str_replace(array(' ', '"', "'", ';', '&', '|', '<', '>'), '', (string)$value);
}
