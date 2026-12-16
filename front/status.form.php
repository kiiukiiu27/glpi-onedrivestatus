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

$item = new PluginOnedrivestatusStatus();

if (isset($_POST['purge'])) {
    $item->check((int) $_POST['id'], PURGE);
    $item->delete(['id' => (int) $_POST['id']], true);
    $item->redirectToList();
}

$id = (int) ($_GET['id'] ?? 0);
$item->check($id, READ);

Html::header(
    PluginOnedrivestatusStatus::getTypeName(1),
    $_SERVER['PHP_SELF'],
    'tools',
    'PluginOnedrivestatusStatus'
);
$item->display(['id' => $id]);
Html::footer();
