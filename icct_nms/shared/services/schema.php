<?php

/** Lifecycle-only schema creation. Ordinary requests never create or repair tables. */
function icct_nms_schema_install()
{
    // Create the base tables before migrations inspect them. A failed statement must stop the upgrade.
    $sql = file_get_contents(__DIR__ . '/../database/schema.sql');
    $sql = preg_replace('/^--.*$/m', '', $sql);
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '' && !db_execute($statement)) {
            throw new RuntimeException(
                'ICCT NMS schema installation failed. Check Cacti database logs.',
            );
        }
    }
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_netflow_files LIKE 'payload_key'")) {
        icct_nms_schema_execute(
            'ALTER TABLE plugin_icct_nms_netflow_files ADD payload_key CHAR(64) DEFAULT NULL',
        );
    }
    if (!db_fetch_cell("SHOW INDEX FROM plugin_icct_nms_netflow_files WHERE Key_name='capture_payload'")) {
        icct_nms_schema_execute(
            'ALTER TABLE plugin_icct_nms_netflow_files ADD UNIQUE KEY capture_payload(payload_key)',
        );
    }
    $metaValue = db_fetch_row("SHOW COLUMNS FROM plugin_icct_nms_meta LIKE 'meta_value'");
    if (strtolower($metaValue['Type'] ?? '') === 'text') {
        icct_nms_schema_execute('ALTER TABLE plugin_icct_nms_meta MODIFY meta_value MEDIUMTEXT NOT NULL');
    }
    // Older records remain unchanged: absent evidence is displayed as not recorded.
    foreach (
        [
            'incident_key' => 'CHAR(32) NULL',
            'details_json' => 'MEDIUMTEXT NULL',
            'alarm_key' => 'CHAR(64) NULL',
            'alarm_occurrence' => 'INT UNSIGNED NULL',
        ]
        as $column => $definition
    ) {
        if (
            !db_fetch_cell(
                "SHOW COLUMNS FROM plugin_icct_nms_port_alarm_events LIKE '" . $column . "'",
            )
        ) {
            icct_nms_schema_execute(
                'ALTER TABLE plugin_icct_nms_port_alarm_events ADD `' .
                    $column .
                    '` ' .
                    $definition,
            );
        }
    }
    if (
        !db_fetch_cell(
            "SHOW INDEX FROM plugin_icct_nms_port_alarm_events WHERE Key_name='incident_history'",
        )
    ) {
        icct_nms_schema_execute(
            'ALTER TABLE plugin_icct_nms_port_alarm_events ADD KEY incident_history(host_id,incident_key,id)',
        );
    }
    foreach (['severity_codes', 'facility_codes', 'match_strings'] as $column) {
        if (
            !db_fetch_cell(
                "SHOW COLUMNS FROM plugin_icct_nms_syslog_devices LIKE '" . $column . "'",
            )
        ) {
            if (
                !db_execute(
                    'ALTER TABLE plugin_icct_nms_syslog_devices ADD `' .
                        $column .
                        '` TEXT DEFAULT NULL',
                )
            ) {
                throw new RuntimeException('Syslog filter upgrade failed.');
            }
        }
    }
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_alarms LIKE 'source_address'")) {
        icct_nms_schema_execute(
            'ALTER TABLE plugin_icct_nms_alarms ADD source_address VARCHAR(45) NULL',
        );
    }
    icct_nms_schema_execute(
        "INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES('syslog_dedupe_seconds','60',NOW())",
    );
    // Preserve received history; the CLI worker normalizes existing rows into the common journal.
    foreach (
        [
            'alarm_key' => 'CHAR(64) NULL',
            'synced_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'timestamp_kind' => "VARCHAR(24) NOT NULL DEFAULT 'legacy-reported'",
            'receiver_time' => 'DATETIME NULL',
            'raw_message' => 'MEDIUMTEXT NULL',
        ]
        as $column => $definition
    ) {
        if (
            !db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_syslog_events LIKE '" . $column . "'")
        ) {
            icct_nms_schema_execute(
                'ALTER TABLE plugin_icct_nms_syslog_events ADD `' . $column . '` ' . $definition,
            );
        }
    }
    // Avoid locking the full event history on every passive-fault worker cycle.
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_syslog_events LIKE 'fault_pending'")) {
        icct_nms_schema_execute('ALTER TABLE plugin_icct_nms_syslog_events ADD COLUMN fault_pending TINYINT AS (synced_count < repeat_count) VIRTUAL');
    }
    foreach (['fault_pending_id' => 'fault_pending,id',
              'occurrence_lookup' => 'host_id,fingerprint,event_origin,transport,repeat_count',
              'restart_lookup' => 'host_id,message(96)',
              'capture_history' => 'host_id,event_time,id,event_origin,transport,repeat_count'] as $index => $fields) {
        if (!db_fetch_cell("SHOW INDEX FROM plugin_icct_nms_syslog_events WHERE Key_name='$index'")) {
            icct_nms_schema_execute("ALTER TABLE plugin_icct_nms_syslog_events ADD INDEX $index ($fields)");
        }
    }
    $eventAlarmIndex = db_fetch_row(
        "SHOW INDEX FROM plugin_icct_nms_syslog_events WHERE Key_name='fault_key'",
    );
    if (!$eventAlarmIndex || (int) $eventAlarmIndex['Non_unique'] === 0) {
        // Trap notifications have no Syslog facility or severity. Grouped alarms may link several events.
        $drop = $eventAlarmIndex ? 'DROP INDEX fault_key, ' : '';
        icct_nms_schema_execute(
            'ALTER TABLE plugin_icct_nms_syslog_events ' .
                $drop .
                'ADD KEY fault_key(alarm_key), ' .
                'MODIFY facility_code TINYINT UNSIGNED NULL, MODIFY facility VARCHAR(32) NULL, ' .
                'MODIFY severity_code TINYINT UNSIGNED NULL, MODIFY severity VARCHAR(16) NULL, ' .
                'MODIFY nms_severity VARCHAR(16) NULL',
        );
    }
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_alarms LIKE 'graph_id'")) {
        if (
            !db_execute(
                'ALTER TABLE plugin_icct_nms_alarms ADD graph_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER source',
            )
        ) {
            throw new RuntimeException('Alarm graph ownership migration failed.');
        }
    }
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_alarm_history LIKE 'snapshot_json'")) {
        if (
            !db_execute(
                'ALTER TABLE plugin_icct_nms_alarm_history ADD snapshot_json MEDIUMTEXT DEFAULT NULL AFTER note',
            )
        ) {
            throw new RuntimeException('Alarm history snapshot migration failed.');
        }
    }
    // Start immutable history snapshots from current saved facts; never invent past content.
    foreach (
        db_fetch_assoc(
            'SELECT a.* FROM plugin_icct_nms_alarms a WHERE NOT EXISTS(SELECT 1 FROM ' .
                'plugin_icct_nms_alarm_history h WHERE h.alarm_key=a.alarm_key AND h.snapshot_json IS ' .
                'NOT NULL)',
        )
        as $alarm
    ) {
        $snapshot = array_intersect_key(
            $alarm,
            array_flip([
                'name',
                'description',
                'fix',
                'severity',
                'state',
                'occurrences',
                'acknowledged',
                'escalated',
                'ticket_state',
            ]),
        );
        if (
            !db_execute_prepared(
                'INSERT INTO plugin_icct_nms_alarm_history(alarm_key,event,actor_id,note,snapshot_json,created_at) VALUES(?,?,0,?,?,NOW())',
                [
                    $alarm['alarm_key'],
                    'Current observation',
                    'History snapshots started from the current saved observation.',
                    json_encode($snapshot, JSON_THROW_ON_ERROR),
                ],
            )
        ) {
            throw new RuntimeException('Alarm history baseline could not be saved.');
        }
    }
    // Saved rule descriptions, including intentionally blank values, are operator settings.
    // Populate descriptions when creating rules, never during a schema upgrade.
    icct_nms_schema_diagnostic_profile_migration();
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_diagnostic_jobs LIKE 'request_json'")) {
        icct_nms_schema_execute('ALTER TABLE plugin_icct_nms_diagnostic_jobs ADD request_json MEDIUMTEXT DEFAULT NULL');
    }
    icct_nms_schema_sites_migration();
    icct_nms_schema_rack_catalogue_migration();
    icct_nms_schema_missing_preset_racks();
    icct_nms_schema_syslog_availability_migration();
    require_once __DIR__ . '/netflow_alarm_migration.php';
    icct_nms_schema_netflow_alarm_migration();
    require_once __DIR__ . '/../../protocols/shared/services/protocol_seed.php';
    require_once __DIR__ . '/ntp_fault_migration.php';
    icct_nms_schema_ntp_faults();
    icct_nms_seed_protocol_presets();
    require_once __DIR__ . '/../../presets/services/preset_seed.php';
    icct_nms_seed_inventory_presets();
    if (
        !db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_ntp_monitors LIKE 'method'") ||
        !db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_ntp_monitor_state LIKE 'sample_json'")
    ) {
        throw new RuntimeException(
            'NTP monitor schema is incompatible; review the existing monitor tables before upgrading.',
        );
    }
    icct_nms_schema_execute(
        "REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES('icct_nms_ntp_monitor_schema_version','1',NOW())",
    );
    require_once __DIR__ . '/../../protocols/ntp/services/ntp_migration.php';
    icct_nms_ntp_native_migrate();
    require_once __DIR__ . '/../../protocols/ntp/services/ntp_direct_migration.php';
    icct_nms_ntp_direct_migrate();
    require_once __DIR__ . '/../../protocols/netflow/services/netflow_native.php';
    icct_nms_netflow_native_migrate();
    require_once __DIR__ . '/../../installation/services/ssh_install.php';
    icct_nms_ssh_install_templates();
    icct_nms_schema_execute(
        "INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES('ssh_schema_version','1',NOW())",
    );
    if (
        !db_execute_prepared(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['icct_nms_schema_version', '1.2.11'],
        )
    ) {
        throw new RuntimeException('ICCT NMS schema version could not be saved.');
    }
}

/** Lifecycle migration from the retired grouping feature to native site ownership. */
function icct_nms_schema_sites_migration()
{
    $legacy = (bool) db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_racks LIKE 'node_id'");
    if (!$legacy) {
        return;
    }
    $groups = array_column(
        db_fetch_assoc('SELECT id,site_id FROM plugin_icct_nms_rack_nodes'),
        'site_id',
        'id',
    );
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_racks LIKE 'site_id'")) {
        icct_nms_schema_execute(
            "ALTER TABLE plugin_icct_nms_racks ADD site_id INT UNSIGNED NOT NULL DEFAULT 0, ADD profile_id VARCHAR(16) NOT NULL DEFAULT ''",
        );
    }
    icct_nms_schema_execute(
        'UPDATE plugin_icct_nms_racks r JOIN plugin_icct_nms_rack_nodes n ON n.id=r.node_id LEFT ' .
            'JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT(\'node_rack_profile_\',n.id) SET ' .
            'r.site_id=n.site_id,r.profile_id=COALESCE(m.meta_value,\'\')',
    );
    if (db_fetch_cell('SELECT COUNT(*) FROM plugin_icct_nms_racks WHERE site_id=0')) {
        throw new RuntimeException('A legacy rack has no site. Restore its site before upgrading.');
    }
    foreach (
        db_fetch_assoc(
            "SELECT meta_key,meta_value FROM plugin_icct_nms_meta WHERE meta_key LIKE 'dashboard_user_%'",
        )
        as $row
    ) {
        $value = json_decode($row['meta_value'], true);
        if (!is_array($value)) {
            continue;
        }
        $convert = static function ($dashboard) use ($value, $groups) {
            if (!isset($dashboard['site_id'])) {
                $dashboard['site_id'] =
                    ($value['node_scope'] ?? '') === 'preset'
                        ? (int) ($groups[(int) ($dashboard['node_id'] ?? 0)] ?? 0)
                        : (int) ($dashboard['node_id'] ?? 0);
            }
            unset($dashboard['node_id']);
            return $dashboard;
        };
        $value['dashboards'] = array_map($convert, $value['dashboards'] ?? []);
        if (isset($value['deleted']['dashboard'])) {
            $value['deleted']['dashboard'] = $convert($value['deleted']['dashboard']);
        }
        unset($value['node_scope']);
        $value['site_scope'] = 'native';
        if (
            !db_execute_prepared('UPDATE plugin_icct_nms_meta SET meta_value=? WHERE meta_key=?', [
                json_encode($value, JSON_THROW_ON_ERROR),
                $row['meta_key'],
            ])
        ) {
            throw new RuntimeException('Dashboard migration failed.');
        }
    }
    icct_nms_schema_execute(
        "DELETE FROM plugin_icct_nms_meta WHERE meta_key LIKE 'device_node_id_%' OR meta_key LIKE 'node_rack_profile_%'",
    );
    icct_nms_schema_execute(
        'ALTER TABLE plugin_icct_nms_racks DROP INDEX node_rack, DROP COLUMN node_id, ADD KEY site_profile(site_id,profile_id,rack_number)',
    );
    icct_nms_schema_execute('DROP TABLE plugin_icct_nms_rack_nodes');
}
function icct_nms_schema_execute($sql)
{
    if (!db_execute($sql)) {
        throw new RuntimeException('Site/rack migration failed. Check the Cacti database log.');
    }
}

/** Repair presets saved by older releases even after the catalogue migration ran.
 * Only create missing physical racks; existing IDs, capacity and placements stay intact.
 * Called by installation/upgrade, never by ordinary page reads.
 */
function icct_nms_schema_missing_preset_racks()
{
    $lock =
        'icct_backend_racks_' .
        substr(hash('sha256', (string) db_fetch_cell('SELECT DATABASE()')), 0, 32);
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Rack upgrade is busy. Retry shortly.');
    }
    try {
        icct_nms_schema_execute('START TRANSACTION');
        $raw = (string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['rack_profiles'],
        );
        $profiles = $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
        foreach ($profiles as $key => $profile) {
            if (
                db_fetch_cell_prepared(
                    'SELECT id FROM plugin_icct_nms_racks WHERE profile_id=? LIMIT 1',
                    [$key],
                )
            ) {
                continue;
            }
            if (
                !is_string($key) ||
                !preg_match('/^[a-f0-9]{16}$/D', $key) ||
                !is_array($profile) ||
                !is_string($profile['name'] ?? null) ||
                trim($profile['name']) === '' ||
                strlen($profile['name']) > 600 ||
                filter_var($profile['unit_count'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => 100],
                ]) === false
            ) {
                throw new RuntimeException(
                    'A saved rack preset is invalid. Correct its name and capacity in Presets before upgrading.',
                );
            }
            if (
                !db_execute_prepared(
                    'INSERT INTO plugin_icct_nms_racks(site_id,profile_id,rack_number,name,unit_count,updated_by,updated_at) VALUES(0,?,1,?,?,0,NOW())',
                    [$key, $profile['name'], (int) $profile['unit_count']],
                )
            ) {
                throw new RuntimeException(
                    'Saved rack presets could not be synchronized. Check the Cacti database log.',
                );
            }
        }
        icct_nms_schema_execute('COMMIT');
    } catch (Throwable $failure) {
        db_execute('ROLLBACK');
        throw $failure;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Convert legacy site/group copies to one catalogue row per physical rack.
 * Keep occupied rack IDs, reservations and placements; remove only empty copies.
 */
function icct_nms_schema_rack_catalogue_migration()
{
    if (
        db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
            'rack_catalogue_v1',
        ])
    ) {
        return;
    }
    $lock =
        'icct_backend_racks_' .
        substr(hash('sha256', (string) db_fetch_cell('SELECT DATABASE()')), 0, 32);
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Rack upgrade is busy. Retry shortly.');
    }
    $execute = static function ($sql, $args = []) {
        if (!db_execute_prepared($sql, $args)) {
            throw new RuntimeException('Rack catalogue upgrade failed.');
        }
    };
    try {
        $execute('START TRANSACTION');
        $raw = (string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['rack_profiles'],
        );
        $profiles = $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : [];
        $racks = db_fetch_assoc('SELECT * FROM plugin_icct_nms_racks ORDER BY id');
        $execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
            [
                'rack_catalogue_backup',
                json_encode(['profiles' => $profiles, 'racks' => $racks], JSON_THROW_ON_ERROR),
            ],
        );
        $groups = [];
        foreach ($racks as $rack) {
            $groups[$rack['profile_id']][] = $rack;
        }
        $names = array_map(static fn($p) => strtolower($p['name']), $profiles);
        foreach ($groups as $key => $copies) {
            $occupied = [];
            foreach ($copies as $rack) {
                $used =
                    (int) db_fetch_cell_prepared(
                        'SELECT COUNT(*) FROM plugin_icct_nms_rack_devices WHERE rack_id=?',
                        [$rack['id']],
                    ) ||
                    (int) db_fetch_cell_prepared(
                        "SELECT COUNT(*) FROM plugin_icct_nms_meta WHERE (meta_key LIKE 'rack_peripheral_%' AND meta_value=?) OR (meta_key=? AND meta_value!='[]')",
                        [(string) $rack['id'], 'rack_reserved_' . $rack['id']],
                    );
                if ($used) {
                    $occupied[] = $rack;
                }
            }
            $keep = $occupied ?: [$copies[0]];
            $kept = array_column($keep, 'id');
            foreach ($copies as $rack) {
                if (!in_array($rack['id'], $kept, true)) {
                    $execute('DELETE FROM plugin_icct_nms_meta WHERE meta_key=?', [
                        'rack_reserved_' . $rack['id'],
                    ]);
                    $execute('DELETE FROM plugin_icct_nms_racks WHERE id=?', [$rack['id']]);
                }
            }
            foreach ($keep as $number => $rack) {
                $profileKey =
                    $number === 0 && isset($profiles[$key]) ? $key : bin2hex(random_bytes(8));
                $base = $profiles[$key]['name'] ?? $rack['name'];
                $name = $base;
                if ($profileKey !== $key) {
                    $suffix = 2;
                    while (in_array(strtolower($name), $names, true)) {
                        $name = mb_substr($base, 0, 135) . ' ' . $suffix++;
                    }
                    $names[] = strtolower($name);
                }
                $profiles[$profileKey] = [
                    'name' => $name,
                    'rack_count' => 1,
                    'unit_count' => (int) ($profiles[$key]['unit_count'] ?? $rack['unit_count']),
                ];
                $execute(
                    'UPDATE plugin_icct_nms_racks SET site_id=0,profile_id=?,rack_number=1,name=?,unit_count=? WHERE id=?',
                    [$profileKey, $name, $profiles[$profileKey]['unit_count'], $rack['id']],
                );
            }
        }
        foreach ($profiles as $key => &$profile) {
            $profile['rack_count'] = 1;
            if (
                !db_fetch_cell_prepared(
                    'SELECT id FROM plugin_icct_nms_racks WHERE profile_id=? LIMIT 1',
                    [$key],
                )
            ) {
                $execute(
                    'INSERT INTO plugin_icct_nms_racks(site_id,profile_id,rack_number,name,unit_count,updated_by,updated_at) VALUES(0,?,1,?,?,0,NOW())',
                    [$key, $profile['name'], $profile['unit_count']],
                );
            }
        }
        unset($profile);
        $execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['rack_profiles', json_encode($profiles, JSON_THROW_ON_ERROR)],
        );
        $execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
            ['rack_catalogue_v1', '1'],
        );
        $execute('COMMIT');
    } catch (Throwable $failure) {
        $execute('ROLLBACK');
        throw $failure;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function icct_nms_schema_diagnostic_profile_migration()
{
    foreach (
        [
            ['diagnostic_profiles', 'arp_interface', "VARCHAR(15) NOT NULL DEFAULT ''"],
            ['diagnostic_profiles', 'pathchar_hops', 'TINYINT UNSIGNED NOT NULL DEFAULT 20'],
            ['diagnostic_profiles', 'pathchar_timeout', 'SMALLINT UNSIGNED NOT NULL DEFAULT 60'],
        ]
        as [$table, $column, $definition]
    ) {
        if (
            !db_fetch_cell(
                'SHOW COLUMNS FROM plugin_icct_nms_' . $table . " LIKE '" . $column . "'",
            )
        ) {
            icct_nms_schema_execute(
                'ALTER TABLE plugin_icct_nms_' . $table . ' ADD ' . $column . ' ' . $definition,
            );
        }
    }
}

/** Syslog-only additive upgrade; safe to rerun on an existing installation. */
function icct_nms_schema_syslog_availability_migration()
{
    if (
        !db_execute(
            "CREATE TABLE IF NOT EXISTS `plugin_icct_nms_syslog_availability_state` (\n  `host_id` " .
                "mediumint(8) unsigned NOT NULL,\n  `last_status` tinyint(3) unsigned NOT NULL DEFAULT 0,\n" .
                "  `last_disabled` tinyint(3) unsigned NOT NULL DEFAULT 0,\n  `initialized_at` datetime " .
                "NOT NULL,\n  `last_changed_at` datetime DEFAULT NULL,\n  `updated_at` datetime NOT NULL,\n" .
                "  PRIMARY KEY (`host_id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 " .
                'COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;',
        )
    ) {
        throw new RuntimeException('Syslog availability state migration failed.');
    }
    if (!db_fetch_cell("SHOW COLUMNS FROM plugin_icct_nms_syslog_events LIKE 'event_origin'")) {
        if (
            !db_execute(
                "ALTER TABLE plugin_icct_nms_syslog_events ADD event_origin VARCHAR(16) NOT NULL DEFAULT 'syslog' AFTER host_id",
            )
        ) {
            throw new RuntimeException('Syslog event-origin migration failed.');
        }
    }
    if (
        !db_fetch_cell("SHOW INDEX FROM plugin_icct_nms_syslog_events WHERE Key_name='origin_time'")
    ) {
        if (
            !db_execute(
                'ALTER TABLE plugin_icct_nms_syslog_events ADD KEY origin_time(event_origin,event_time)',
            )
        ) {
            throw new RuntimeException('Syslog event-origin index migration failed.');
        }
    }
}
