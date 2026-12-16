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
 * Plugin rights, displayed as a tab on profiles.
 */
class PluginOnedrivestatusProfile extends CommonGLPI
{
    public static $rightname = 'profile';

    /**
     * @return array
     */
    public static function getAllRights()
    {
        return [
            [
                'itemtype' => 'PluginOnedrivestatusStatus',
                'label'    => __('OneDrive state of computers', 'onedrivestatus'),
                'field'    => PluginOnedrivestatusStatus::$rightname,
                'rights'   => [READ => __('Read'), PURGE => __('Delete permanently')],
            ],
            [
                'itemtype' => 'PluginOnedrivestatusReport',
                'label'    => __('OneDrive reports (API account)', 'onedrivestatus'),
                'field'    => PluginOnedrivestatusReport::$rightname,
                'rights'   => [READ => __('Read'), CREATE => __('Create'), PURGE => __('Delete permanently')],
            ],
        ];
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (
            $item instanceof Profile
            && $item->fields['interface'] === 'central'
            && Session::haveRight(self::$rightname, READ)
        ) {
            return self::createTabEntry('OneDrive');
        }
        return '';
    }

    public static function getIcon()
    {
        return 'ti ti-cloud';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Profile) {
            self::showFormRights($item);
        }
        return true;
    }

    /**
     * @param Profile $profile
     */
    public static function showFormRights(Profile $profile)
    {
        $canedit = Session::haveRightsOr(self::$rightname, [CREATE, UPDATE, PURGE]);

        echo "<div class='firstbloc'>";
        if ($canedit) {
            echo "<form method='post' action='" . htmlspecialchars($profile->getFormURL(), ENT_QUOTES) . "'>";
        }

        $profile->displayRightsChoiceMatrix(self::getAllRights(), [
            'canedit'       => $canedit,
            'default_class' => 'tab_bg_2',
            'title'         => 'OneDrive Status',
        ]);

        if ($canedit) {
            echo "<div class='center'>";
            echo Html::hidden('id', ['value' => $profile->getID()]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo '</div>';
            Html::closeForm();
        }
        echo '</div>';
    }
}
