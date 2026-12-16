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

define('PLUGIN_ONEDRIVESTATUS_VERSION', '1.0.0');
// Minimal GLPI version, inclusive
define('PLUGIN_ONEDRIVESTATUS_MIN_GLPI', '10.0.11');
// Maximum GLPI version, exclusive
define('PLUGIN_ONEDRIVESTATUS_MAX_GLPI', '11.0.99');

/**
 * Init hooks of the plugin.
 */
function plugin_init_onedrivestatus()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['onedrivestatus'] = true;

    if (!Plugin::isPluginActive('onedrivestatus')) {
        return;
    }

    // "OneDrive" tab on computers and users
    Plugin::registerClass('PluginOnedrivestatusStatus', [
        'addtabon' => ['Computer', 'User'],
    ]);
    // Rights tab on profiles
    Plugin::registerClass('PluginOnedrivestatusProfile', [
        'addtabon' => ['Profile'],
    ]);

    if (Session::getLoginUserID() && Session::haveRight(PluginOnedrivestatusStatus::$rightname, READ)) {
        $PLUGIN_HOOKS['menu_toadd']['onedrivestatus'] = [
            'tools' => 'PluginOnedrivestatusStatus',
        ];
    }

    $PLUGIN_HOOKS['config_page']['onedrivestatus'] = 'front/config.form.php';
}

/**
 * Plugin description.
 *
 * @return array
 */
function plugin_version_onedrivestatus()
{
    return [
        'name'         => 'OneDrive Status',
        'version'      => PLUGIN_ONEDRIVESTATUS_VERSION,
        'author'       => 'kiiukiiu27',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/kiiukiiu27/glpi-onedrivestatus',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_ONEDRIVESTATUS_MIN_GLPI,
                'max' => PLUGIN_ONEDRIVESTATUS_MAX_GLPI,
            ],
            'php'  => [
                'min' => '7.4',
            ],
        ],
    ];
}

/**
 * Check prerequisites before install.
 *
 * @return bool
 */
function plugin_onedrivestatus_check_prerequisites()
{
    return true;
}

/**
 * Check configuration.
 *
 * @param bool $verbose
 *
 * @return bool
 */
function plugin_onedrivestatus_check_config($verbose = false)
{
    return true;
}
