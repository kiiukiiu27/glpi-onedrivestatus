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

if (!defined('GLPI_ROOT')) {
    include(__DIR__ . '/../../../inc/includes.php');
}

Session::checkRight('config', UPDATE);

$config = new PluginOnedrivestatusConfig();

if (isset($_POST['update'])) {
    $config->update(['id' => 1] + $_POST);
    Html::back();
}

if (isset($_POST['test_graph']) || isset($_POST['import_graph'])) {
    try {
        $rows = PluginOnedrivestatusCloudaccount::fetchUsageReport();
        if (isset($_POST['import_graph'])) {
            $result = PluginOnedrivestatusCloudaccount::importUsage($rows);
            Session::addMessageAfterRedirect(sprintf(
                __('%1$d OneDrive accounts imported, %2$d matched to a GLPI user.', 'onedrivestatus'),
                $result['total'],
                $result['matched']
            ), false, INFO);
        } else {
            Session::addMessageAfterRedirect(sprintf(
                __('Microsoft Graph connection OK: %d OneDrive accounts in the report.', 'onedrivestatus'),
                count($rows)
            ), false, INFO);
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect(
            htmlspecialchars(__('Microsoft Graph error:', 'onedrivestatus') . ' ' . $e->getMessage()),
            false,
            ERROR
        );
    }
    Html::back();
}

Html::header(PluginOnedrivestatusConfig::getTypeName(), $_SERVER['PHP_SELF'], 'config', 'plugin');
$config->showConfigForm();
Html::footer();
