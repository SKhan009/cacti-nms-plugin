<?php

require_once __DIR__ . '/onboarding_snapshot.php';
require_once __DIR__ . '/ssh_graph_sync.php';
require_once __DIR__ . '/../../../presets/services/device_type_service.php';
require_once __DIR__ . '/../../../protocols/shared/services/protocol_preset_service.php';
require_once __DIR__ . '/../../../protocols/syslog/services/syslog_service.php';
require_once __DIR__ . '/../../../protocols/netflow/services/netflow_service.php';
require_once __DIR__ . '/../../../protocols/ntp/services/ntp_service.php';

/** Apply only an explicit subset of the preset. Legacy network extras remain neighbour-only. */
function icct_nms_automation_selection(array $type, array $network): array
{
    if ($type && is_array($network['onboard_selection'] ?? null)) {
        $enabled = $type['protocols'] ?? [];
        $type['configured_protocols'] ??= $enabled;
        $type['protocols'] = array_values(array_intersect($enabled, $network['onboard_selection']));
    }
    $extras = array_intersect($network['onboard_protocols'] ?? [], ['cdp', 'lldp']);
    if (in_array('snmp', $type['protocols'] ?? [], true)) {
        $extras = array_merge($extras, array_intersect(['cdp','lldp'], $type['discovery_methods'] ?? [],
            $network['wizard_selection'] ?? ['cdp','lldp']));
    }
    if (($network['discovery_mode'] ?? '') === 'ssh') {
        $extras = [];
        if ($type) $type['protocols'] = array_values(array_diff($type['protocols'] ?? [], ['snmp','cdp','lldp']));
    }
    $observations = array_intersect(['arp','fdb','routes'], array_merge(
        $network['scan_methods'] ?? [], $type['discovery_methods'] ?? []));
    if (($network['discovery_mode'] ?? '') === 'ssh') $observations = [];
    return [$type, array_values(array_unique(array_merge($type['protocols'] ?? [], $extras))), array_values($observations)];
}

/** The native collector owns the host, its verified SNMP settings and its matched template. */
function icct_nms_automation_defaults(int $networkId): array
{
    $network = $networkId ? json_decode((string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['discovery_network_' . $networkId]
    ), true) : [];
    $type = !empty($network['onboard_type']) ? (icct_nms_device_types()[$network['onboard_type']] ?? []) : [];
    return icct_nms_automation_selection($type, $network ?: []);
}

function icct_nms_link_automation_network(int $id, int $networkId): void
{
    if ($networkId > 0) {
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())
             ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['automation_network_for_host_' . $id, $networkId]
        );
    }
}

function icct_nms_automation_host_created(array $host, int $networkId, ?array $chosenType = null, ?array $wizardSelection = null, array $observed = []): void
{
    $id = (int) $host['id'];
    $lock = 'icct_onboarding_' . $id;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('Device onboarding is busy. Retry shortly.');
    }
    try {
        icct_nms_automation_apply_defaults($host, $networkId, $chosenType, $wizardSelection, $observed);
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function icct_nms_automation_apply_defaults(array $host, int $networkId, ?array $chosenType, ?array $wizardSelection = null, array $observed = []): void
{
    $id = (int) $host['id'];
    $snapshot = icct_nms_onboarding_snapshot($id);
    icct_nms_link_automation_network($id, (int) ($snapshot['network_id'] ?? $networkId));
    if ($networkId > 0) {
        icct_backend_category_execute(
            "UPDATE plugin_icct_nms_scan_results r JOIN plugin_icct_nms_scan_jobs j ON j.id=r.job_id
             SET r.host_id=? WHERE j.network_id=? AND j.poller_id=? AND r.address=? AND r.host_id=0 AND r.state='observed'",
            [$id, $networkId, (int) $host['poller_id'], $host['hostname']]
        );
    }
    $statusKey = 'automation_onboarding_' . $id;
    $status = json_decode((string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$statusKey]), true) ?: [];
    if (!empty($status['complete'])) return;
    if (!$snapshot) {
        [$type, $selected, $observations] = icct_nms_automation_defaults($networkId);
        if ($chosenType !== null) {
            $type = $chosenType;
            $network = json_decode((string) db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['discovery_network_' . $networkId]), true) ?: [];
            if ($wizardSelection !== null) {
                // The wizard saves additional protocols separately, with their own credentials.
                $network['wizard_selection'] = $network['onboard_selection'] = $wizardSelection;
                $network['onboard_protocols'] = array_intersect($network['onboard_protocols'] ?? [], $wizardSelection);
            }
            [$type, $selected, $observations] = icct_nms_automation_selection($type, $network);
        }
        // A network can request neighbour collection without assigning a Device Type.
        if (!$type && $observed) {
            $extras = array_intersect(['cdp','lldp'], $observed, $wizardSelection ?? $observed);
            $selected = array_values(array_unique(array_merge($selected, $extras)));
            $observations = array_intersect(['arp','fdb','routes'], $observed);
        }
        if (($wizardSelection !== null && !in_array('snmp', $wizardSelection, true)) ||
            ($type && !in_array('snmp', $selected, true))) {
            $observations = [];
        }
        if (!$type && !$selected && !$observations) return;
        if ($type) {
            $global = icct_nms_protocol_presets();
            foreach (array_unique(array_merge($selected, $type['configured_protocols'] ?? [])) as $protocol) {
                $type['protocol_settings'][$protocol] = array_replace($global[$protocol] ?? [], $type['protocol_settings'][$protocol] ?? []);
            }
        }
        $snapshot = ['type'=>$type, 'protocols'=>$selected, 'observations'=>array_values($observations), 'network_id'=>$networkId];
        icct_nms_onboarding_insert_meta('automation_preset_' . $id, json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
    $type = $snapshot['type'];
    $selected = $snapshot['protocols'];
    $done = $status['done'] ?? [];
    $pending = $status['pending'] ?? [];
    $errors = [];
    if ($type) {
        icct_backend_category_execute(
            "INSERT INTO plugin_icct_nms_device_classification
             (host_id,category_id,device_type,device_role,assignment_source,updated_by,updated_at)
             VALUES(?,?,?,'','automation',0,NOW()) ON DUPLICATE KEY UPDATE host_id=VALUES(host_id)",
            [$id, $type['category_id'], $type['name']]
        );
    }
    if ($type && empty($done['metadata'])) {
        // Save empty lists too: an intentionally empty preset must not inherit future alarms.
        foreach (['fault_rules'=>'fault_rules_', 'passive_rules'=>'passive_fault_rules_', 'netflow_rules'=>'netflow_fault_rules_'] as $group=>$prefix) {
            icct_nms_onboarding_insert_meta($prefix . $id, json_encode($type['alarms'][$group] ?? [], JSON_THROW_ON_ERROR));
        }
        if (!empty($type['port_settings'])) {
            icct_nms_onboarding_insert_meta('port_monitoring_' . $id,
                json_encode(['enabled'=>$type['port_settings']['enabled'], 'ports'=>[]], JSON_THROW_ON_ERROR));
        }
        icct_nms_onboarding_insert_meta('icct_cross_launch_' . $id, $type['cross_launch_url'] ?? '');
        if ($chosenType === null && !empty($type['notes'])) {
            icct_backend_category_execute("UPDATE host SET notes=? WHERE id=? AND (notes='' OR notes='Added by Cacti Automation')", [$type['notes'], $id]);
        }
        // Freeze inherited fields, including the SNMP profile that actually succeeded in Cacti.
        foreach (array_unique(array_merge($type['configured_protocols'] ?? [], $selected)) as $protocol) {
            if (!isset(icct_nms_protocol_choices()[$protocol])) continue;
            icct_nms_onboarding_insert_meta('device_preset_overrides_' . $id . '_' . $protocol,
                json_encode(icct_nms_protocol_preset_fields($protocol), JSON_THROW_ON_ERROR));
        }
        $done['metadata'] = true;
    }
    foreach (array_unique(array_merge($type['configured_protocols'] ?? [], $selected)) as $protocol) {
        if (!isset(icct_nms_protocol_choices()[$protocol])) continue;
        $key = 'protocol_disabled_' . $protocol . '_' . $id;
        $prior = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]);
        if ($prior !== false && $prior !== null && $prior !== '') continue;
        $enabled = in_array($protocol, $selected, true);
        if (!$enabled && $protocol === 'snmp' && (int) $host['snmp_version'] > 0) {
            icct_nms_onboarding_insert_meta('protocol_snmp_version_' . $id, (string) $host['snmp_version']);
            icct_backend_category_execute('UPDATE host SET snmp_version=0 WHERE id=?', [$id]);
        }
        icct_nms_onboarding_insert_meta($key, $enabled ? '0' : '1');
    }
    if ($type && empty($done['template'])) {
        try {
            // The interactive wizard already saved its explicitly selected template.
            if ($chosenType === null) {
                icct_nms_defer_protocol_hooks(['ntp', 'netflow'], static fn() => icct_nms_automation_template_defaults($host, $type));
            }
            $done['template'] = true;
        } catch (Throwable $error) {
            $errors['template'] = true;
            cacti_log('ICCT Automation device template for host ' . $id . ': ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    foreach ($selected as $protocol) {
        if (!empty($done[$protocol]) || (isset($errors['template']) && in_array($protocol, ['ntp', 'netflow', 'ssh'], true))) continue;
        $settings = $type['protocol_settings'][$protocol] ?? [];
        try {
            if (!icct_backend_protocol_enabled($id, $protocol)) {
                $done[$protocol] = true;
                continue;
            }
            if ($protocol === 'snmp_notifications') {
                $sender = !empty($settings['trap_enabled']) ? icct_nms_syslog_ip($host['hostname']) : '';
                icct_nms_onboarding_insert_meta('trap_sender_' . $id, $sender);
            } elseif ($protocol === 'syslog') {
                icct_nms_syslog_link_discovered($id, $host['hostname'], $settings);
            } elseif ($protocol === 'netflow' && !icct_nms_netflow_assignment($id)) {
                icct_nms_netflow_store_assignment($id, $host, [], $settings);
            } elseif ($protocol === 'ntp' && !icct_nms_ntp_assignment($id)) {
                $settings['method'] = icct_nms_ntp_effective_method($settings);
                icct_nms_ntp_store_assignment($id, $settings + ['timeout' => 3],
                    !array_key_exists('fault_rules', $type['alarms'] ?? []));
            } elseif ($protocol === 'ssh') {
                // Attach local graph definitions without initiating network access.
                // No credential or host key is ever copied from a different device.
                icct_nms_sync_ssh_graphs($id, $type);
                if (!db_fetch_cell_prepared(
                    "SELECT d.preset_id FROM plugin_icct_nms_ssh_devices d
                     JOIN plugin_icct_nms_ssh_presets p ON p.id=d.preset_id
                     JOIN host h ON h.id=d.host_id WHERE d.host_id=? AND d.monitoring=1 AND p.enabled=1
                     AND d.host_key<>'' AND d.verified_endpoint=CONCAT(LOWER(h.hostname),':',p.port)", [$id]
                )) $pending['ssh'] = 'connection';
            } elseif ($protocol === 'serial') {
                // Presets deliberately contain no passwords, host-key approval or serial bus binding.
                $pending[$protocol] = 'connection';
            }
            $done[$protocol] = true;
        } catch (Throwable $error) {
            $errors[$protocol] = true;
            cacti_log('ICCT Automation host ' . $id . ' could not apply ' . $protocol . ': ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    $methods = array_values(array_diff(array_intersect(['cdp', 'lldp'], $selected), icct_nms_removed_protocols($id)));
    $awaitSnmp = in_array('snmp', $selected, true) && empty($host['snmp_version'])
        && icct_backend_protocol_enabled($id, 'snmp');
    if ($awaitSnmp) $pending['snmp'] = 'connection';
    else unset($pending['snmp']);
    if (icct_backend_protocol_enabled($id, 'snmp') && !empty($host['snmp_version'])) {
        $methods = array_merge($methods, $snapshot['observations'] ?? []);
    } else {
        $methods = [];
    }
    if ($methods && empty($done['neighbours'])) {
        require_once __DIR__ . '/../../../protocols/shared/services/protocol_service.php';
        icct_backend_category_execute('START TRANSACTION');
        try {
            db_fetch_cell_prepared('SELECT id FROM host WHERE id=? FOR UPDATE', [$id]);
            $previous = icct_nms_discovery_assignment($id);
            $configured = $previous ? icct_backend_nd_host_methods($previous, false) : [];
            // Preserve explicit unassignment and paused collection. An ARP/FDB policy can coexist with neighbours.
            if (!$previous || ($configured && array_diff($methods, $configured))) {
                $cadence = max(1, (int) read_config_option('poller_interval'));
                $interval = intdiv(60 + $cadence - 1, $cadence) * $cadence;
                // CDP and LLDP share one native neighbour assignment; LLDP owns timing when both are selected.
                $timingProtocol = in_array('lldp', $methods, true) ? 'lldp' : (in_array('cdp', $methods, true) ? 'cdp' : 'snmp_discovery');
                $timing = ($type['protocol_settings'][$timingProtocol] ?? []) +
                    (icct_nms_protocol_presets()[$timingProtocol] ?? []);
                $preset = icct_backend_nd_preset_validate([
                    'name' => 'ICCT device ' . $id . ' neighbours',
                    'methods' => array_unique(array_merge($configured, $methods)),
                    'enabled' => $previous['enabled'] ?? 1,
                    'interval_seconds' => $timing['interval_seconds'] ?? $interval,
                    'refresh_seconds' => $previous['refresh_seconds'] ?? $timing['refresh_seconds'] ?? 30,
                ]);
                icct_nms_store_discovery_preset($id, $preset, (bool) ($previous['collection_enabled'] ?? true));
            }
            icct_backend_category_execute('COMMIT');
            $done['neighbours'] = true;
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK');
            $errors['neighbours'] = true;
            cacti_log('ICCT Automation host ' . $id . ' could not apply neighbour discovery: ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    if ($type && empty($done['diagnostics'])) {
        try {
            $diag = $type['diagnostics'] ?? [];
            if (!empty($diag['tools']) && !db_fetch_cell_prepared(
                'SELECT profile_id FROM plugin_icct_nms_diagnostic_devices WHERE host_id=?', [$id]
            )) {
                require_once __DIR__ . '/../../../protocols/shared/services/protocol_service.php';
                $diag['diagnostic_tools'] = icct_backend_diag_tools($diag['tools']);
                icct_nms_store_diagnostic_profile($id, $diag);
            }
            $done['diagnostics'] = true;
        } catch (Throwable $error) {
            $errors['diagnostics'] = true;
            cacti_log('ICCT Automation diagnostics for host ' . $id . ': ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    if (!$awaitSnmp && $type && empty($done['graphs']) && !isset($errors['template'])) {
        try {
            icct_nms_automation_graph_defaults($host, $type);
            $done['graphs'] = true;
        } catch (Throwable $error) {
            $errors['graphs'] = true;
            cacti_log('ICCT Automation graphs for host ' . $id . ': ' . $error->getMessage(), false, 'ICCT NMS');
        }
    }
    icct_backend_category_execute(
        'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        [$statusKey, json_encode(['complete'=>!$errors && !$awaitSnmp, 'done'=>$done, 'pending'=>$pending, 'errors'=>array_keys($errors)], JSON_THROW_ON_ERROR)]);
}

/** Cacti still owns matching, queries, graph creation and remote-poller propagation. */
function icct_nms_automation_graph_defaults(array $host, array $type): void
{
    $ids = icct_nms_type_selected_ids($type, 'graph_rule_ids', 'graph_rule_id');
    if (!$ids || !icct_backend_protocol_enabled((int) $host['id'], 'snmp') || (int) $host['snmp_version'] === 0 || !in_array('snmp', $type['protocols'] ?? [], true)) return;
    global $config;
    require_once $config['base_path'] . '/lib/api_device.php';
    require_once $config['base_path'] . '/lib/api_automation.php';
    require_once $config['base_path'] . '/lib/data_query.php';
    $id = (int) $host['id'];
    foreach ($ids as $ruleId) {
        $rule = db_fetch_row_prepared('SELECT id,name,snmp_query_id,graph_type_id,enabled FROM automation_graph_rules WHERE id=?', [$ruleId]);
        if (!$rule || $rule['enabled'] !== 'on' || !get_matching_hosts($rule, AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'h.id=' . $id)) continue;
        $query = (int) $rule['snmp_query_id'];
        if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id=? AND snmp_query_id=?', [$id, $query])) {
            api_device_dq_add($id, $query, (int) read_config_option('reindex_method'));
        }
        if (read_config_option('automation_graphs_enabled') !== '') create_dq_graphs($id, $query, $rule);
    }
}

/** Resolve the first matching selected device rule with the same comparisons/order as Cacti. */
function icct_nms_automation_template_defaults(array $host, array $type): void
{
    $ids = icct_nms_type_selected_ids($type, 'automation_rule_ids', 'automation_rule_id');
    if (!$ids) return;
    $id = (int) $host['id'];
    $identity = db_fetch_row_prepared('SELECT snmp_sysDescr,snmp_sysObjectID,snmp_sysName,host_template_id FROM host WHERE id=?', [$id]);
    $rule = icct_nms_selected_device_rule($type, $identity ?: [], false);
    if (!$rule || (int) $rule['host_template'] === (int) $identity['host_template_id']) return;
    global $config;
    require_once $config['base_path'] . '/lib/api_device.php';
    api_device_update_host_template($id, (int) $rule['host_template']);
}

/** Cacti rule order, limited to the preset. A sole explicit template can seed a reviewed SSH device. */
function icct_nms_selected_device_rule(array $type, array $identity, bool $allowExplicit = true): array
{
    $ids = icct_nms_type_selected_ids($type, 'automation_rule_ids', 'automation_rule_id');
    if (!$ids) return [];
    $where = ['at.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'];
    $args = $ids;
    foreach (['snmp_sysDescr'=>'sysDescr', 'snmp_sysObjectID'=>'sysOid', 'snmp_sysName'=>'sysName'] as $key=>$field) {
        $value = (string) ($identity[$key] ?? $identity[substr($key, 5)] ?? '');
        if ($value === '') continue;
        $where[] = "(? REGEXP CONCAT('/', at.$field, '/') OR ? LIKE CONCAT('%', at.$field, '%'))";
        array_push($args, $value, $value);
    }
    if (count($where) === 1 && (!$allowExplicit || count($ids) !== 1)) return [];
    return db_fetch_row_prepared('SELECT at.host_template,ht.name,at.availability_method FROM automation_templates at
        JOIN host_template ht ON ht.id=at.host_template WHERE ' . implode(' AND ', $where) . ' ORDER BY at.sequence,at.id LIMIT 1', $args) ?: [];
}
