<?php
/*
====================================================================================
 winget_manager - Automation tab
 Server-side "upgrade all" schedules (daily / weekly / monthly + weekday/time),
 evaluated by cron_winget.php. "Run now" uses the exact same job-engine call
 as the cron pass (lib/schedules.php).
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');
global $protectedGet, $protectedPost;

$editId = isset($protectedGet['edit']) ? (int)$protectedGet['edit'] : 0;
$edit = null;
if ($editId > 0) {
    $edit = mysqli_fetch_assoc(mysql2_query_secure(
        "SELECT * FROM winget_schedules WHERE ID = '%s'",
        $_SESSION['OCS']['readServer'], array($editId)));
}
$allTags = winget_all_tags();
$weekdays = array(29600, 29601, 29602, 29603, 29604, 29605, 29606); // sunday..saturday

// ------------------------------------------------------------------ list
$res = mysql2_query_secure(
    "SELECT s.*, j.STATUS AS job_status
     FROM winget_schedules s
     LEFT JOIN winget_jobs j ON j.ID = s.LAST_JOB_ID
     ORDER BY s.NAME", $_SESSION['OCS']['readServer']);
echo '<table class="table table-striped table-condensed">';
echo '<thead><tr>'
    . '<th>' . winget_g(29610, 'Name') . '</th>'
    . '<th>' . winget_g(29408, 'Tag') . '</th>'
    . '<th>' . winget_g(29611, 'Interval') . '</th>'
    . '<th>' . winget_g(29612, 'Next run') . '</th>'
    . '<th>' . winget_g(29613, 'Last run') . '</th>'
    . '<th>' . winget_g(29614, 'Last job') . '</th>'
    . '<th>' . winget_g(29615, 'Enabled') . '</th>'
    . '<th></th>'
    . '</tr></thead><tbody>';
while ($row = mysqli_fetch_assoc($res)) {
    echo '<tr>'
        . '<td>' . htmlspecialchars($row['NAME']) . '</td>'
        . '<td>' . htmlspecialchars($row['TAGS'] !== '' ? $row['TAGS'] : '*') . '</td>'
        . '<td>' . htmlspecialchars($row['INTERVAL'] . ($row['INTERVAL'] == 'weekly' ? ' / ' . winget_g($weekdays[(int)$row['WEEKDAY']]) : ($row['INTERVAL'] == 'monthly' ? ' / ' . (int)$row['DAY_OF_MONTH'] . '.' : '')) . ' ' . substr($row['TIME'], 0, 5)) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['NEXT_RUN']) . '</td>'
        . '<td>' . htmlspecialchars((string)$row['LAST_RUN']) . '</td>'
        . '<td>' . ($row['LAST_JOB_ID'] ? ('#' . (int)$row['LAST_JOB_ID'] . ' ' . winget_status_badge($row['job_status'])) : '') . '</td>'
        . '<td>' . ((int)$row['ENABLED'] ? '<span class="label label-success">' . winget_g(29616, 'on') . '</span>' : '<span class="label label-default">' . winget_g(29617, 'off') . '</span>') . '</td>'
        . '<td>'
        . open_form('winget_schedrun' . (int)$row['ID'], '', 'style="display:inline"')
        . '<input type="hidden" name="action" value="schedule_runnow">'
        . '<input type="hidden" name="schedule_id" value="' . (int)$row['ID'] . '">'
        . '<button type="submit" class="btn btn-xs btn-primary">' . htmlspecialchars(winget_g(29618, 'Run now')) . '</button>' . close_form() . ' '
        . open_form('winget_schedtog' . (int)$row['ID'], '', 'style="display:inline"')
        . '<input type="hidden" name="action" value="schedule_toggle">'
        . '<input type="hidden" name="schedule_id" value="' . (int)$row['ID'] . '">'
        . '<button type="submit" class="btn btn-xs btn-default">' . htmlspecialchars(((int)$row['ENABLED'] ? winget_g(29619, 'Disable') : winget_g(29620, 'Enable'))) . '</button>' . close_form() . ' '
        . '<a class="btn btn-xs btn-default" href="' . winget_url(array('tab' => 'automation', 'edit' => (int)$row['ID'])) . '">' . htmlspecialchars(winget_g(29621, 'Edit')) . '</a> '
        . open_form('winget_scheddel' . (int)$row['ID'], '', 'style="display:inline" onsubmit="return confirm(\'' . htmlspecialchars(winget_g(29622, 'Delete this schedule?')) . '\')"')
        . '<input type="hidden" name="action" value="schedule_delete">'
        . '<input type="hidden" name="schedule_id" value="' . (int)$row['ID'] . '">'
        . '<button type="submit" class="btn btn-xs btn-danger">' . htmlspecialchars(winget_g(29623, 'Delete')) . '</button>' . close_form()
        . '</td></tr>';
}
echo '</tbody></table>';
if (mysqli_num_rows($res) == 0) {
    echo '<p>' . winget_g(29624, 'No schedule defined yet.') . '</p>';
}

// ------------------------------------------------------------------ form
$tags = $edit ? winget_csv_input((string)$edit['TAGS']) : array();
?>
<div class="panel panel-default">
  <div class="panel-heading"><b><?php echo htmlspecialchars($edit ? winget_g(29625, 'Edit schedule') : winget_g(29626, 'New schedule')); ?></b></div>
  <div class="panel-body">
  <?php echo open_form('winget_schedform', '', 'class="form-horizontal"'); ?>
    <input type="hidden" name="action" value="schedule_save">
    <input type="hidden" name="schedule_id" value="<?php echo (int)($edit ? $edit['ID'] : 0); ?>">

    <div class="form-group">
      <label class="col-sm-2 control-label"><?php echo winget_g(29610, 'Name'); ?></label>
      <div class="col-sm-6"><input class="form-control" type="text" name="sched_name" required
        value="<?php echo htmlspecialchars($edit ? $edit['NAME'] : ''); ?>"></div>
    </div>
    <div class="form-group">
      <label class="col-sm-2 control-label"><?php echo winget_g(29408, 'Tag'); ?></label>
      <div class="col-sm-6">
        <select class="form-control" name="sched_tags[]" multiple size="5">
          <?php foreach ($allTags as $tag): ?>
            <option value="<?php echo htmlspecialchars($tag); ?>"
              <?php echo in_array($tag, $tags) ? 'selected' : ''; ?>><?php echo htmlspecialchars($tag); ?></option>
          <?php endforeach; ?>
        </select>
        <span class="text-muted"><?php echo htmlspecialchars(winget_g(29627, 'No tag selected = all machines')); ?></span>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-2 control-label"><?php echo winget_g(29611, 'Interval'); ?></label>
      <div class="col-sm-6">
        <select class="form-control" name="sched_interval" id="winget_sched_interval"
                onchange="winget_sched_interval_changed()">
          <?php foreach (array('daily' => 29628, 'weekly' => 29629, 'monthly' => 29630) as $k => $code): ?>
            <option value="<?php echo $k; ?>" <?php echo ($edit && $edit['INTERVAL'] == $k) ? 'selected' : ''; ?>><?php echo winget_g($code, $k); ?></option>
          <?php endforeach; ?>
        </select>
        <span id="winget_weekday_wrap" style="margin-left:10px;">
          <select class="form-control" name="sched_weekday" style="width:auto; display:inline-block;">
            <?php foreach ($weekdays as $i => $code): ?>
              <option value="<?php echo $i; ?>" <?php echo ($edit && (int)$edit['WEEKDAY'] == $i) ? 'selected' : ''; ?>><?php echo winget_g($code); ?></option>
            <?php endforeach; ?>
          </select>
        </span>
        <span id="winget_dayofmonth_wrap" style="margin-left:10px;">
          <input class="form-control" type="number" name="sched_dayofmonth" min="1" max="28"
                 value="<?php echo (int)($edit ? $edit['DAY_OF_MONTH'] : 1); ?>" style="width:80px; display:inline-block;">
        </span>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-2 control-label"><?php echo winget_g(29631, 'Time'); ?></label>
      <div class="col-sm-6"><input class="form-control" type="time" name="sched_time"
        value="<?php echo htmlspecialchars($edit ? substr($edit['TIME'], 0, 5) : '03:00'); ?>"></div>
    </div>
    <div class="form-group">
      <div class="col-sm-offset-2 col-sm-6">
        <div class="checkbox"><label>
          <input type="checkbox" name="sched_enabled" value="1"
            <?php echo (!$edit || (int)$edit['ENABLED']) ? 'checked' : ''; ?>>
          <?php echo winget_g(29615, 'Enabled'); ?></label></div>
      </div>
    </div>
    <div class="form-group">
      <div class="col-sm-offset-2 col-sm-6">
        <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(winget_g(29632, 'Save')); ?></button>
      </div>
    </div>
  <?php echo close_form(); ?>
  </div>
</div>
<p class="text-muted"><?php
echo htmlspecialchars(winget_g(29633, 'Schedules are evaluated server-side by a cron entry (see README). All server times. Each run is recorded as a normal job in the Jobs tab.'));
?></p>
<script>
function winget_sched_interval_changed() {
    var v = document.getElementById('winget_sched_interval').value;
    document.getElementById('winget_weekday_wrap').style.display = (v == 'weekly') ? 'inline' : 'none';
    document.getElementById('winget_dayofmonth_wrap').style.display = (v == 'monthly') ? 'inline' : 'none';
}
winget_sched_interval_changed();
</script>
