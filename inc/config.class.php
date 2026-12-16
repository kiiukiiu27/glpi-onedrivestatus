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
 * Plugin configuration (single row, id = 1).
 */
class PluginOnedrivestatusConfig extends CommonDBTM
{
    public static $rightname = 'config';

    /** @var array|null */
    private static $cache = null;

    public static function getTypeName($nb = 0)
    {
        return __('OneDrive Status configuration', 'onedrivestatus');
    }

    /**
     * True when running on GLPI 10 (inputs are expected to be escaped).
     *
     * @return bool
     */
    public static function isLegacyGlpi()
    {
        return version_compare(GLPI_VERSION, '11.0.0-dev', '<');
    }

    /**
     * Prepare data for CommonDBTM::add()/update():
     * GLPI 10 expects DB-escaped values, GLPI 11 raw values.
     *
     * @param array $input
     *
     * @return array
     */
    public static function dbInput(array $input)
    {
        if (!self::isLegacyGlpi()) {
            return $input;
        }
        /** @var DBmysql $DB */
        global $DB;
        // Explicit escaping: GLPI 10 Sanitizer::dbEscapeRecursive() skips strings
        // that "look escaped", e.g. a Windows login such as DOMAIN\rh.
        foreach ($input as $key => $value) {
            if (is_string($value)) {
                $input[$key] = $DB->escape($value);
            } elseif (is_array($value)) {
                $input[$key] = self::dbInput($value);
            }
        }
        return $input;
    }

    /**
     * Escape a value used in DB iterator criteria.
     * GLPI 10 does not escape criteria values (they are expected to be
     * sanitized already); GLPI 11 does.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function dbValue($value)
    {
        if (!self::isLegacyGlpi()) {
            return $value;
        }
        /** @var DBmysql $DB */
        global $DB;
        if (is_array($value)) {
            return array_map([self::class, 'dbValue'], $value);
        }
        return is_string($value) ? $DB->escape($value) : $value;
    }

    /**
     * Revert GLPI 10 input sanitization (no-op on GLPI 11).
     *
     * @param mixed $value
     *
     * @return mixed
     */
    public static function rawInput($value)
    {
        if (self::isLegacyGlpi()) {
            return \Glpi\Toolbox\Sanitizer::unsanitize($value);
        }
        return $value;
    }

    /**
     * @return array
     */
    public static function getConfig()
    {
        if (self::$cache === null) {
            $config = new self();
            self::$cache = $config->getFromDB(1) ? $config->fields : [];
        }
        return self::$cache;
    }

    /**
     * @param string $key
     * @param mixed  $default
     *
     * @return mixed
     */
    public static function getValue($key, $default = null)
    {
        $config = self::getConfig();
        return (isset($config[$key]) && $config[$key] !== '') ? $config[$key] : $default;
    }

    /**
     * @return string
     */
    public static function getClientSecret()
    {
        $secret = (string) self::getValue('client_secret', '');
        if ($secret === '') {
            return '';
        }
        return (string) (new GLPIKey())->decrypt($secret);
    }

    public static function clearCache()
    {
        self::$cache = null;
    }

    public function prepareInputForUpdate($input)
    {
        $allowed = [
            'id', 'graph_enabled', 'tenant_id', 'client_id', 'client_secret',
            'graph_period', 'stale_hours', 'inactive_days', 'report_retention_days',
        ];
        $clear_secret = !empty($input['_clear_secret']);
        $input = array_intersect_key($input, array_flip($allowed));

        // The secret is only replaced when a new one is typed
        if (array_key_exists('client_secret', $input)) {
            $secret = (string) self::rawInput($input['client_secret']);
            if ($secret === '') {
                unset($input['client_secret']);
            } else {
                $input['client_secret'] = (new GLPIKey())->encrypt($secret);
            }
        }
        if ($clear_secret) {
            $input['client_secret'] = '';
        }
        foreach (['stale_hours', 'inactive_days', 'report_retention_days'] as $int) {
            if (isset($input[$int])) {
                $input[$int] = max(0, (int) $input[$int]);
            }
        }
        if (isset($input['graph_enabled'])) {
            $input['graph_enabled'] = (int) (bool) $input['graph_enabled'];
        }
        if (isset($input['graph_period']) && !in_array($input['graph_period'], ['D7', 'D30', 'D90', 'D180'], true)) {
            $input['graph_period'] = 'D7';
        }
        self::clearCache();
        return $input;
    }

    public function post_updateItem($history = true)
    {
        self::clearCache();
        parent::post_updateItem($history);
    }

    /**
     * Display the configuration form.
     */
    public function showConfigForm()
    {
        $this->getFromDB(1);
        $fields = $this->fields;
        $has_secret = !empty($fields['client_secret']);
        unset($fields['client_secret']);

        \Glpi\Application\View\TemplateRenderer::getInstance()->display('@onedrivestatus/config.html.twig', [
            'item'       => $this,
            'fields'     => $fields,
            'has_secret' => $has_secret,
            'action'     => self::getFormURL(),
            'periods'    => [
                'D7'   => __('7 days', 'onedrivestatus'),
                'D30'  => __('30 days', 'onedrivestatus'),
                'D90'  => __('90 days', 'onedrivestatus'),
                'D180' => __('180 days', 'onedrivestatus'),
            ],
            'report_itemtype' => PluginOnedrivestatusReport::class,
        ]);
    }
}
