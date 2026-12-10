<?php
/** Authentication settings use the installed Cacti catalog and settings table. */
function icct_auth_sections(): array
{
    global $settings;
    $sections = [];
    $section = 'auth_header';
    foreach ($settings['authentication'] as $name => $field) {
        if (in_array($field['method'], ['header', 'spacer'], true)) {
            $section = $name;
            $sections[$section] = ['label' => $field['friendly_name'], 'fields' => []];
        } else {
            $sections[$section]['fields'][$name] = $field;
        }
    }
    return $sections;
}
function icct_auth_values(): array
{
    $values = [];
    foreach (icct_auth_sections() as $section) {
        foreach ($section['fields'] as $name => $field) {
            $values[$name] = read_config_option($name, true);
        }
    }
    return $values;
}
function icct_auth_revision(array $values): string
{
    // Do not expose a reusable digest of a saved LDAP secret to the browser.
    return hash_hmac('sha256', serialize($values), session_id());
}
function icct_auth_validate(array $input): array
{
    $values = [];
    foreach (icct_auth_sections() as $section) {
        foreach ($section['fields'] as $name => $field) {
            $method = $field['method'];
            if ($method !== 'checkbox' && !array_key_exists($name, $input)) {
                throw new InvalidArgumentException('Missing field: ' . $field['friendly_name']);
            }
            $value = icct_backend_core_field_value($name, $field, $input[$name] ?? '');
            if ($method === 'textbox_password') {
                if (
                    !is_string($input[$name . '_confirm'] ?? null) ||
                    $value !== $input[$name . '_confirm']
                ) {
                    throw new InvalidArgumentException(
                        'Search Password and confirmation must match.',
                    );
                }
                if ($value === '') {
                    continue; // Native Cacti keeps saved secrets when left blank.
                }
            }
            if (
                isset($field['filter']) &&
                filter_var($value, $field['filter'], $field['options'] ?? []) === false
            ) {
                throw new InvalidArgumentException('Invalid ' . $field['friendly_name'] . '.');
            }
            $ranges = [
                'secpass_minlen' => [1, 99],
                'ldap_port' => [1, 65535],
                'ldap_port_ssl' => [1, 65535],
                'ldap_network_timeout' => [0, 99999],
                'ldap_bind_timeout' => [0, 99999],
            ];
            if (
                isset($ranges[$name]) &&
                (!ctype_digit($value) ||
                    (int) $value < $ranges[$name][0] ||
                    (int) $value > $ranges[$name][1])
            ) {
                throw new InvalidArgumentException(
                    'Enter a valid number for ' . $field['friendly_name'] . '.',
                );
            }
            if ($method === 'filepath' && $value !== '' && !is_valid_pathname($value)) {
                throw new InvalidArgumentException(
                    'Enter a valid path for ' . $field['friendly_name'] . '.',
                );
            }
            $values[$name] = $value;
        }
    }
    if (
        (int) $values['user_template'] > 0 &&
        in_array(
            (int) $values['user_template'],
            [(int) ($_SESSION['sess_user_id'] ?? 0), (int) $values['admin_user']],
            true,
        )
    ) {
        throw new InvalidArgumentException(
            'The current user or primary administrator cannot be the disabled template account.',
        );
    }
    return $values;
}
function icct_auth_write(array $values): void
{
    foreach ($values as $name => $value) {
        if (
            !db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', [
                $name,
                $value,
            ])
        ) {
            throw new RuntimeException('Authentication settings could not be saved.');
        }
    }
    if (($values['auth_method'] ?? '') === '2') {
        // DELETE, unlike TRUNCATE, participates in the save transaction.
        if (!db_execute('DELETE FROM user_auth_cache')) {
            throw new RuntimeException('Authentication cache could not be cleared.');
        }
    }
    if (!empty($values['user_template'])) {
        if (
            !db_execute_prepared('UPDATE user_auth SET enabled = ? WHERE id = ?', [
                '',
                $values['user_template'],
            ])
        ) {
            throw new RuntimeException('The template account could not be disabled.');
        }
    }
}
/** Match native settings notifications and replication after a successful local save. */
function icct_auth_after_save(array $values): array
{
    global $config;
    kill_session_var('sess_config_array');
    snmpagent_global_settings_update();
    api_plugin_hook_function('global_settings_update');
    $warnings = [];
    if ((int) $config['poller_id'] === 1) {
        require_once $config['base_path'] . '/lib/poller.php';
        $maxAge = (int) read_config_option('poller_interval') * 2;
        foreach (
            db_fetch_assoc(
                'SELECT id, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(last_status) AS age FROM poller WHERE id > 1 AND disabled = ""',
            )
            as $poller
        ) {
            if ((int) $poller['age'] > $maxAge) {
                $warnings[] =
                    'Data Collector ' .
                    $poller['id'] .
                    ' was not updated because its heartbeat is stale.';
                continue;
            }
            $connection = poller_connect_to_remote($poller['id']);
            $ok = (bool) $connection;
            if ($connection) {
                foreach ($values as $name => $value) {
                    if (
                        !db_execute_prepared(
                            'REPLACE INTO settings (name, value) VALUES (?, ?)',
                            [$name, $value],
                            false,
                            $connection,
                        )
                    ) {
                        $ok = false;
                        break;
                    }
                }
            }
            if (!$ok) {
                $warnings[] = 'Data Collector ' . $poller['id'] . ' could not be updated.';
            }
        }
    }
    return $warnings;
}
