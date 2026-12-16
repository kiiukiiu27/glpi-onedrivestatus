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
 * Raw report sent by a computer through the GLPI REST API.
 *
 * The collector script POSTs to apirest.php/PluginOnedrivestatusReport;
 * the report is processed right away (post_addItem) to update states,
 * then kept for a few days for diagnostics.
 */
class PluginOnedrivestatusReport extends CommonDBTM
{
    public static $rightname = 'plugin_onedrivestatus_report';

    public $dohistory = false;

    public const MAX_PAYLOAD = 1048576; // 1 MiB

    public const STATE_PENDING   = 'pending';
    public const STATE_PROCESSED = 'processed';
    public const STATE_ERROR     = 'error';

    // Useless serial numbers returned by some BIOS
    private const BAD_SERIALS = [
        '', '0', 'none', 'n/a', 'default string', 'to be filled by o.e.m.',
        'system serial number', 'chassis serial number', '123456789', '0123456789',
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('OneDrive report', 'OneDrive reports', $nb, 'onedrivestatus');
    }

    public static function getIcon()
    {
        return 'ti ti-inbox';
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    // ------------------------------------------------------------------
    // Reception
    // ------------------------------------------------------------------

    public function prepareInputForAdd($input)
    {
        $input = PluginOnedrivestatusConfig::rawInput($input);

        // The JSON document is sent base64 encoded, so that it is not altered
        // by the input sanitizing of GLPI 10.
        $payload = null;
        if (!empty($input['payload_b64']) && is_string($input['payload_b64'])) {
            $payload = base64_decode($input['payload_b64'], true);
        }

        if (!is_string($payload) || $payload === '') {
            Session::addMessageAfterRedirect(__('OneDrive report: missing payload', 'onedrivestatus'), false, ERROR);
            return false;
        }
        if (strlen($payload) > self::MAX_PAYLOAD) {
            Session::addMessageAfterRedirect(__('OneDrive report: payload too large', 'onedrivestatus'), false, ERROR);
            return false;
        }
        $data = json_decode($payload, true);
        if (!is_array($data) || !isset($data['sessions']) || !is_array($data['sessions'])) {
            Session::addMessageAfterRedirect(
                __('OneDrive report: invalid JSON or no "sessions" key', 'onedrivestatus'),
                false,
                ERROR
            );
            return false;
        }

        $computer = is_array($data['computer'] ?? null) ? $data['computer'] : [];
        $clean = [
            'name'    => mb_substr((string) ($computer['name'] ?? ($input['name'] ?? '')), 0, 255),
            'serial'  => mb_substr((string) ($computer['serial'] ?? ($input['serial'] ?? '')), 0, 255),
            'uuid'    => mb_substr((string) ($computer['uuid'] ?? ($input['uuid'] ?? '')), 0, 255),
            'source'  => mb_substr((string) ($data['source'] ?? ($input['source'] ?? 'script')), 0, 30),
            'payload' => $payload,
            'state'   => self::STATE_PENDING,
        ];

        if ($clean['name'] === '' && $clean['uuid'] === '' && $clean['serial'] === '') {
            Session::addMessageAfterRedirect(
                __('OneDrive report: computer not identified', 'onedrivestatus'),
                false,
                ERROR
            );
            return false;
        }

        return PluginOnedrivestatusConfig::dbInput($clean);
    }

    public function post_addItem()
    {
        $this->process();
        parent::post_addItem();
    }

    /**
     * Process the report and update states.
     *
     * @return bool
     */
    public function process()
    {
        /** @var DBmysql $DB */
        global $DB;

        // Read back from DB: unescaped values whatever the GLPI version
        if (!$this->getFromDB($this->getID())) {
            return false;
        }
        $data = json_decode((string) $this->fields['payload'], true);
        if (!is_array($data) || !is_array($data['sessions'] ?? null)) {
            return false;
        }

        $computer = self::findComputer(
            (string) $this->fields['uuid'],
            (string) $this->fields['serial'],
            (string) $this->fields['name']
        );

        if ($computer === null) {
            $DB->update(self::getTable(), [
                'state'   => self::STATE_ERROR,
                'message' => 'Computer not found in GLPI (uuid / serial number / name)',
            ], ['id' => $this->getID()]);
            return false;
        }

        $meta = [
            'source'         => $this->fields['source'],
            'date_report'    => self::normalizeDate($data['collected_at'] ?? null),
            'client_version' => (string) ($data['client_version'] ?? ''),
        ];

        $sessions = 0;
        $written  = 0;
        foreach ($data['sessions'] as $session) {
            if (is_array($session)) {
                $sessions++;
                $written += PluginOnedrivestatusStatus::syncSession($computer, $session, $meta);
            }
        }

        $DB->update(self::getTable(), [
            'state'        => self::STATE_PROCESSED,
            'computers_id' => $computer->getID(),
            'message'      => sprintf('%d session(s), %d account(s) updated', $sessions, $written),
        ], ['id' => $this->getID()]);

        return true;
    }

    /**
     * Find the computer: UUID, then serial number, then name (if unique).
     *
     * @param string $uuid
     * @param string $serial
     * @param string $name
     *
     * @return Computer|null
     */
    public static function findComputer($uuid, $serial, $name)
    {
        /** @var DBmysql $DB */
        global $DB;

        $base = ['is_deleted' => 0, 'is_template' => 0];
        $candidates = [];
        if ($uuid !== '') {
            $candidates[] = ['uuid' => $uuid];
        }
        if (!in_array(strtolower(trim($serial)), self::BAD_SERIALS, true)) {
            $candidates[] = ['serial' => $serial];
        }
        if ($name !== '') {
            $candidates[] = ['name' => $name];
        }

        foreach ($candidates as $criteria) {
            $iterator = $DB->request([
                'SELECT' => 'id',
                'FROM'   => 'glpi_computers',
                'WHERE'  => $base + PluginOnedrivestatusConfig::dbValue($criteria),
                'LIMIT'  => 2,
            ]);
            if (count($iterator) === 1) {
                $computer = new Computer();
                if ($computer->getFromDB($iterator->current()['id'])) {
                    return $computer;
                }
            }
        }
        return null;
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function normalizeDate($value)
    {
        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        if (!is_string($value) || $value === '') {
            return $now;
        }
        $ts = strtotime($value);
        // Invalid date or in the future (clock drift): use server time
        if ($ts === false || $ts > time() + 300) {
            return $now;
        }
        return date('Y-m-d H:i:s', $ts);
    }

    // ------------------------------------------------------------------
    // Search and form (diagnostics)
    // ------------------------------------------------------------------

    public function rawSearchOptions()
    {
        $tab = [];
        $table = self::getTable();
        $tab[] = ['id' => 'common', 'name' => self::getTypeName(2)];
        $tab[] = [
            'id' => 1, 'table' => $table, 'field' => 'name',
            'name' => __('Name'), 'datatype' => 'itemlink', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 2, 'table' => $table, 'field' => 'id',
            'name' => __('ID'), 'datatype' => 'number', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 3, 'table' => $table, 'field' => 'state',
            'name' => __('Processing', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 4, 'table' => $table, 'field' => 'message',
            'name' => __('Message', 'onedrivestatus'), 'datatype' => 'text', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 5, 'table' => $table, 'field' => 'source',
            'name' => __('Source', 'onedrivestatus'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 6, 'table' => $table, 'field' => 'serial',
            'name' => __('Serial number'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 7, 'table' => $table, 'field' => 'uuid',
            'name' => __('UUID'), 'datatype' => 'string', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 8, 'table' => 'glpi_computers', 'field' => 'name',
            'name' => Computer::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false,
        ];
        $tab[] = [
            'id' => 9, 'table' => $table, 'field' => 'date_creation',
            'name' => __('Creation date'), 'datatype' => 'datetime', 'massiveaction' => false,
        ];
        return $tab;
    }

    public function showForm($ID, array $options = [])
    {
        if (!$this->getFromDB($ID) || !$this->can($ID, READ)) {
            return false;
        }
        $decoded = json_decode((string) $this->fields['payload'], true);
        $pretty  = $decoded !== null
            ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) $this->fields['payload'];

        $computer_link = '';
        $computer = new Computer();
        if ($this->fields['computers_id'] && $computer->getFromDB($this->fields['computers_id'])) {
            $computer_link = $computer->getLink();
        }

        TemplateRenderer::getInstance()->display('@onedrivestatus/report_form.html.twig', [
            'item'          => $this,
            'fields'        => $this->fields,
            'date_h'        => Html::convDateTime($this->fields['date_creation']),
            'computer_link' => $computer_link,
            'pretty'        => $pretty,
            'canpurge'      => $this->can($ID, PURGE),
        ]);
        return true;
    }

    // ------------------------------------------------------------------
    // Automatic action
    // ------------------------------------------------------------------

    public static function cronInfo($name)
    {
        if ($name === 'cleanReports') {
            return ['description' => __('Purge old OneDrive raw reports', 'onedrivestatus')];
        }
        return [];
    }

    /**
     * @param CronTask $task
     *
     * @return int
     */
    public static function cronCleanReports(CronTask $task)
    {
        /** @var DBmysql $DB */
        global $DB;

        $days = (int) PluginOnedrivestatusConfig::getValue('report_retention_days', 30);
        if ($days <= 0) {
            return 0;
        }
        $limit = date('Y-m-d H:i:s', time() - $days * DAY_TIMESTAMP);
        $DB->delete(self::getTable(), ['date_creation' => ['<', $limit]]);
        $task->addVolume($DB->affectedRows());
        return 1;
    }
}
