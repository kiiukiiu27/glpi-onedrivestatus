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

use Glpi\Application\View\TemplateRenderer;

/**
 * OneDrive state of an account on a computer.
 * One row = (computer, Windows session, OneDrive account slot).
 */
class PluginOnedrivestatusStatus extends CommonDBTM
{
    public static $rightname = 'plugin_onedrivestatus_status';

    public $dohistory = false;

    public const STATE_UPTODATE      = 'uptodate';
    public const STATE_SYNCING       = 'syncing';
    public const STATE_PAUSED        = 'paused';
    public const STATE_ERROR         = 'error';
    public const STATE_SIGNEDOUT     = 'signedout';
    public const STATE_NOTRUNNING    = 'notrunning';
    public const STATE_NOTCONFIGURED = 'notconfigured';
    public const STATE_UNKNOWN       = 'unknown';

    public static function getTable($classname = null)
    {
        if ($classname === null || $classname === self::class) {
            return 'glpi_plugin_onedrivestatus_statuses';
        }
        return parent::getTable($classname);
    }

    public static function getTypeName($nb = 0)
    {
        return _n('OneDrive state', 'OneDrive states', $nb, 'onedrivestatus');
    }

    public static function getMenuName()
    {
        return 'OneDrive';
    }

    public static function getIcon()
    {
        return 'ti ti-cloud';
    }

    public static function canCreate(): bool
    {
        // Rows are only written by report processing
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function getMenuContent()
    {
        $menu = parent::getMenuContent();
        if (!$menu) {
            return $menu;
        }
        if (Session::haveRight(PluginOnedrivestatusReport::$rightname, READ)) {
            $label = __('Received reports', 'onedrivestatus');
            $menu['links']["<i class='ti ti-inbox' title='" . htmlspecialchars($label, ENT_QUOTES) . "'></i>"
                . "<span class='d-none d-xxl-block'>" . htmlspecialchars($label) . '</span>']
                = PluginOnedrivestatusReport::getSearchURL(false);
        }
        if (Session::haveRight('config', UPDATE)) {
            $menu['links']['config'] = PluginOnedrivestatusConfig::getFormURL(false);
        }
        return $menu;
    }

    /**
     * Labels and colors of states.
     *
     * @return array
     */
    public static function getStates()
    {
        return [
            self::STATE_UPTODATE => [
                'label' => __('Up to date', 'onedrivestatus'),
                'color' => 'success',
            ],
            self::STATE_SYNCING => [
                'label' => __('Syncing', 'onedrivestatus'),
                'color' => 'info',
            ],
            self::STATE_PAUSED => [
                'label' => __('Paused', 'onedrivestatus'),
                'color' => 'warning',
            ],
            self::STATE_ERROR => [
                'label' => __('Error', 'onedrivestatus'),
                'color' => 'danger',
            ],
            self::STATE_SIGNEDOUT => [
                'label' => __('Signed out', 'onedrivestatus'),
                'color' => 'danger',
            ],
            self::STATE_NOTRUNNING => [
                'label' => __('OneDrive not running', 'onedrivestatus'),
                'color' => 'warning',
            ],
            self::STATE_NOTCONFIGURED => [
                'label' => __('Not configured', 'onedrivestatus'),
                'color' => 'secondary',
            ],
            self::STATE_UNKNOWN => [
                'label' => __('Unknown', 'onedrivestatus'),
                'color' => 'secondary',
            ],
        ];
    }

    /**
     * @param string $state
     *
     * @return string HTML
     */
    public static function getStateBadge($state)
    {
        $states = self::getStates();
        $def    = $states[$state] ?? $states[self::STATE_UNKNOWN];
        return sprintf(
            "<span class='badge bg-%s text-white'>%s</span>",
            $def['color'],
            htmlspecialchars($def['label'])
        );
    }

    /**
     * Is the report too old to be trusted?
     *
     * @param string|null $date_report
     *
     * @return bool
     */
    public static function isStale($date_report)
    {
        if (empty($date_report)) {
            return true;
        }
        $hours = (int) PluginOnedrivestatusConfig::getValue('stale_hours', 48);
        if ($hours <= 0) {
            return false;
        }
        return strtotime($date_report) < (time() - $hours * HOUR_TIMESTAMP);
    }

    // ------------------------------------------------------------------
    // Tabs
    // ------------------------------------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::canView() || !($item instanceof Computer || $item instanceof User)) {
            return '';
        }
        $nb = 0;
        if ($_SESSION['glpishow_count_on_tabs'] ?? false) {
            $field = $item instanceof Computer ? 'computers_id' : 'users_id';
            $nb = countElementsInTable(self::getTable(), [$field => $item->getID()]);
        }
        return self::createTabEntry('OneDrive', $nb);
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Computer) {
            self::showForComputer($item);
        } elseif ($item instanceof User) {
            self::showForUser($item);
        }
        return true;
    }

    /**
     * Prepare a DB row for templates.
     *
     * @param array $row
     *
     * @return array
     */
    public static function prepareRow(array $row)
    {
        $row['state_badge']   = self::getStateBadge($row['sync_state']);
        $row['is_stale']      = self::isStale($row['date_report']);
        $row['date_report_h'] = Html::convDateTime($row['date_report']);
        $row['type_label']    = $row['account_type'] === 'personal'
            ? __('Personal', 'onedrivestatus')
            : __('Work or school', 'onedrivestatus');

        $row['user_link'] = '';
        $user = new User();
        if ($row['users_id'] && $user->getFromDB($row['users_id'])) {
            $row['user_link'] = $user->getLink();
        }
        $row['computer_link'] = '';
        $computer = new Computer();
        if ($row['computers_id'] && $computer->getFromDB($row['computers_id'])) {
            $row['computer_link'] = $computer->getLink();
        }
        $row['detail_link'] = self::getFormURLWithID($row['id']);
        return $row;
    }

    /**
     * @param array $criteria
     *
     * @return array
     */
    private static function getRows(array $criteria, array $order)
    {
        /** @var DBmysql $DB */
        global $DB;

        $rows = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => $criteria, 'ORDER' => $order]) as $row) {
            $rows[] = self::prepareRow($row);
        }
        return $rows;
    }

    public static function showForComputer(Computer $computer)
    {
        TemplateRenderer::getInstance()->display('@onedrivestatus/computer_tab.html.twig', [
            'rows' => self::getRows(['computers_id' => $computer->getID()], ['windows_user', 'account_slot']),
        ]);
    }

    public static function showForUser(User $user)
    {
        TemplateRenderer::getInstance()->display('@onedrivestatus/user_tab.html.twig', [
            'cloud' => PluginOnedrivestatusCloudaccount::getRowsForUser($user),
            'graph_enabled' => (bool) PluginOnedrivestatusConfig::getValue('graph_enabled', 0),
            'rows'  => self::getRows(['users_id' => $user->getID()], ['date_report DESC']),
        ]);
    }

    /**
     * Summary of states (visible entities), displayed above the search list.
     */
    public static function showSummary()
    {
        /** @var DBmysql $DB */
        global $DB;

        $where = getEntitiesRestrictCriteria(self::getTable());
        $counts = [];
        $iterator = $DB->request([
            'SELECT' => ['sync_state', 'COUNT' => 'id AS cpt'],
            'FROM'   => self::getTable(),
            'WHERE'  => $where,
            'GROUPBY' => 'sync_state',
        ]);
        foreach ($iterator as $row) {
            $counts[$row['sync_state']] = (int) $row['cpt'];
        }

        $hours = (int) PluginOnedrivestatusConfig::getValue('stale_hours', 48);
        $stale = 0;
        if ($hours > 0) {
            $limit = date('Y-m-d H:i:s', time() - $hours * HOUR_TIMESTAMP);
            $stale = countElementsInTable(self::getTable(), $where + [
                'OR' => [['date_report' => null], ['date_report' => ['<', $limit]]],
            ]);
        }

        $tiles = [];
        foreach (self::getStates() as $key => $def) {
            if (!isset($counts[$key])) {
                continue;
            }
            $tiles[] = [
                'label' => $def['label'],
                'color' => $def['color'],
                'count' => $counts[$key],
                'url'   => self::getSearchURL() . '?' . Toolbox::append_params([
                    'criteria' => [['field' => 5, 'searchtype' => 'equals', 'value' => $key]],
                    'reset'    => 'reset',
                ]),
            ];
        }

        TemplateRenderer::getInstance()->display('@onedrivestatus/summary.html.twig', [
            'tiles' => $tiles,
            'total' => array_sum($counts),
            'stale' => $stale,
            'stale_hours' => $hours,
        ]);
    }

    // ------------------------------------------------------------------
    // Read-only form
    // ------------------------------------------------------------------

    public function showForm($ID, array $options = [])
    {
        if (!$this->getFromDB($ID) || !$this->can($ID, READ)) {
            return false;
        }
        TemplateRenderer::getInstance()->display('@onedrivestatus/status_form.html.twig', [
            'item'    => $this,
            'row'     => self::prepareRow($this->fields),
            'canpurge' => $this->can($ID, PURGE),
        ]);
        return true;
    }

    // ------------------------------------------------------------------
    // Search engine
    // ------------------------------------------------------------------

    public function rawSearchOptions()
    {
        $tab = [];
        $table = self::getTable();

        $tab[] = ['id' => 'common', 'name' => self::getTypeName(2)];

        $tab[] = [
            'id' => 1, 'table' => $table, 'field' => 'upn',
            'name' => __('OneDrive account', 'onedrivestatus'),
            'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 2, 'table' => $table, 'field' => 'id',
            'name' => __('ID'), 'datatype' => 'number', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 3, 'table' => 'glpi_computers', 'field' => 'name',
            'name' => Computer::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 4, 'table' => 'glpi_users', 'field' => 'name',
            'name' => __('GLPI user', 'onedrivestatus'), 'datatype' => 'dropdown',
            'right' => 'all', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 5, 'table' => $table, 'field' => 'sync_state',
            'name' => __('Sync state', 'onedrivestatus'), 'datatype' => 'specific',
            'searchtype' => ['equals', 'notequals'], 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 6, 'table' => $table, 'field' => 'is_running',
            'name' => __('Client running', 'onedrivestatus'), 'datatype' => 'bool', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 7, 'table' => $table, 'field' => 'is_signed_in',
            'name' => __('Signed in', 'onedrivestatus'), 'datatype' => 'bool', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 8, 'table' => $table, 'field' => 'date_report',
            'name' => __('Last report', 'onedrivestatus'), 'datatype' => 'datetime', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 9, 'table' => $table, 'field' => 'client_version',
            'name' => __('Client version', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 10, 'table' => $table, 'field' => 'tenant_id',
            'name' => __('Tenant', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 11, 'table' => $table, 'field' => 'windows_user',
            'name' => __('Windows session', 'onedrivestatus'), 'datatype' => 'itemlink', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 12, 'table' => $table, 'field' => 'account_type',
            'name' => __('Account type', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 13, 'table' => $table, 'field' => 'sync_detail',
            'name' => __('Detail', 'onedrivestatus'), 'datatype' => 'text', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 14, 'table' => $table, 'field' => 'status_method',
            'name' => __('Detection method', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 15, 'table' => $table, 'field' => 'source',
            'name' => __('Source', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 16, 'table' => $table, 'field' => 'sync_state_raw',
            'name' => __('Raw value', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 80, 'table' => 'glpi_entities', 'field' => 'completename',
            'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false,
        ];

        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'sync_state') {
            return self::getStateBadge($values[$field]);
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'sync_state') {
            $choices = [];
            foreach (self::getStates() as $key => $def) {
                $choices[$key] = $def['label'];
            }
            $options['display'] = false;
            $options['value']   = $values[$field];
            return Dropdown::showFromArray($name, $choices, $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    // ------------------------------------------------------------------
    // Data feed (called by PluginOnedrivestatusReport)
    // ------------------------------------------------------------------

    /**
     * Update the states of one Windows session on a computer.
     *
     * @param Computer $computer
     * @param array    $session  ['windows_user' => ..., 'is_running' => ..., 'accounts' => [...]]
     * @param array    $meta     ['source' => ..., 'date_report' => ..., 'client_version' => ...]
     *
     * @return int number of written rows
     */
    public static function syncSession(Computer $computer, array $session, array $meta)
    {
        /** @var DBmysql $DB */
        global $DB;

        $windows_user = mb_substr(trim((string) ($session['windows_user'] ?? '')), 0, 255);
        $accounts     = is_array($session['accounts'] ?? null) ? array_values($session['accounts']) : [];
        $is_running   = !empty($session['is_running']) ? 1 : 0;
        $version      = (string) ($session['client_version'] ?? ($meta['client_version'] ?? ''));

        if (count($accounts) === 0) {
            $accounts[] = [
                'slot'       => '',
                'sync_state' => self::STATE_NOTCONFIGURED,
            ];
        }

        $written = 0;
        $kept    = [];
        $states  = array_keys(self::getStates());

        foreach ($accounts as $acc) {
            if (!is_array($acc)) {
                continue;
            }
            $slot  = mb_substr((string) ($acc['slot'] ?? ''), 0, 50);
            $upn   = mb_substr(trim((string) ($acc['upn'] ?? '')), 0, 255);
            $state = (string) ($acc['sync_state'] ?? self::STATE_UNKNOWN);
            if (!in_array($state, $states, true)) {
                $state = self::STATE_UNKNOWN;
            }
            if (in_array($slot, $kept, true)) {
                continue;
            }
            $kept[] = $slot;

            $input = [
                'entities_id'    => $computer->fields['entities_id'],
                'computers_id'   => $computer->getID(),
                'users_id'       => self::findUserId($upn, $windows_user),
                'windows_user'   => $windows_user,
                'upn'            => $upn,
                'account_slot'   => $slot,
                'account_type'   => stripos($slot, 'personal') === 0 ? 'personal' : 'business',
                'display_name'   => mb_substr((string) ($acc['display_name'] ?? ''), 0, 255),
                'tenant_id'      => mb_substr((string) ($acc['tenant_id'] ?? ''), 0, 64),
                'user_folder'    => mb_substr((string) ($acc['user_folder'] ?? ''), 0, 512),
                'is_running'     => $is_running,
                'is_signed_in'   => ($upn !== '' && $state !== self::STATE_SIGNEDOUT) ? 1 : 0,
                'sync_state'     => $state,
                'sync_state_raw' => mb_substr((string) ($acc['sync_state_raw'] ?? ''), 0, 255),
                'sync_detail'    => mb_substr((string) ($acc['detail'] ?? ''), 0, 2000),
                'status_method'  => mb_substr((string) ($acc['method'] ?? ''), 0, 50),
                'client_version' => mb_substr($version, 0, 50),
                'source'         => mb_substr((string) ($meta['source'] ?? ''), 0, 30),
                'date_report'    => $meta['date_report'],
            ];

            $status = new self();
            if (
                $status->getFromDBByCrit([
                    'computers_id' => $computer->getID(),
                    'windows_user' => PluginOnedrivestatusConfig::dbValue($windows_user),
                    'account_slot' => PluginOnedrivestatusConfig::dbValue($slot),
                ])
            ) {
                $input['id'] = $status->getID();
                $status->update(PluginOnedrivestatusConfig::dbInput($input));
            } else {
                $status->add(PluginOnedrivestatusConfig::dbInput($input));
            }
            $written++;
        }

        // Remove accounts that are no longer present in this session
        $DB->delete(self::getTable(), [
            'computers_id' => $computer->getID(),
            'windows_user' => PluginOnedrivestatusConfig::dbValue($windows_user),
            'NOT'          => ['account_slot' => PluginOnedrivestatusConfig::dbValue($kept)],
        ]);

        return $written;
    }

    /**
     * Find the GLPI user matching a OneDrive account.
     *
     * @param string $upn
     * @param string $windows_user DOMAIN\login
     *
     * @return int
     */
    public static function findUserId($upn, $windows_user)
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($upn !== '') {
            // 1. GLPI login = UPN (LDAP / Entra ID SSO)
            $row = $DB->request([
                'SELECT' => 'id',
                'FROM'   => 'glpi_users',
                'WHERE'  => ['name' => PluginOnedrivestatusConfig::dbValue($upn), 'is_deleted' => 0],
                'LIMIT'  => 1,
            ])->current();
            if ($row) {
                return (int) $row['id'];
            }
            // 2. E-mail address
            $row = $DB->request([
                'SELECT'     => 'glpi_useremails.users_id',
                'FROM'       => 'glpi_useremails',
                'INNER JOIN' => [
                    'glpi_users' => ['ON' => ['glpi_useremails' => 'users_id', 'glpi_users' => 'id']],
                ],
                'WHERE'      => [
                    'glpi_useremails.email' => PluginOnedrivestatusConfig::dbValue($upn),
                    'glpi_users.is_deleted' => 0,
                ],
                'LIMIT'      => 1,
            ])->current();
            if ($row) {
                return (int) $row['users_id'];
            }
        }

        // 3. Windows login (DOMAIN\login -> login)
        if ($windows_user !== '') {
            $login = preg_replace('/^.*\\\\/', '', $windows_user);
            $row = $DB->request([
                'SELECT' => 'id',
                'FROM'   => 'glpi_users',
                'WHERE'  => ['name' => PluginOnedrivestatusConfig::dbValue($login), 'is_deleted' => 0],
                'LIMIT'  => 1,
            ])->current();
            if ($row) {
                return (int) $row['id'];
            }
        }

        return 0;
    }
}
