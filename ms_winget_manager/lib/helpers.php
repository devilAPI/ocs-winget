<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 Shared GUI helpers: tabs, urls, pagination, fleet classification SQL.
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');

/**
 * URL of this plugin page (PAG_INDEX is 'function' in OCS 2.x).
 */
function winget_url($params = array()) {
    $url = $_SERVER['PHP_SELF'] . '?' . PAG_INDEX . '=ms_winget_manager';
    foreach ($params as $k => $v) {
        $url .= '&' . urlencode($k) . '=' . urlencode($v);
    }
    return $url;
}

/**
 * Tabs of the plugin page. $active is the tab id.
 */
function winget_tabs($active) {
    $tabs = array(
        'dashboard' => 29002,
        'computers'  => 29003,
        'catalog'    => 29004,
        'automation' => 29005,
        'jobs'       => 29006,
        'settings'   => 29007,
    );
    echo '<ul class="nav nav-tabs" style="margin-bottom:15px;">';
    foreach ($tabs as $id => $code) {
        $cls = ($id == $active) ? ' class="active"' : '';
        echo '<li' . $cls . '><a href="' . winget_url(array('function' => 'ms_winget_manager', 'tab' => $id)) . '">'
           . htmlspecialchars(winget_g($code)) . '</a></li>';
    }
    echo '</ul>';
}

/**
 * Translation helper: numeric code -> string (plugin codes 29000-29299).
 */
function winget_g($code, $default = '') {
    global $l;
    if (!is_object($l) || !method_exists($l, 'g')) {
        // CLI cron context: no language object
        return $default !== '' ? $default : (string)$code;
    }
    $txt = $l->g($code);
    if ($txt == $code && $default !== '') {
        return $default;
    }
    return $txt;
}

/**
 * SQL fragment: real machines only (no group pseudo machines).
 */
function winget_machine_filter($alias = 'h') {
    return " LEFT(" . $alias . ".DEVICEID, 12) <> '_SYSTEMGROUP' ";
}

/**
 * Classification CASE for one machine:
 *  missing | uptodate | nodata  (stale = winget_status.LAST_SEEN older than stale_days)
 */
function winget_status_case($staleDays) {
    $stale = (int)$staleDays;
    return "CASE
        WHEN ws.SUPPORTED = 1
             AND (ws.LAST_SEEN IS NULL OR ws.LAST_SEEN >= NOW() - INTERVAL " . $stale . " DAY)
             AND (SELECT COUNT(*) FROM winget_updates u WHERE u.HARDWARE_ID = h.ID) > 0
            THEN 'missing'
        WHEN ws.SUPPORTED = 1
             AND (ws.LAST_SEEN IS NULL OR ws.LAST_SEEN >= NOW() - INTERVAL " . $stale . " DAY)
            THEN 'uptodate'
        ELSE 'nodata'
    END";
}

/**
 * All distinct TAGs (accountinfo) for the tag pickers.
 */
function winget_all_tags() {
    $tags = array();
    $res = mysql2_query_secure(
        "SELECT DISTINCT a.TAG FROM accountinfo a
         JOIN hardware h ON h.ID = a.HARDWARE_ID
         WHERE " . winget_machine_filter() . " AND a.TAG IS NOT NULL AND a.TAG <> ''
         ORDER BY a.TAG",
        $_SESSION['OCS']['readServer']);
    while ($row = mysqli_fetch_row($res)) {
        $tags[] = $row[0];
    }
    return $tags;
}

/**
 * Small pager for our custom tables.
 */
function winget_pagination($total, $perPage, $currentPage, $extraParams = array()) {
    if ($total <= $perPage) {
        return '';
    }
    $pages = (int)ceil($total / $perPage);
    $html = '<div style="margin-top:10px;"><ul class="pagination">';
    for ($i = 1; $i <= $pages; $i++) {
        if ($i > 1 && $i < $pages && abs($i - $currentPage) > 3) {
            if (abs($i - $currentPage) == 4) {
                $html .= '<li class="disabled"><a>...</a></li>';
            }
            continue;
        }
        $cls = ($i == $currentPage) ? ' class="active"' : '';
        $params = array_merge($extraParams, array('page' => $i));
        $html .= '<li' . $cls . '><a href="' . winget_url($params) . '">' . $i . '</a></li>';
    }
    $html .= '</ul></div>';
    return $html;
}

/**
 * OCS runs all request input through strip_tags_array() which html-encodes
 * values (ENT_QUOTES, no double encode). Decode before using them in SQL or
 * comparisons with raw database values.
 */
function winget_in($value) {
    if (is_array($value)) {
        return array_map('winget_in', $value);
    }
    return html_entity_decode((string)$value, ENT_QUOTES);
}

/**
 * Read a CSV request field as a clean array.
 */
function winget_csv_input($value) {
    $value = winget_in($value);
    if (!is_string($value)) {
        return array();
    }
    $items = explode(',', $value);
    $out = array();
    foreach ($items as $item) {
        $item = trim($item);
        if ($item !== '') {
            $out[] = $item;
        }
    }
    return $out;
}

/**
 * Human label for a job status.
 */
function winget_job_status_label($status) {
    $map = array(
        'queued'    => 29120,
        'deployed'  => 29121,
        'running'   => 29122,
        'done'      => 29123,
        'partial'   => 29124,
        'failed'    => 29125,
        'cancelled' => 29126,
    );
    return isset($map[$status]) ? winget_g($map[$status], $status) : $status;
}

/**
 * Bootstrap label class for a status.
 */
function winget_status_badge($status) {
    $map = array(
        'queued'    => 'label-default',
        'deployed'  => 'label-info',
        'running'   => 'label-primary',
        'done'      => 'label-success',
        'partial'   => 'label-warning',
        'failed'    => 'label-danger',
        'cancelled' => 'label-default',
    );
    $cls = isset($map[$status]) ? $map[$status] : 'label-default';
    return '<span class="label ' . $cls . '">' . htmlspecialchars(winget_job_status_label($status)) . '</span>';
}

/**
 * Result summary line for a job.
 */
function winget_job_summary($job) {
    if (empty($job['RESULT_SUMMARY'])) {
        return '';
    }
    $s = json_decode($job['RESULT_SUMMARY'], true);
    if (!is_array($s)) {
        return '';
    }
    $line = winget_g(29130, 'Machines') . ': ' . (int)@$s['machines']
          . ' | ' . winget_g(29131, 'Success') . ': ' . (int)@$s['success']
          . ' | ' . winget_g(29132, 'Failed') . ': ' . (int)@$s['failed']
          . ' | ' . winget_g(29133, 'Pending') . ': ' . (int)@$s['pending'];
    if (!empty($s['timeout'])) {
        $line .= ' (' . winget_g(29134, 'timed out') . ')';
    }
    return $line;
}

/**
 * Formatted confirmation / question box.
 */
function winget_confirm_box($title, $bodyHtml, $hiddenFields, $action, $confirmLabel) {
    echo '<div class="panel panel-warning">';
    echo '<div class="panel-heading"><b>' . htmlspecialchars($title) . '</b></div>';
    echo '<div class="panel-body">';
    echo $bodyHtml;
    // open_form() carries the CSRF token OCS requires on every POST
    echo open_form('winget_confirm');
    echo '<input type="hidden" name="action" value="' . htmlspecialchars($action) . '">';
    echo '<input type="hidden" name="confirm" value="1">';
    foreach ($hiddenFields as $name => $value) {
        echo '<input type="hidden" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars($value) . '">';
    }
    echo '<button type="submit" class="btn btn-warning">' . htmlspecialchars($confirmLabel) . '</button> ';
    echo '<a class="btn btn-default" href="' . winget_url(array('function' => 'ms_winget_manager', 'tab' => 'jobs')) . '">' . htmlspecialchars(winget_g(29135, 'Cancel')) . '</a>';
    echo close_form();
    echo '</div></div>';
}

/**
 * Exception to user message.
 */
function winget_error_message($e) {
    global $l;
    if ($e instanceof WingetJobException && $e->langCode !== null) {
        return winget_g($e->langCode, $e->getMessage());
    }
    return $e->getMessage();
}
