<?php

/**
 * -------------------------------------------------------------------------
 * OneDrive Status plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of OneDrive Status.
 *
 * OneDrive Status is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * OneDrive Status is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with OneDrive Status. If not, see <https://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 */

/**
 * Plugin install process.
 *
 * @return bool
 */
function plugin_onedrivestatus_install()
{
    /** @var DBmysql $DB */
    global $DB;

    $migration = new Migration(PLUGIN_ONEDRIVESTATUS_VERSION);

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    // OneDrive state per computer / Windows session / OneDrive account
    $table = 'glpi_plugin_onedrivestatus_statuses';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `entities_id` int {$sign} NOT NULL DEFAULT '0',
            `computers_id` int {$sign} NOT NULL DEFAULT '0',
            `users_id` int {$sign} NOT NULL DEFAULT '0',
            `windows_user` varchar(255) NOT NULL DEFAULT '',
            `upn` varchar(255) DEFAULT NULL,
            `account_slot` varchar(50) NOT NULL DEFAULT '',
            `account_type` varchar(20) DEFAULT NULL,
            `display_name` varchar(255) DEFAULT NULL,
            `tenant_id` varchar(64) DEFAULT NULL,
            `user_folder` varchar(512) DEFAULT NULL,
            `is_running` tinyint NOT NULL DEFAULT '0',
            `is_signed_in` tinyint NOT NULL DEFAULT '0',
            `sync_state` varchar(30) NOT NULL DEFAULT 'unknown',
            `sync_state_raw` varchar(255) DEFAULT NULL,
            `sync_detail` text,
            `status_method` varchar(50) DEFAULT NULL,
            `client_version` varchar(50) DEFAULT NULL,
            `source` varchar(30) DEFAULT NULL,
            `date_report` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `unicity` (`computers_id`, `windows_user`, `account_slot`),
            KEY `entities_id` (`entities_id`),
            KEY `users_id` (`users_id`),
            KEY `upn` (`upn`),
            KEY `sync_state` (`sync_state`),
            KEY `date_report` (`date_report`),
            KEY `date_mod` (`date_mod`),
            KEY `date_creation` (`date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // Raw reports received through the REST API (kept for diagnostics)
    $table = 'glpi_plugin_onedrivestatus_reports';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `name` varchar(255) DEFAULT NULL,
            `serial` varchar(255) DEFAULT NULL,
            `uuid` varchar(255) DEFAULT NULL,
            `computers_id` int {$sign} NOT NULL DEFAULT '0',
            `source` varchar(30) DEFAULT NULL,
            `payload` longtext,
            `state` varchar(20) NOT NULL DEFAULT 'pending',
            `message` text,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `name` (`name`),
            KEY `computers_id` (`computers_id`),
            KEY `state` (`state`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // Microsoft 365 OneDrive usage, from Microsoft Graph
    $table = 'glpi_plugin_onedrivestatus_cloudaccounts';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `users_id` int {$sign} NOT NULL DEFAULT '0',
            `upn` varchar(255) NOT NULL DEFAULT '',
            `display_name` varchar(255) DEFAULT NULL,
            `site_url` varchar(512) DEFAULT NULL,
            `is_deleted` tinyint NOT NULL DEFAULT '0',
            `last_activity_date` date DEFAULT NULL,
            `file_count` bigint DEFAULT NULL,
            `active_file_count` bigint DEFAULT NULL,
            `storage_used` bigint DEFAULT NULL,
            `storage_allocated` bigint DEFAULT NULL,
            `report_refresh_date` date DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `upn` (`upn`),
            KEY `users_id` (`users_id`),
            KEY `is_deleted` (`is_deleted`),
            KEY `last_activity_date` (`last_activity_date`),
            KEY `date_mod` (`date_mod`),
            KEY `date_creation` (`date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }

    // Configuration (single row, id = 1)
    $table = 'glpi_plugin_onedrivestatus_configs';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `graph_enabled` tinyint NOT NULL DEFAULT '0',
            `tenant_id` varchar(64) DEFAULT NULL,
            `client_id` varchar(64) DEFAULT NULL,
            `client_secret` text,
            `graph_period` varchar(5) NOT NULL DEFAULT 'D7',
            `stale_hours` int NOT NULL DEFAULT '48',
            `inactive_days` int NOT NULL DEFAULT '14',
            `report_retention_days` int NOT NULL DEFAULT '30',
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `date_mod` (`date_mod`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;");
    }
    if (countElementsInTable($table) === 0) {
        $DB->insert($table, ['id' => 1]);
    }

    // Rights: granted to every profile that can update the configuration
    $migration->addRight(PluginOnedrivestatusStatus::$rightname, READ | PURGE);
    $migration->addRight(PluginOnedrivestatusReport::$rightname, READ | CREATE | PURGE);

    // Automatic actions
    CronTask::register(
        'PluginOnedrivestatusCloudaccount',
        'syncGraph',
        DAY_TIMESTAMP,
        [
            'comment' => 'Import OneDrive usage from Microsoft Graph',
            'mode'    => CronTask::MODE_EXTERNAL,
            'state'   => CronTask::STATE_WAITING,
        ]
    );
    CronTask::register(
        'PluginOnedrivestatusReport',
        'cleanReports',
        DAY_TIMESTAMP,
        [
            'comment' => 'Purge old OneDrive raw reports',
            'mode'    => CronTask::MODE_EXTERNAL,
            'state'   => CronTask::STATE_WAITING,
        ]
    );

    $migration->executeMigration();

    // Default columns of search lists
    $columns = [
        'PluginOnedrivestatusStatus' => [3, 11, 1, 4, 6, 7, 5, 8, 9],
        'PluginOnedrivestatusReport' => [8, 3, 4, 5, 9],
    ];
    $has_interface = $DB->fieldExists('glpi_displaypreferences', 'interface');
    foreach ($columns as $itemtype => $nums) {
        if (countElementsInTable('glpi_displaypreferences', ['itemtype' => $itemtype, 'users_id' => 0]) > 0) {
            continue;
        }
        foreach ($nums as $rank => $num) {
            $pref = ['itemtype' => $itemtype, 'num' => $num, 'rank' => $rank + 1, 'users_id' => 0];
            if ($has_interface) {
                $pref['interface'] = 'central';
            }
            $DB->insert('glpi_displaypreferences', $pref);
        }
    }

    // Refresh rights of the current session
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        $rights = ProfileRight::getProfileRights(
            $_SESSION['glpiactiveprofile']['id'],
            [PluginOnedrivestatusStatus::$rightname, PluginOnedrivestatusReport::$rightname]
        );
        foreach ($rights as $name => $value) {
            $_SESSION['glpiactiveprofile'][$name] = $value;
        }
    }

    return true;
}

/**
 * Plugin uninstall process.
 *
 * @return bool
 */
function plugin_onedrivestatus_uninstall()
{
    /** @var DBmysql $DB */
    global $DB;

    $migration = new Migration(PLUGIN_ONEDRIVESTATUS_VERSION);
    foreach (
        [
            'glpi_plugin_onedrivestatus_statuses',
            'glpi_plugin_onedrivestatus_reports',
            'glpi_plugin_onedrivestatus_cloudaccounts',
            'glpi_plugin_onedrivestatus_configs',
        ] as $table
    ) {
        $migration->dropTable($table);
    }
    $migration->executeMigration();

    $rights = [PluginOnedrivestatusStatus::$rightname, PluginOnedrivestatusReport::$rightname];
    ProfileRight::deleteProfileRights($rights);
    foreach ($rights as $right) {
        unset($_SESSION['glpiactiveprofile'][$right]);
    }

    CronTask::unregister('onedrivestatus');

    $itemtypes = [
        'PluginOnedrivestatusStatus',
        'PluginOnedrivestatusReport',
        'PluginOnedrivestatusCloudaccount',
    ];
    $DB->delete('glpi_displaypreferences', ['itemtype' => $itemtypes]);
    $DB->delete('glpi_savedsearches', ['itemtype' => $itemtypes]);

    return true;
}
