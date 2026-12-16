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

use GuzzleHttp\Client;

/**
 * Microsoft 365 side of OneDrive, from Microsoft Graph
 * (getOneDriveUsageAccountDetail report).
 *
 * This does not tell whether a computer syncs, but gives the last real
 * activity on the user's OneDrive: useful to spot a broken client while
 * the computer still reports "signed in".
 */
class PluginOnedrivestatusCloudaccount extends CommonDBTM
{
    public static $rightname = 'plugin_onedrivestatus_status';

    public $dohistory = false;

    public static function getTypeName($nb = 0)
    {
        return _n('Microsoft 365 OneDrive account', 'Microsoft 365 OneDrive accounts', $nb, 'onedrivestatus');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    /**
     * Rows for the user tab, prepared for the template.
     *
     * @param User $user
     *
     * @return array
     */
    public static function getRowsForUser(User $user)
    {
        /** @var DBmysql $DB */
        global $DB;

        $inactive = (int) PluginOnedrivestatusConfig::getValue('inactive_days', 14);
        $rows = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['users_id' => $user->getID()]]) as $row) {
            $row['last_activity_h'] = $row['last_activity_date'] ? Html::convDate($row['last_activity_date']) : '';
            $row['is_inactive'] = $inactive > 0 && (
                !$row['last_activity_date']
                || strtotime($row['last_activity_date']) < time() - $inactive * DAY_TIMESTAMP
            );
            $row['storage_h'] = $row['storage_used'] !== null
                ? Toolbox::getSize((int) $row['storage_used'])
                    . ($row['storage_allocated'] ? ' / ' . Toolbox::getSize((int) $row['storage_allocated']) : '')
                : '';
            $row['refresh_h'] = Html::convDate($row['report_refresh_date']);
            $row['site_url'] = preg_match('#^https://#i', (string) $row['site_url']) ? $row['site_url'] : '';
            $rows[] = $row;
        }
        return $rows;
    }

    // ------------------------------------------------------------------
    // Microsoft Graph
    // ------------------------------------------------------------------

    /**
     * @return Client
     */
    private static function getHttpClient()
    {
        $options = ['timeout' => 60, 'connect_timeout' => 15];
        // Uses GLPI proxy settings
        if (method_exists('Toolbox', 'getGuzzleClient')) {
            return Toolbox::getGuzzleClient($options);
        }
        return new Client($options);
    }

    /**
     * Get an application token (client credentials flow).
     *
     * @return string
     */
    public static function getAccessToken()
    {
        $tenant = (string) PluginOnedrivestatusConfig::getValue('tenant_id', '');
        $client = (string) PluginOnedrivestatusConfig::getValue('client_id', '');
        $secret = PluginOnedrivestatusConfig::getClientSecret();

        if ($tenant === '' || $client === '' || $secret === '') {
            throw new RuntimeException(
                __('Microsoft Graph configuration is incomplete (tenant, client ID or secret).', 'onedrivestatus')
            );
        }

        $response = self::getHttpClient()->post(
            'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            [
                'form_params' => [
                    'client_id'     => $client,
                    'client_secret' => $secret,
                    'scope'         => 'https://graph.microsoft.com/.default',
                    'grant_type'    => 'client_credentials',
                ],
            ]
        );
        $data = json_decode((string) $response->getBody(), true);
        if (empty($data['access_token'])) {
            throw new RuntimeException(__('Unexpected token response from Microsoft Entra ID.', 'onedrivestatus'));
        }
        return $data['access_token'];
    }

    /**
     * Download the OneDrive usage report (CSV) and parse it.
     *
     * @return array
     */
    public static function fetchUsageReport()
    {
        $period = (string) PluginOnedrivestatusConfig::getValue('graph_period', 'D7');
        if (!in_array($period, ['D7', 'D30', 'D90', 'D180'], true)) {
            $period = 'D7';
        }
        $token = self::getAccessToken();

        // Graph answers with a 302 to the CSV file; Guzzle follows it
        // and drops the Authorization header (different host).
        $response = self::getHttpClient()->get(
            "https://graph.microsoft.com/v1.0/reports/getOneDriveUsageAccountDetail(period='{$period}')",
            ['headers' => ['Authorization' => 'Bearer ' . $token]]
        );

        return self::parseCsv((string) $response->getBody());
    }

    /**
     * @param string $csv
     *
     * @return array
     */
    public static function parseCsv($csv)
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv); // BOM
        $lines = preg_split('/\r\n|\n|\r/', trim((string) $csv));
        if (!$lines || $lines[0] === '') {
            return [];
        }
        $headers = str_getcsv(array_shift($lines), ',', '"', '\\');
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $values = str_getcsv($line, ',', '"', '\\');
            if (count($values) === count($headers)) {
                $rows[] = array_combine($headers, $values);
            }
        }
        return $rows;
    }

    /**
     * Import report rows into the local table.
     *
     * @param array|null $rows rows from fetchUsageReport(), fetched if null
     *
     * @return array ['total' => int, 'matched' => int, 'obfuscated' => bool]
     */
    public static function importUsage(?array $rows = null)
    {
        if ($rows === null) {
            $rows = self::fetchUsageReport();
        }
        $result = ['total' => 0, 'matched' => 0, 'obfuscated' => false];

        foreach ($rows as $r) {
            $upn = trim((string) ($r['Owner Principal Name'] ?? ''));
            if ($upn === '') {
                continue;
            }
            // With "Display concealed user names" enabled in the M365 admin
            // center, UPN are replaced by hashes.
            if (strpos($upn, '@') === false) {
                $result['obfuscated'] = true;
                continue;
            }
            $result['total']++;

            $users_id = PluginOnedrivestatusStatus::findUserId($upn, '');
            if ($users_id) {
                $result['matched']++;
            }

            $input = [
                'users_id'            => $users_id,
                'upn'                 => mb_substr($upn, 0, 255),
                'display_name'        => mb_substr((string) ($r['Owner Display Name'] ?? ''), 0, 255),
                'site_url'            => mb_substr((string) ($r['Site URL'] ?? ''), 0, 512),
                'is_deleted'          => strtolower((string) ($r['Is Deleted'] ?? '')) === 'true' ? 1 : 0,
                'last_activity_date'  => self::dateOrNull($r['Last Activity Date'] ?? ''),
                'file_count'          => self::intOrNull($r['File Count'] ?? ''),
                'active_file_count'   => self::intOrNull($r['Active File Count'] ?? ''),
                'storage_used'        => self::intOrNull($r['Storage Used (Byte)'] ?? ''),
                'storage_allocated'   => self::intOrNull($r['Storage Allocated (Byte)'] ?? ''),
                'report_refresh_date' => self::dateOrNull($r['Report Refresh Date'] ?? ''),
            ];

            $item = new self();
            if ($item->getFromDBByCrit(['upn' => PluginOnedrivestatusConfig::dbValue($input['upn'])])) {
                $input['id'] = $item->getID();
                $item->update(PluginOnedrivestatusConfig::dbInput($input));
            } else {
                $item->add(PluginOnedrivestatusConfig::dbInput($input));
            }
        }
        return $result;
    }

    /**
     * @param mixed $value
     *
     * @return string|null
     */
    private static function dateOrNull($value)
    {
        $value = trim((string) $value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /**
     * @param mixed $value
     *
     * @return int|null
     */
    private static function intOrNull($value)
    {
        $value = trim((string) $value);
        return ctype_digit($value) ? (int) $value : null;
    }

    // ------------------------------------------------------------------
    // Automatic action
    // ------------------------------------------------------------------

    public static function cronInfo($name)
    {
        if ($name === 'syncGraph') {
            return ['description' => __('Import OneDrive usage from Microsoft Graph', 'onedrivestatus')];
        }
        return [];
    }

    /**
     * @param CronTask $task
     *
     * @return int
     */
    public static function cronSyncGraph(CronTask $task)
    {
        if (!PluginOnedrivestatusConfig::getValue('graph_enabled', 0)) {
            $task->log(__('Microsoft Graph import is disabled in the plugin configuration.', 'onedrivestatus'));
            return 0;
        }
        try {
            $result = self::importUsage();
            $task->addVolume($result['total']);
            $task->log(sprintf(
                __('%1$d OneDrive accounts imported, %2$d matched to a GLPI user.', 'onedrivestatus'),
                $result['total'],
                $result['matched']
            ));
            if ($result['obfuscated']) {
                $task->log(__(
                    'Warning: user names are concealed in Microsoft 365 reports. Disable this option in the '
                    . 'Microsoft 365 admin center (Settings > Org settings > Reports).',
                    'onedrivestatus'
                ));
            }
            return 1;
        } catch (Throwable $e) {
            $task->log('Microsoft Graph: ' . $e->getMessage());
            return -1;
        }
    }
}
