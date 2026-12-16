<?php
/*
====================================================================================
 OCS INVENTORY PLUGINS - winget_manager
 WinGet package management for OCS Inventory NG 2.x
 Web: http://www.ocsinventory-ng.org

 This code is open source and may be copied and modified as long as the source
 code is always made freely available.
 Please refer to the General Public Licence http://www.gnu.org/ or LICENSE
====================================================================================
 GPLv2 (c) winget_manager contributors
====================================================================================

 Installed by the OCS extension engine (OCS >= 2.6).
 See docs/SPEC.md for the component interfaces (XML schema, tables, job engine).
*/

/**
 * Tables created on installation. Idempotent: safe to re-run on upgrade.
 */
function winget_manager_table_definitions()
{
    return array(
        // Per-machine winget capability flag, fed by the collector through Map.pm
        "CREATE TABLE IF NOT EXISTS `winget_status` (
            `HARDWARE_ID` INT(11) NOT NULL,
            `SUPPORTED` TINYINT NOT NULL DEFAULT 0,
            `WINGET_VERSION` VARCHAR(64) DEFAULT NULL,
            `LAST_SEEN` DATETIME DEFAULT NULL,
            PRIMARY KEY (`HARDWARE_ID`)
        ) ENGINE=INNODB;",

        // Installed winget packages per machine (ingest: APACHE/Map.pm)
        "CREATE TABLE IF NOT EXISTS `winget_packages` (
            `ID` INT(11) NOT NULL AUTO_INCREMENT,
            `HARDWARE_ID` INT(11) NOT NULL,
            `PKG_ID` VARCHAR(255) NOT NULL,
            `NAME` VARCHAR(255) NOT NULL,
            `VERSION` VARCHAR(128) NOT NULL,
            `LAST_SEEN` DATETIME DEFAULT NULL,
            PRIMARY KEY (`ID`),
            KEY `WINGET_PKG_LOOKUP` (`HARDWARE_ID`, `PKG_ID`)
        ) ENGINE=INNODB;",

        // Pending updates per machine (ingest: APACHE/Map.pm)
        "CREATE TABLE IF NOT EXISTS `winget_updates` (
            `ID` INT(11) NOT NULL AUTO_INCREMENT,
            `HARDWARE_ID` INT(11) NOT NULL,
            `PKG_ID` VARCHAR(255) NOT NULL,
            `NAME` VARCHAR(255) NOT NULL,
            `CURRENT_VERSION` VARCHAR(128) DEFAULT NULL,
            `AVAILABLE_VERSION` VARCHAR(128) DEFAULT NULL,
            `IS_UNKNOWN` TINYINT NOT NULL DEFAULT 0,
            `LAST_SEEN` DATETIME DEFAULT NULL,
            PRIMARY KEY (`ID`),
            KEY `WINGET_UPD_LOOKUP` (`HARDWARE_ID`, `PKG_ID`)
        ) ENGINE=INNODB;",

        // One row per admin / schedule action
        "CREATE TABLE IF NOT EXISTS `winget_jobs` (
            `ID` INT(11) NOT NULL AUTO_INCREMENT,
            `TYPE` VARCHAR(16) NOT NULL,
            `PKG_ID` VARCHAR(255) DEFAULT NULL,
            `TARGET_KIND` VARCHAR(16) NOT NULL,
            `TARGETS` TEXT NOT NULL,
            `TARGET_LABELS` TEXT,
            `STATUS` VARCHAR(16) NOT NULL DEFAULT 'queued',
            `DEPLOY_ID` BIGINT(20) UNSIGNED DEFAULT NULL,
            `CREATED_BY` VARCHAR(64) NOT NULL,
            `CREATED` DATETIME NOT NULL,
            `FINISHED` DATETIME DEFAULT NULL,
            `RESULT_SUMMARY` TEXT,
            PRIMARY KEY (`ID`),
            KEY `WINGET_JOB_STATUS` (`STATUS`),
            KEY `WINGET_JOB_DEPLOY` (`DEPLOY_ID`)
        ) ENGINE=INNODB;",

        // Per-package admin settings (close before install, scope, notify)
        "CREATE TABLE IF NOT EXISTS `winget_pkg_settings` (
            `PKG_ID` VARCHAR(255) NOT NULL,
            `CLOSE_BEFORE_INSTALL` TEXT,
            `SCOPE` VARCHAR(10) NOT NULL DEFAULT 'machine',
            `NOTIFY_USER` TINYINT NOT NULL DEFAULT 0,
            `UPDATED` DATETIME DEFAULT NULL,
            PRIMARY KEY (`PKG_ID`)
        ) ENGINE=INNODB;",

        // Server-side "upgrade all" schedules (evaluated by cron_winget.php)
        "CREATE TABLE IF NOT EXISTS `winget_schedules` (
            `ID` INT(11) NOT NULL AUTO_INCREMENT,
            `NAME` VARCHAR(120) NOT NULL,
            `TAGS` TEXT,
            `INTERVAL` VARCHAR(10) NOT NULL DEFAULT 'weekly',
            `WEEKDAY` TINYINT NOT NULL DEFAULT 1,
            `DAY_OF_MONTH` TINYINT NOT NULL DEFAULT 1,
            `TIME` TIME NOT NULL DEFAULT '03:00:00',
            `ENABLED` TINYINT NOT NULL DEFAULT 1,
            `LAST_RUN` DATETIME DEFAULT NULL,
            `NEXT_RUN` DATETIME DEFAULT NULL,
            `LAST_JOB_ID` INT(11) DEFAULT NULL,
            `CREATED` DATETIME NOT NULL,
            PRIMARY KEY (`ID`)
        ) ENGINE=INNODB;",

        // Cached package catalog (union of collected inventories)
        "CREATE TABLE IF NOT EXISTS `winget_catalog` (
            `PKG_ID` VARCHAR(255) NOT NULL,
            `NAME` VARCHAR(255) DEFAULT NULL,
            `PUBLISHER` VARCHAR(255) DEFAULT NULL,
            `LAST_KNOWN_VERSION` VARCHAR(128) DEFAULT NULL,
            `SOURCE` VARCHAR(64) DEFAULT NULL,
            `UPDATED` DATETIME DEFAULT NULL,
            PRIMARY KEY (`PKG_ID`)
        ) ENGINE=INNODB;",

        // Key/value plugin settings
        "CREATE TABLE IF NOT EXISTS `winget_config` (
            `KEY` VARCHAR(64) NOT NULL,
            `VALUE` TEXT,
            PRIMARY KEY (`KEY`)
        ) ENGINE=INNODB;"
    );
}

/**
 * Called on installation: create the database schema.
 */
function extension_install_winget_manager()
{
    $commonObject = new ExtensionCommon;

    foreach (winget_manager_table_definitions() as $sql) {
        $commonObject->sqlQuery($sql);
    }

    // Default settings (idempotent: only inserted when missing)
    $commonObject->sqlQuery("INSERT IGNORE INTO `winget_config` (`KEY`,`VALUE`) VALUES
        ('default_scope', 'machine'),
        ('default_close_before_install', ''),
        ('collector_plugins_path', 'INSTALL_PATH\\Plugins'),
        ('default_notify_user', '0'),
        ('stale_days', '30'),
        ('job_timeout_days', '14'),
        ('prune_days', '60'),
        ('package_priority', '5'),
        ('winget_source_name', 'winget')");
}

/**
 * Called on removal: drop every table owned by the plugin.
 */
function extension_delete_winget_manager()
{
    $commonObject = new ExtensionCommon;

    $tables = array('winget_status', 'winget_packages', 'winget_updates',
                    'winget_jobs', 'winget_pkg_settings', 'winget_schedules',
                    'winget_catalog', 'winget_config');
    foreach ($tables as $table) {
        $commonObject->sqlQuery("DROP TABLE IF EXISTS `" . $table . "`");
    }
}

/**
 * Called on plugin upgrade: create any missing table, keep data.
 */
function extension_upgrade_winget_manager()
{
    $commonObject = new ExtensionCommon;

    foreach (winget_manager_table_definitions() as $sql) {
        $commonObject->sqlQuery($sql);
    }
    $commonObject->sqlQuery("INSERT IGNORE INTO `winget_config` (`KEY`,`VALUE`) VALUES
        ('default_scope', 'machine'),
        ('default_notify_user', '0'),
        ('stale_days', '30'),
        ('job_timeout_days', '14'),
        ('prune_days', '60'),
        ('package_priority', '5'),
        ('winget_source_name', 'winget')");
}
