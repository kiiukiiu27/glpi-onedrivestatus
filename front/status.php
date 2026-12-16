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

Session::checkRight(PluginOnedrivestatusStatus::$rightname, READ);

Html::header(
    PluginOnedrivestatusStatus::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'tools',
    'PluginOnedrivestatusStatus'
);
PluginOnedrivestatusStatus::showSummary();
Search::show('PluginOnedrivestatusStatus');
Html::footer();
