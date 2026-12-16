<?php
/*
====================================================================================
 winget_manager - Settings tab
 Global defaults, fleet-wide per-package settings editor, collector plugin
 deployment package (drops winget_inventory.ps1 into the agent Plugins dir).
 GPLv2 (c) winget_manager contributors
====================================================================================
*/

defined('WINGET_MANAGER') or die('Direct access to plugin lib is forbidden');
global $protectedGet, $protectedPost;

$defaults = array(
    'default_scope' => WingetJobEngine::getSetting('default_scope', 'machine'),
    'default_notify_user' => WingetJobEngine::getSetting('default_notify_user', '0'),
    'stale_days' => WingetJobEngine::getSetting('stale_days', '30'),
    'job_timeout_days' => WingetJobEngine::getSetting('job_timeout_days', '14'),
    'prune_days' => WingetJobEngine::getSetting('prune_days', '60'),
    'package_priority' => WingetJobEngine::getSetting('package_priority', '5'),
    'winget_source_name' => WingetJobEngine::getSetting('winget_source_name', 'winget'),
);

// ------------------------------------------------------------------ globals
?>
<div class="panel panel-default">
  <div class="panel-heading"><b><?php echo winget_g(29800, 'Global settings'); ?></b></div>
  <div class="panel-body">
  <?php echo open_form('winget_settings', '', 'class="form-horizontal"'); ?>
    <input type="hidden" name="action" value="settings_save">

    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29209, 'Scope'); ?></label>
      <div class="col-sm-5">
        <select class="form-control" name="default_scope">
          <option value="machine" <?php echo $defaults['default_scope'] == 'machine' ? 'selected' : ''; ?>>machine</option>
          <option value="user" <?php echo $defaults['default_scope'] == 'user' ? 'selected' : ''; ?>>user</option>
        </select>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29801, 'Notify user by default'); ?></label>
      <div class="col-sm-5">
        <div class="checkbox"><label><input type="checkbox" name="default_notify_user" value="1"
          <?php echo $defaults['default_notify_user'] == '1' ? 'checked' : ''; ?>> <?php echo winget_g(29802, 'show the OCS deployment notification with countdown'); ?></label></div>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29803, 'Stale threshold (days)'); ?></label>
      <div class="col-sm-5"><input class="form-control" type="number" name="stale_days" min="1" max="365"
        value="<?php echo (int)$defaults['stale_days']; ?>">
        <span class="text-muted"><?php echo htmlspecialchars(winget_g(29804, 'Machines whose winget data is older than this count as "No winget data".')); ?></span>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29805, 'Job timeout (days)'); ?></label>
      <div class="col-sm-5"><input class="form-control" type="number" name="job_timeout_days" min="1" max="90"
        value="<?php echo (int)$defaults['job_timeout_days']; ?>">
        <span class="text-muted"><?php echo htmlspecialchars(winget_g(29806, 'Jobs whose machines have not all reported after this long are closed as partial/failed.')); ?></span>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29807, 'Package pruning (days)'); ?></label>
      <div class="col-sm-5"><input class="form-control" type="number" name="prune_days" min="1" max="365"
        value="<?php echo (int)$defaults['prune_days']; ?>">
        <span class="text-muted"><?php echo htmlspecialchars(winget_g(29808, 'Generated deployment packages and finished job rows older than this are deleted by the cron pass.')); ?></span>
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29834, 'Fleet-wide default processes to close before install (CSV)'); ?></label>
      <div class="col-sm-5"><input class="form-control" type="text" name="default_close_before_install"
        value="<?php echo htmlspecialchars(WingetJobEngine::getSetting('default_close_before_install', '')); ?>">
      </div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29809, 'Deployment priority'); ?></label>
      <div class="col-sm-5"><input class="form-control" type="number" name="package_priority" min="0" max="10"
        value="<?php echo (int)$defaults['package_priority']; ?>"></div>
    </div>
    <div class="form-group">
      <label class="col-sm-4 control-label"><?php echo winget_g(29810, 'winget source name'); ?></label>
      <div class="col-sm-5"><input class="form-control" type="text" name="winget_source_name"
        value="<?php echo htmlspecialchars($defaults['winget_source_name']); ?>">
        <span class="text-muted"><?php echo htmlspecialchars(winget_g(29811, 'The msstore source must stay disabled; packages are installed with --source <name>.')); ?></span>
      </div>
    </div>
    <div class="form-group">
      <div class="col-sm-offset-4 col-sm-5">
        <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(winget_g(29632, 'Save')); ?></button>
      </div>
    </div>
  <?php echo close_form(); ?>
  </div>
</div>

<?php // ---------------------------------------------------- collector package ?>
<div class="panel panel-default">
  <div class="panel-heading"><b><?php echo winget_g(29820, 'Agent collector plugin'); ?></b></div>
  <div class="panel-body">
    <p><?php echo htmlspecialchars(winget_g(29821, 'The collector script (agent/winget_inventory.ps1) must run at inventory time on every client. This button builds an OCS deployment package (STORE) that copies it into the agent Plugins folder. Activate and affect the package from the Teledeploy menu to roll it out.')); ?></p>
    <?php echo open_form('winget_collectorpkg'); ?>
      <input type="hidden" name="action" value="build_collector_pkg">
      <div class="form-group">
        <label class="control-label"><?php echo htmlspecialchars(winget_g(29835, 'Agent Plugins folder (STORE path)')); ?></label>
        <input class="form-control" type="text" name="collector_plugins_path"
               value="<?php echo htmlspecialchars(WingetJobEngine::getSetting('collector_plugins_path', 'INSTALL_PATH\\Plugins')); ?>">
        <span class="text-muted"><?php echo htmlspecialchars(winget_g(29836, 'INSTALL_PATH is replaced by the agent with its own installation folder at execution time. Only change this if your agents use a non-default structure.')); ?></span>
      </div>
      <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(winget_g(29822, 'Create collector deployment package')); ?></button>
    <?php echo close_form(); ?>
  </div>
</div>

<?php // ---------------------------------------------------- per-package editor ?>
<div class="panel panel-default">
  <div class="panel-heading"><b><?php echo winget_g(29830, 'Per-package settings (close before install)'); ?></b></div>
  <div class="panel-body">

<?php
// one form around the whole table; array inputs + per-row submit index
$res = mysql2_query_secure(
    "SELECT s.*, (SELECT COUNT(*) FROM winget_packages p WHERE p.PKG_ID = s.PKG_ID) AS installed_cnt
     FROM winget_pkg_settings s ORDER BY s.PKG_ID", $_SESSION['OCS']['readServer']);
echo open_form('winget_pkgset_table');
echo '<input type="hidden" name="action" value="pkg_settings_row_save">';
echo '<table class="table table-striped table-condensed">';
echo '<thead><tr><th>' . winget_g(29309, 'Package ID') . '</th><th>'
    . winget_g(29506, 'Close before install (CSV of process names)') . '</th><th>'
    . winget_g(29209, 'Scope') . '</th><th>' . winget_g(29833, 'Notify user')
    . '</th><th>' . winget_g(29409, 'Packages') . '</th><th></th></tr></thead><tbody>';
$i = 0;
while ($row = mysqli_fetch_assoc($res)) {
    echo '<tr>'
        . '<td><code>' . htmlspecialchars($row['PKG_ID']) . '</code>'
        . '<input type="hidden" name="pkg_id[' . $i . ']" value="' . htmlspecialchars($row['PKG_ID']) . '"></td>'
        . '<td><input class="form-control input-sm" type="text" name="close_before_install[' . $i . ']" value="'
        . htmlspecialchars($row['CLOSE_BEFORE_INSTALL']) . '"></td>'
        . '<td><select class="form-control input-sm" name="scope[' . $i . ']">'
        . '<option value="machine"' . ($row['SCOPE'] == 'machine' ? ' selected' : '') . '>machine</option>'
        . '<option value="user"' . ($row['SCOPE'] == 'user' ? ' selected' : '') . '>user</option>'
        . '</select></td>'
        . '<td><input type="checkbox" name="notify_user[' . $i . ']" value="1"' . ($row['NOTIFY_USER'] ? ' checked' : '') . '></td>'
        . '<td>' . (int)$row['installed_cnt'] . '</td>'
        . '<td><button type="submit" class="btn btn-xs btn-primary" name="pkg_row" value="' . $i . '">'
        . htmlspecialchars(winget_g(29632, 'Save')) . '</button></td>'
        . '</tr>';
    $i++;
}
echo '</tbody></table>';
echo close_form();
if ($i == 0) {
    echo '<p class="text-muted">' . winget_g(29831, 'No per-package setting yet. Create one for any package that fails to update while running (e.g. PDF24, Teams) - see the catalog deploy dialog for suggestions.') . '</p>';
}
?>

  <h5><?php echo winget_g(29832, 'Add a package setting'); ?></h5>
  <?php echo open_form('winget_pkgset_new', '', 'class="form-inline"'); ?>
    <input type="hidden" name="action" value="pkg_settings_save">
    <div class="form-group"><input class="form-control" type="text" name="pkg_id" placeholder="Package.Id" required></div>
    <div class="form-group"><input class="form-control" type="text" name="close_before_install" placeholder="pdf24-Printer.exe,ms-teams.exe"></div>
    <div class="form-group"><select class="form-control" name="scope">
      <option value="machine">machine</option><option value="user">user</option></select></div>
    <div class="checkbox"><label><input type="checkbox" name="notify_user" value="1"> <?php echo winget_g(29833, 'Notify user'); ?></label></div>
    <button type="submit" class="btn btn-primary"><?php echo htmlspecialchars(winget_g(29632, 'Save')); ?></button>
  <?php echo close_form(); ?>

  </div>
</div>
