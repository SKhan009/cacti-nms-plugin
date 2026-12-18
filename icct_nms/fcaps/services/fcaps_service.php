<?php

require_once __DIR__ . '/../../shared/services/polling_cadence.php';

require_once __DIR__ . '/type_alarm_defaults.php';

require_once __DIR__ . '/../../shared/services/native_rrd.php';
require_once __DIR__ . '/../../protocols/snmp/services/native_samples.php';

require_once __DIR__ . '/../../ports/services/port_monitoring_service.php';
require_once __DIR__ . '/ntp_fault_service.php';
require_once __DIR__ . '/graph_alarm_binding.php';
require_once __DIR__ . '/device_limits.php';
/** Device thresholds include template presets and explicit device overrides. */
/** Classify the data input, never infer protocol from a graph title. */
function icct_nms_fault_input_protocol(array $input): string
{
    if (in_array((int) ($input['input_type'] ?? 0), [2, 3], true)) return 'snmp';
    $command = (string) ($input['input_string'] ?? '');
    if (preg_match('~/plugins/(?:icct_nms/protocols|nms)/(ssh|serial|ntp|syslog|netflow|snmp|cdp|lldp)/~i', $command, $match)) return strtolower($match[1]);
    // Custom Cacti methods may declare their protocol in the input method name.
    if (preg_match('/\b(SNMP|SSH|Serial|NTP|Syslog|NetFlow|IPFIX|CDP|LLDP)\b/i', (string) ($input['data_input_name'] ?? ''), $match)) {
        $protocol = strtolower($match[1]);
        return $protocol === 'ipfix' ? 'netflow' : $protocol;
    }
    return 'other';
}
function icct_nms_fault_catalogue()
{
    $rows = db_fetch_assoc(
        'SELECT DISTINCT gt.id AS template_id,gt.hash AS template_hash,gt.name AS template_name,dtr.id AS ' .
            'metric_id,dtr.data_template_id,dtr.data_source_name,dtr.rrd_minimum,dtr.rrd_maximum,' .
            'dt.name AS data_template_name,di.id AS data_input_id,di.name AS data_input_name,di.type_id AS input_type,di.input_string ' .
            'FROM graph_templates gt JOIN graph_templates_item gti ON gti.graph_template_id=gt.id ' .
            'AND gti.local_graph_id=0 JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id ' .
            'JOIN data_template dt ON dt.id=dtr.data_template_id ' .
            'LEFT JOIN data_template_data dtd ON dtd.data_template_id=dtr.data_template_id AND dtd.local_data_id=0 ' .
            'LEFT JOIN data_input di ON di.id=dtd.data_input_id WHERE ' .
            'dtr.local_data_id=0 ORDER BY gt.name,dtr.data_source_name',
    );
    foreach ($rows as &$row) {
        $row['protocol'] = icct_nms_fault_input_protocol($row);
        unset($row['input_string'], $row['input_type']);
    }
    unset($row);
    return $rows;
}
/** Convert only explicitly declared unit factors; never infer scaling from an alarm bound. */
function icct_nms_fault_unit_scale($units)
{
    $units = trim((string) $units);
    $scale = 1.0;
    $label = $units;
    $factors = [
        'tenths' => 0.1,
        'tenth' => 0.1,
        'hundredths' => 0.01,
        'hundredth' => 0.01,
        'thousandths' => 0.001,
        'thousandth' => 0.001,
    ];
    if (preg_match('/^(tenths?|hundredths?|thousandths?)\s+(?:of\s+)?(.+)$/i', $units, $m)) {
        $scale = $factors[strtolower($m[1])];
        $label = $m[2];
    } elseif (preg_match('/^(0\.0*1)\s*(?:x\s*)?([a-z°%].*)$/i', $units, $m)) {
        $scale = (float) $m[1];
        $label = $m[2];
    }
    return ['scale' => $scale, 'units' => $label];
}
/** Discover numeric instances with the saved device profile, bounded to protect the web request. */
function icct_nms_fault_discovered_parameters(int $id): ?array
{
    global $config;
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted='' AND disabled=''", [$id]);
    if (!$host || (int) $host['poller_id'] !== (int) $config['poller_id'] ||
        (int) $host['snmp_version'] < 1 || !icct_backend_protocol_enabled($id, 'snmp')) return null;
    $key = 'fault_oid_discovery_' . $id;
    $signature = icct_nms_snmp_profile($host);
    $cached = json_decode((string) db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]), true);
    if (($cached['signature'] ?? '') === $signature && time() - (int) $cached['time'] < 300 &&
        time() >= (int) $cached['time']) return $cached['rows'];
    $session = null;
    $rows = [];
    $readable = false;
    try {
        $host['snmp_timeout'] = min(1000, max(1, (int) $host['snmp_timeout']));
        $host['icct_backend_snmp_retries'] = 0;
        $session = icct_nms_snmp_transport($host);
        $deadline = microtime(true) + 5;
        $budget = 800;
        $roots = ['1.3.6.1.2.1.1', '1.3.6.1.4.1.9.9.109', '1.3.6.1.2.1.2.2.1.7',
            '1.3.6.1.2.1.2.2.1.8', '1.3.6.1.2.1.2.2.1.5', '1.3.6.1.4.1.9.9.48',
            '1.3.6.1.4.1.9.9.13', '1.3.6.1.4.1', '1.3.6.1.2.1'];
        $labels = [
            '1.3.6.1.2.1.1.3.0'=>['System Uptime','seconds',0.01],
            '1.3.6.1.4.1.9.9.109.1.1.1.1.8'=>['CPU Utilization (5 min)','%',1],
            '1.3.6.1.2.1.2.2.1.7'=>['Interface Administrative Status','status',1],
            '1.3.6.1.2.1.2.2.1.8'=>['Interface Operational Status','status',1],
            '1.3.6.1.2.1.2.2.1.5'=>['Interface Speed','bps',1],
            '1.3.6.1.4.1.9.9.48.1.1.1.5'=>['Memory Used','bytes',1],
            '1.3.6.1.4.1.9.9.48.1.1.1.6'=>['Memory Free','bytes',1],
        ];
        foreach ($roots as $root) {
            $cursor = $root;
            while ($budget-- > 0 && microtime(true) < $deadline) {
                $reply = @$session->getnext([$cursor]);
                if (!is_array($reply) || count($reply) !== 1) break;
                $oid = ltrim((string) array_key_first($reply), '.');
                if (!str_starts_with($oid, $root . '.') || icct_backend_nd_oid_compare($oid, $cursor) <= 0) break;
                $cursor = $oid;
                try { $wire = icct_backend_nd_snmp_value(current($reply), $oid); }
                catch (RuntimeException $e) { break; }
                $readable = true;
                // Counter32/64 require rate calculation, not raw numeric threshold comparisons.
                if (!in_array($wire['type'], [2, 66, 67], true) || icct_nms_fault_numeric($wire['value']) === null) continue;
                if (isset($rows[$oid])) continue;
                $name = $oid; $units = ''; $scale = 1;
                foreach ($labels as $base => $meta) {
                    if ($oid === $base || str_starts_with($oid, $base . '.')) {
                        [$name, $units, $scale] = $meta;
                        if ($oid !== $base) $name .= ' [' . substr($oid, strlen($base)+1) . ']';
                        break;
                    }
                }
                $rows[$oid] = ['oid'=>$oid,'parameter'=>$name,'label'=>$name,'units'=>$units,
                    'scale'=>$scale,'type_id'=>'','template_id'=>0,'metric_id'=>0,'discovered'=>true];
            }
            if ($budget <= 0 || microtime(true) >= $deadline) break;
        }
    } catch (Throwable $e) {
        // A failed refresh is not evidence that previously observed objects disappeared.
    } finally {
        if ($session) $session->close();
    }
    if (!$readable) return is_array($cached) && ($cached['signature'] ?? '') === $signature ? $cached['rows'] : null;
    $result = array_values($rows);
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        [$key, json_encode(['signature'=>$signature,'time'=>time(),'rows'=>$result], JSON_THROW_ON_ERROR)]
    );
    return $result;
}
/** Numeric parameters from this device's resolved SNMP inputs and uploaded MIBs. */
function icct_nms_fault_parameters($id)
{
    require_once __DIR__ . '/../../protocols/snmp/mibs/services/mib_repository_service.php';
    $parameters = [];
    $definitions = [];
    foreach (icct_mib_list() as $bundle) {
        if (!empty($bundle['deleted_at']) || !empty($bundle['deleted'])) {
            continue;
        }
        $repositoryFaults = [];
        $sourceOids = [];
        foreach ($bundle['rows'] ?? [] as $row) {
            if (empty($row['oid'])) {
                continue;
            }
            $oid = ltrim($row['oid'], '.');
            foreach ($row['settings']['fault_presets'] ?? [] as $preset) {
                $repositoryFaults[$oid][] = $preset['name'];
            }
            if (!empty($row['data_template_id'])) {
                $sourceOids[(int) $row['data_template_id']] = $oid;
            }
        }
        if ($sourceOids) {
            $nativePresets = db_fetch_assoc_prepared(
                "SELECT DISTINCT r.data_template_id, r.id AS metric_id, m.meta_value
                 FROM data_template_rrd r
                 JOIN graph_templates_item i ON i.task_item_id=r.id AND i.local_graph_id=0
                 JOIN graph_templates g ON g.id=i.graph_template_id
                 JOIN plugin_icct_nms_meta m ON m.meta_key=CONCAT('graph_fault_presets_',g.id)
                 WHERE r.local_data_id=0 AND r.data_template_id IN (" .
                    implode(',', array_fill(0, count($sourceOids), '?')) .
                    ')',
                array_keys($sourceOids),
            );
            foreach ($nativePresets ?: [] as $stored) {
                foreach (
                    json_decode($stored['meta_value'], true, 64, JSON_THROW_ON_ERROR)
                    as $preset
                ) {
                    if ((int) ($preset['metric_id'] ?? 0) === (int) $stored['metric_id']) {
                        $repositoryFaults[$sourceOids[(int) $stored['data_template_id']]][] =
                            $preset['name'];
                    }
                }
            }
        }
        foreach (icct_mib_objects($bundle) as $index => $record) {
            if (empty($record['numeric']) || empty($record['base_oid'])) {
                continue;
            }
            $conversion = icct_nms_fault_unit_scale($record['units'] ?? '');
            $record['units'] = $conversion['units'];
            $record['scale'] = $conversion['scale'];
            $definitions[] = $record;
            if (empty($record['table'])) {
                $parameters[] = [
                    'oid' => $record['oid'],
                    'parameter' => $record['label'],
                    'units' => $record['units'] ?? '',
                    'scale' => $record['scale'],
                    'type_id' => $bundle['type_id'],
                    'repository' => true,
                    'repository_faults' => array_values(
                        array_unique($repositoryFaults[ltrim($record['oid'], '.')] ?? []),
                    ),
                    'repository_url' =>
                        'protocols/snmp/mibs/controllers/mib_repository.php?' .
                        http_build_query(
                            !empty($bundle['rows'])
                                ? [
                                    'generate' => $bundle['id'],
                                    'stage' => 2,
                                    'review_prepared' => 1,
                                ]
                                : ['select' => $bundle['id'], 'object' => $index],
                        ),
                    'label' => $record['symbol'],
                    'template_id' => 0,
                    'metric_id' => 0,
                ];
            }
        }
    }
    if ($id) {
        $rows = db_fetch_assoc_prepared(
            'SELECT DISTINCT pi.arg1 AS oid,r.data_source_name,dt.name,origin.id AS metric_id,' .
                "gti.graph_template_id AS template_id\n            FROM poller_item pi JOIN data_local dl " .
                "ON dl.id=pi.local_data_id\n            JOIN data_template dt ON " .
                "dt.id=dl.data_template_id\n            JOIN data_template_rrd r ON r.local_data_id=dl.id " .
                "AND r.data_source_name=pi.rrd_name\n            LEFT JOIN data_template_rrd origin ON " .
                'origin.local_data_id=0 AND origin.data_template_id=r.data_template_id AND ' .
                "origin.data_source_name=r.data_source_name\n            LEFT JOIN graph_templates_item " .
                "gti ON gti.task_item_id=origin.id AND gti.local_graph_id=0\n            WHERE " .
                'dl.host_id=? AND pi.action=0 ORDER BY dt.name,r.data_source_name',
            [$id],
        );
        // Native single-OID inputs may exist before Cacti rebuilds its poller cache.
        $inputs = db_fetch_assoc_prepared(
            'SELECT DISTINCT did.value AS oid,r.data_source_name,dt.name,origin.id AS metric_id,' .
                "gti.graph_template_id AS template_id\n            FROM data_local dl JOIN " .
                "data_template_data dtd ON dtd.local_data_id=dl.id\n            JOIN data_input_data did " .
                "ON did.data_template_data_id=dtd.id\n            JOIN data_input_fields f ON " .
                "f.id=did.data_input_field_id AND f.data_name='oid'\n            JOIN data_template dt ON " .
                "dt.id=dl.data_template_id JOIN data_template_rrd r ON r.local_data_id=dl.id\n            " .
                'LEFT JOIN data_template_rrd origin ON origin.local_data_id=0 AND ' .
                'origin.data_template_id=r.data_template_id AND ' .
                "origin.data_source_name=r.data_source_name\n            LEFT JOIN graph_templates_item " .
                "gti ON gti.task_item_id=origin.id AND gti.local_graph_id=0\n            WHERE " .
                'dl.host_id=? ORDER BY dt.name,r.data_source_name',
            [$id],
        );
        foreach (array_merge($rows ?: [], $inputs ?: []) as $row) {
            try {
                $oid = icct_nms_fault_oid($row['oid']);
            } catch (InvalidArgumentException $e) {
                continue;
            }
            $parameter = $row['data_source_name'];
            $units = in_array(
                $oid,
                ['1.3.6.1.4.1.2021.11.9.0', '1.3.6.1.4.1.2021.11.10.0', '1.3.6.1.4.1.2021.11.11.0'],
                true,
            )
                ? '%'
                : '';
            $scale = 1;
            foreach ($definitions as $record) {
                if (
                    $oid === ($record['oid'] ?? '') ||
                    (!empty($record['table']) && str_starts_with($oid, $record['base_oid'] . '.'))
                ) {
                    $parameter = $record['label'];
                    $units = $record['units'] ?? '';
                    $scale = $record['scale'];
                    break;
                }
            }
            $parameters[] = [
                'oid' => $oid,
                'parameter' => $parameter,
                'units' => $units,
                'scale' => $scale,
                'type_id' => '',
                'label' => $row['name'] . ' / ' . $parameter . ' — ' . $oid,
                'template_id' => (int) $row['template_id'],
                'metric_id' => (int) $row['metric_id'],
            ];
        }
    }
    if ($id) {
        $discovered = icct_nms_fault_discovered_parameters((int) $id);
        if ($discovered !== null) {
            $parameters = array_merge($discovered, array_values(array_filter($parameters,
                static fn($row) => !empty($row['repository']))));
        }
    }
    $out = [];
    $seen = [];
    foreach ($parameters as $row) {
        $key =
            $row['oid'] .
            '|' .
            ($row['repository_url'] ?? 'device') .
            '|' .
            $row['type_id'] .
            '|' .
            $row['metric_id'] .
            '|' .
            $row['template_id'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $row;
        if (count($out) >= 1500) {
            break;
        }
    }
    return $out;
}
// The device editor shows Core query alarms once Cacti has instantiated the graph.
// Device Type presets continue to offer every graph option in the template.
function icct_nms_core_graphs_only(int $id): bool
{
    require_once __DIR__.'/../../protocols/snmp/services/cisco_core.php';
    $hash = db_fetch_cell_prepared('SELECT t.hash FROM host h JOIN host_template t ON t.id=h.host_template_id WHERE h.id=?',[$id]);
    return $hash === icct_ups_hash('host') || isset(icct_cisco_core_templates()[$hash]);
}

/** Native query options are graph templates too; a rule remains awaiting data until a graph instance exists. */
function icct_nms_fault_basic_profile($id): ?array
{
    if (!$id) return null;
    $value = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['fault_basic_profile_' . $id]);
    $profile = json_decode((string) $value, true);
    if (!is_array($profile) || !isset($profile['graph_ids'], $profile['preset_keys'])) return null;
    // A restricted basic profile remains the baseline, not a permanent block on
    // subsequently created data-query graphs. Do not include uncreated query options.
    $profile['graph_ids'] = array_map('intval', $profile['graph_ids']);
    $profile['created_query_graph_ids'] = icct_nms_fault_query_graph_ids($id, true);
    $profile['added_query_graph_ids'] = array_values(array_diff(
        $profile['created_query_graph_ids'], $profile['graph_ids']
    ));
    $profile['graph_ids'] = array_values(array_unique(array_merge($profile['graph_ids'], $profile['added_query_graph_ids'])));
    return $profile;
}
function icct_nms_fault_basic_filter(array $rules, ?array $profile): array
{
    if ($profile === null) return $rules;
    return array_values(array_filter($rules, static function ($rule) use ($profile) {
        if (($rule['source'] ?? 'rrd') !== 'rrd') return true;
        return in_array((int) ($rule['template_id'] ?? 0), $profile['graph_ids'], true) &&
            (empty($rule['preset_key']) || in_array($rule['preset_key'], $profile['preset_keys'], true) ||
                in_array((int)($rule['template_id'] ?? 0), $profile['added_query_graph_ids'] ?? [], true) ||
                (empty($rule['enabled']) && in_array((int)($rule['template_id'] ?? 0), $profile['created_query_graph_ids'] ?? [], true)));
    }));
}

function icct_nms_fault_query_graph_ids($id, bool $createdOnly = false): array
{
    if ($createdOnly) {
        return array_map('intval', array_column(db_fetch_assoc_prepared(
            'SELECT DISTINCT gl.graph_template_id FROM graph_local gl WHERE gl.host_id=? AND gl.snmp_query_id>0
             AND EXISTS(SELECT 1 FROM graph_templates_graph gtg WHERE gtg.local_graph_id=gl.id)',
            [$id]), 'graph_template_id'));
    }
    return array_map('intval', array_column(db_fetch_assoc_prepared(
        'SELECT DISTINCT sqg.graph_template_id FROM host_snmp_query hsq
         JOIN snmp_query_graph sqg ON sqg.snmp_query_id=hsq.snmp_query_id
         WHERE hsq.host_id=?', [$id]), 'graph_template_id'));
}

/** Device alarm editor: native query templates are eligible only after a query graph exists.
 * Unlabelled Maksat probe columns are not operational alarm presets. Preserve existing rules
 * in storage and do not alter the collector, graph templates or data-query definitions.
 */
function icct_nms_fault_device_editor_hidden_ids(int $id, array $catalogue): array
{
    $queryIds = array_map('intval', array_column(db_fetch_assoc(
        'SELECT DISTINCT graph_template_id FROM snmp_query_graph'
    ) ?: [], 'graph_template_id'));
    $createdIds = $id > 0 ? icct_nms_fault_query_graph_ids($id, true) : [];
    $hidden = array_diff($queryIds, $createdIds);
    // Stable identities of the raw columns from the Maksat Radio SNMP Core import.
    $rawHashes = [
        '58b93f63f6addd594cd4ae781ebac0bf',
        '57bbf7a7a357d7c39f8b5532a5d05d6b',
        '18eabba0e76e5d5a4cdd4207ac0de5c1',
        '6d795b38c7f0baf2d3a3ca9fb1876e26',
        '38c4fbfff6b5c4d1b4eb8ce063e85702',
        'bc2a2b0abcf8195b7d43fcaaff55de37',
        'ce64685937476bd446378f70fbb833fe',
        'e0c5b701d6328edf05491ad5c05f5a60',
        '06fab87410307340c89dde95a1a95310',
        'a1071e6d6548952ffcb72bfa9ca9239b',
        '4c797ec04f835ec36c92e03eed0df1ef',
        'c2bcaee0af19f0b6519c594e7c2944df',
        '67c084eaa6d7770f84119ab1d67c519d',
        '7c5e8bb768a4d211acb3516ddb4915d1',
        'ea083c62546b45f2eb3df94a26af8e18',
        '6601732b954cfacbe3b16e6340817f7a',
        '05c1858dc8674e40cece30b2441ea8cd',
        'e5ee4a5c7588c423d70fa0f24499fc72',
        'cba3336831f1022d1b83c2286095fec2',
        '0dc6a827d3de620b65fb489a4d74a8a6',
        '6dc34d2f1c7e665d85c9dcf058bb26c0',
        '9a6eccea4e0fe1e3866372abc75ea02a',
    ];
    foreach ($catalogue as $item) {
        if (in_array($item['template_hash'] ?? '', $rawHashes, true) &&
            preg_match('/^Maksat - (?:Radio|Remote Station) - Column [0-9]+$/D', $item['template_name'] ?? '')) {
            $hidden[] = (int)$item['template_id'];
        }
    }
    return array_values(array_unique($hidden));
}

function icct_nms_fault_device_editor_hidden_rule(array $rule, array $hiddenIds): bool
{
    return ($rule['source'] ?? 'rrd') === 'rrd' &&
        in_array((int)($rule['template_id'] ?? 0), $hiddenIds, true);
}

/** Improve legacy generated preset names without changing custom names, keys or thresholds. */
function icct_nms_fault_readable_preset(array $rule): array
{
    $parameter = (string) ($rule['parameter'] ?? '');
    $severity = (string) ($rule['severity'] ?? '');
    if (empty($rule['preset_key']) || ($rule['source'] ?? '') !== 'rrd' || $parameter === '' ||
        !preg_match('/^' . preg_quote($parameter . ' - ' . $severity . ' ', '/') . '[0-9]+$/D', $rule['name'] ?? '')) {
        return $rule;
    }
    $label = strtr($parameter, ['Inbound octets'=>'Inbound traffic', 'Outbound octets'=>'Outbound traffic',
        'Admin status'=>'Interface administrative status', 'Operational status'=>'Interface operational status']);
    $condition = $rule['condition'] ?? '';
    $maximum = $rule['maximum'] ?? '';
    $minimum = $rule['minimum'] ?? '';
    $units = trim((string) ($rule['units'] ?? ''));
    $suffix = $units !== '' && $units !== 'status' ? ' ' . $units : '';
    $states = [2=>'Warning', 3=>'Critical', 4=>'Shutdown', 5=>'Not present', 6=>'Not functioning'];
    if ($condition === 'equals' && in_array($parameter, ['Temperature Status','Voltage Status','Fan Status','Power Supply Status'], true)
        && isset($states[$maximum])) {
        $name = preg_replace('/ Status$/', '', $label) . ': ' . $states[$maximum];
    } elseif ($condition === 'equals' && $parameter === 'Operational status' && isset([2=>'Link down',6=>'Not present',7=>'Lower layer down'][$maximum])) {
        $name = 'Interface: ' . [2=>'Link down',6=>'Not present',7=>'Lower layer down'][$maximum];
    } elseif ($condition === 'equals' && $parameter === 'Admin status' && isset([2=>'Administratively disabled',3=>'Testing'][$maximum])) {
        $name = 'Interface: ' . [2=>'Administratively disabled',3=>'Testing'][$maximum];
    } else {
        $limits = ['above'=>'above ' . $maximum, 'at_or_above'=>'at or above ' . $maximum,
            'below'=>'below ' . $minimum, 'at_or_below'=>'at or below ' . $minimum,
            'equals'=>'equals ' . $maximum, 'not_equals'=>'not equal to ' . $maximum,
            'outside'=>'outside ' . $minimum . '–' . $maximum];
        if (!isset($limits[$condition])) return $rule;
        $name = $label . ': ' . $limits[$condition] . $suffix;
    }
    $rule['name'] = mb_strcut($name, 0, 120, 'UTF-8');
    return $rule;
}
/** Graph alarm presets are scoped to the device unless the Device Type editor supplies its own selection. */
function icct_nms_fault_presets($id, bool $allTemplates = false, bool $queryOptions = false)
{
    $query = "SELECT DISTINCT gt.id AS template_id,m.meta_value FROM graph_templates gt JOIN plugin_icct_nms_meta m
        ON m.meta_key=CONCAT('graph_fault_presets_',gt.id)";
    $rows = $allTemplates ? db_fetch_assoc($query) : db_fetch_assoc_prepared($query .
        ' WHERE EXISTS(SELECT 1 FROM host_graph hg WHERE hg.graph_template_id=gt.id AND hg.host_id=?)
          OR EXISTS(SELECT 1 FROM graph_local gl WHERE gl.graph_template_id=gt.id AND gl.host_id=?)' .
        ($queryOptions ? ' OR EXISTS(SELECT 1 FROM host_snmp_query hsq JOIN snmp_query_graph sqg ON sqg.snmp_query_id=hsq.snmp_query_id WHERE hsq.host_id=? AND sqg.graph_template_id=gt.id)' : ''),
        $queryOptions ? [$id, $id, $id] : [$id, $id]);
    $unique = [];
    foreach ($rows as $row) {
        foreach (json_decode($row['meta_value'], true, 64, JSON_THROW_ON_ERROR) as $rule) {
            $key = $rule['preset_key'] ?? hash('sha256', json_encode($rule, JSON_THROW_ON_ERROR));
            $rule['preset_key'] = $key;
            $unique[$key] = icct_nms_fault_readable_preset($rule);
        }
    }
    // Graphs created via native Cacti or a previous plugin build might not have
    // a preset row yet. Offer known factory drafts without mutating DB on GET.
    // A stored list, even an empty list, is an explicit administrator decision.
    if ($id && !$allTemplates) {
        require_once __DIR__ . '/query_graph_presets.php';
        $storedIds = array_map('intval', array_column($rows, 'template_id'));
        foreach (array_diff(icct_nms_fault_query_graph_ids($id, true), $storedIds) as $templateId) {
            foreach (icct_nms_query_graph_preset_candidates((int)$templateId) as $rule) {
                $unique[$rule['preset_key']] = icct_nms_fault_readable_preset($rule);
            }
        }
    }
    return icct_nms_fault_basic_filter(array_values($unique), $allTemplates ? null : icct_nms_fault_basic_profile($id));
}
/** Use exactly the same device graph scope when reading and validating alarm rules. */
function icct_nms_fault_associated_graph_ids($id): array
{
    $associated = array_map(
        'intval',
        array_column(
            db_fetch_assoc_prepared(
                'SELECT graph_template_id FROM host_graph WHERE host_id=? UNION SELECT graph_template_id FROM graph_local WHERE host_id=?',
                [$id, $id],
            ),
            'graph_template_id',
        ),
    );
    $associated = array_values(array_unique(array_merge($associated, icct_nms_fault_query_graph_ids($id, true))));
    $basicProfile = icct_nms_fault_basic_profile($id);
    if ($basicProfile !== null) $associated = array_values(array_intersect($associated, $basicProfile['graph_ids']));
    return $associated;
}

/** Removed templates and replaced metric IDs cannot be evaluated against the native RRD.
 * Do not let obsolete saved rules block edits to currently associated graphs.
 */
function icct_nms_fault_current_graph_rules(array $rules, array $catalogue, array $associated): array
{
    $allowed = array_fill_keys($associated, true);
    $metrics = [];
    foreach ($catalogue as $item) {
        $template = (int) $item['template_id'];
        if (isset($allowed[$template])) {
            $metrics[$template . ':' . (int) $item['metric_id']] = true;
        }
    }
    return array_values(array_filter($rules, static function ($rule) use ($metrics) {
        if (!is_array($rule)) return false;
        if (($rule['source'] ?? 'rrd') !== 'rrd') return true;
        return isset($metrics[(int) ($rule['template_id'] ?? 0) . ':' . (int) ($rule['metric_id'] ?? 0)]);
    }));
}

function icct_nms_fault_rules($id, ?array $collectHost = null, array &$limits = [])
{
    $stored = db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['fault_rules_' . $id],
    );
    $rules = $stored ? json_decode($stored, true, 64, JSON_THROW_ON_ERROR) : icct_nms_type_alarm_defaults($id, 'fault_rules');
    $overrides = array_fill_keys(array_filter(array_column($rules, 'preset_key')), true);
    foreach (icct_nms_fault_presets($id) as $preset) {
        if (!isset($overrides[$preset['preset_key']])) {
            $rules[] = $preset;
            $overrides[$preset['preset_key']] = true;
        }
    }
    $rules = icct_nms_fault_basic_filter($rules, icct_nms_fault_basic_profile($id));
    $rules = icct_nms_fault_current_graph_rules($rules, icct_nms_fault_catalogue(), icct_nms_fault_associated_graph_ids($id));
    $rules = icct_fault_device_limits($rules,(int)$id,$collectHost,$limits);
    return array_map('icct_nms_fault_readable_preset', $rules);
}
function icct_nms_fault_validate($rules, $catalogue, $associated)
{
    if (!is_array($rules) || count($rules) > 250) {
        throw new InvalidArgumentException('Use no more than 250 fault rules.');
    }
    $out = [];
    $identities = [];
    $presetKeys = [];
    foreach ($rules as $rule) {
        if (!is_array($rule)) {
            throw new InvalidArgumentException('Invalid fault rule.');
        }
        $source = $rule['source'] ?? 'rrd';
        if (!in_array($source, ['rrd', 'snmp', 'ntp', 'iperf3_udp'], true)) {
            throw new InvalidArgumentException('Choose a supported measurement source.');
        }
        $template = $source === 'rrd' ? icct_nms_id($rule['template_id'] ?? 0) : 0;
        $metric = $source === 'rrd' ? icct_nms_id($rule['metric_id'] ?? 0) : 0;
        if ($source === 'rrd') {
            $valid = false;
            foreach ($catalogue as $item) {
                if (
                    (int) $item['template_id'] === $template &&
                    (int) $item['metric_id'] === $metric
                ) {
                    $valid = true;
                }
            }
            if (!$valid || !in_array($template, $associated, true)) {
                throw new InvalidArgumentException(
                    'Choose a data source from a graph template associated with this device (alarm: ' .
                    mb_strcut((string) ($rule['name'] ?? 'Unnamed alarm'), 0, 120, 'UTF-8') . ').',
                );
            }
        }
        $parameter = $rule['parameter'] ?? '';
        $units = $rule['units'] ?? '';
        foreach (['parameter' => $parameter, 'units' => $units] as $label => $textValue) {
            if (
                !is_string($textValue) ||
                strlen($textValue) > ($label === 'units' ? 32 : 120) ||
                strpos($textValue, "\0") !== false
            ) {
                throw new InvalidArgumentException('Invalid ' . $label . '.');
            }
        }
        $extra = [];
        if ($source === 'rrd' && !empty($rule['limit_graph_id'])) {
            $extra['limit_graph_id'] = icct_nms_id($rule['limit_graph_id']);
        }
        if ($source === 'ntp') {
            $ntpParameters = icct_nms_ntp_fault_parameters();
            if (!isset($ntpParameters[$parameter])) {
                throw new InvalidArgumentException('Choose a supported NTP parameter.');
            }
            $units = $ntpParameters[$parameter]['units'];
            $expected = $rule['expected_source'] ?? '';
            if (!is_string($expected)) {
                throw new InvalidArgumentException('Expected NTP source must be an IP address.');
            }
            $expected = trim($expected);
            if ($parameter === 'source_matches' && !filter_var($expected, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException(
                    'Enter an expected source IP for the NTP source-match rule.',
                );
            }
            $extra['expected_source'] = $parameter === 'source_matches' ? $expected : '';
        }
        if ($source === 'iperf3_udp') {
            $parameters = icct_nms_udp_fault_parameters();
            if (!isset($parameters[$parameter])) {
                throw new InvalidArgumentException('Choose an iPerf3 UDP measurement.');
            }
            $units = $parameters[$parameter]['units'];
        }
        $oid = $source === 'snmp' ? icct_nms_fault_oid($rule['oid'] ?? '') : '';
        if ($source === 'snmp' && trim($parameter) === '') {
            throw new InvalidArgumentException('Enter the parameter name.');
        }
        $scale = $source === 'snmp' ? $rule['scale'] ?? 1 : 1;
        if (
            !is_scalar($scale) ||
            !is_numeric($scale) ||
            !is_finite((float) $scale) ||
            (float) $scale <= 0
        ) {
            throw new InvalidArgumentException('Scale must be a positive finite number.');
        }
        $bounds = [];
        foreach (['minimum', 'maximum'] as $key) {
            $value = $rule[$key] ?? '';
            if ($value === null || $value === '') {
                $bounds[$key] = null;
                continue;
            }
            if (!is_scalar($value) || !is_numeric($value) || !is_finite((float) $value)) {
                throw new InvalidArgumentException('Thresholds must be finite numbers.');
            }
            $bounds[$key] = (float) $value;
        }
        if ($bounds['minimum'] === null && $bounds['maximum'] === null) {
            throw new InvalidArgumentException('Enter at least one minimum or maximum threshold.');
        }
        if (
            $bounds['minimum'] !== null &&
            $bounds['maximum'] !== null &&
            $bounds['minimum'] >= $bounds['maximum']
        ) {
            throw new InvalidArgumentException('Minimum must be less than maximum.');
        }
        $condition =
            $rule['condition'] ??
            ($bounds['minimum'] !== null && $bounds['maximum'] !== null
                ? 'outside'
                : ($bounds['minimum'] !== null
                    ? 'below'
                    : 'above'));
        if (
            !in_array(
                $condition,
                ['above', 'below', 'at_or_above', 'at_or_below', 'outside', 'equals', 'not_equals'],
                true,
            )
        ) {
            throw new InvalidArgumentException('Choose a supported condition.');
        }
        if (in_array($condition, ['below', 'at_or_below'], true) && $bounds['minimum'] === null) {
            throw new InvalidArgumentException('Enter the lower threshold.');
        }
        if (
            in_array($condition, ['above', 'at_or_above', 'equals', 'not_equals'], true) &&
            $bounds['maximum'] === null
        ) {
            throw new InvalidArgumentException('Enter the threshold or numeric status code.');
        }
        if (
            $condition === 'outside' &&
            ($bounds['minimum'] === null || $bounds['maximum'] === null)
        ) {
            throw new InvalidArgumentException('Enter both range limits.');
        }
        $severity = $rule['severity'] ?? '';
        if (!in_array($severity, ['Information', 'Minor', 'Warning', 'Major', 'Critical'], true)) {
            throw new InvalidArgumentException('Select a fault severity.');
        }
        $text = [];
        foreach (
            [
                'name' => 120,
                'description' => 1000,
                'corrective_action' => 1000,
                'email_recipients' => 1000,
            ]
            as $key => $limit
        ) {
            $value = $rule[$key] ?? '';
            if (!is_string($value) || strlen($value) > $limit || strpos($value, "\0") !== false) {
                throw new InvalidArgumentException(
                    'Invalid fault ' . str_replace('_', ' ', $key) . '.',
                );
            }
            $text[$key] = trim($value);
        }
        $recipients = preg_split('/[;,\s]+/', $text['email_recipients'], -1, PREG_SPLIT_NO_EMPTY);
        if (count($recipients) > 20) {
            throw new InvalidArgumentException('Use no more than 20 email recipients per rule.');
        }
        foreach ($recipients as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException(
                    'Enter valid email recipients separated by commas.',
                );
            }
        }
        if (!empty($rule['email']) && !$recipients) {
            throw new InvalidArgumentException('Enter a recipient when Email is selected.');
        }
        $text['email_recipients'] = implode(', ', array_unique($recipients));
        $presetKey = $rule['preset_key'] ?? '';
        if (
            !is_string($presetKey) ||
            ($presetKey !== '' && !preg_match('/^[a-f0-9]{64}$/D', $presetKey))
        ) {
            throw new InvalidArgumentException('Invalid fault preset reference.');
        }
        $identity = hash(
            'sha256',
            json_encode(
                [
                    $source,
                    $template,
                    $metric,
                    $oid,
                    in_array($source, ['ntp', 'iperf3_udp'], true) ? $parameter : '',
                    $condition,
                    $bounds,
                    (float) $scale,
                    $extra,
                    // Different named alarms or distinct saved presets may share a threshold.
                    $text['name'],
                    $presetKey,
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
        if (
            isset($identities[$identity]) ||
            ($presetKey !== '' && isset($presetKeys[$presetKey]))
        ) {
            throw new InvalidArgumentException(
                'The same named alarm and threshold or saved preset is selected more than once. Use a distinct alarm name for a separate rule.',
            );
        }
        $identities[$identity] = true;
        if ($presetKey !== '') {
            $presetKeys[$presetKey] = true;
        }
        $out[] = $extra + [
                'preset_key' => $presetKey,
                'template_id' => $template,
                'metric_id' => $metric,
                'source' => $source,
                'parameter' => trim($parameter),
                'units' => trim($units),
                'oid' => $oid,
                'scale' => (float) $scale,
                'condition' => $condition,
            ] +
            $bounds +
            $text + [
                'severity' => $severity,
                'enabled' => !empty($rule['enabled']),
                'email' => !empty($rule['email']),
                'audio' => !empty($rule['audio']),
            ];
    }
    return $out;
}
function icct_nms_save_faults($id, $input)
{
    icct_backend_require_management(3);
    icct_backend_require_device_access($id);
    $rules = json_decode((string) ($input['fault_rules'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    $source = $input['fault_source'] ?? '';
    if ($source !== '') {
        if (!in_array($source, ['rrd', 'snmp', 'ntp'], true) || !is_array($rules)) {
            throw new InvalidArgumentException('Choose a supported fault source.');
        }
        foreach ($rules as $rule) {
            if (!is_array($rule) || ($rule['source'] ?? 'rrd') !== $source) {
                throw new InvalidArgumentException(
                    'Each rule must belong to the selected fault source.',
                );
            }
        }
    }
    $catalogue = icct_nms_fault_catalogue();
    $hiddenIds = icct_nms_fault_device_editor_hidden_ids((int)$id, $catalogue);
    // Old browser tabs must not create rules for a graph that the device editor no longer offers.
    foreach (is_array($rules) ? $rules : [] as $rule) {
        if (is_array($rule) && icct_nms_fault_device_editor_hidden_rule($rule, $hiddenIds)) {
            throw new InvalidArgumentException('This data-query graph is not available for alarm editing. Reload the device and create the required graph first.');
        }
    }
    $associated = icct_nms_fault_associated_graph_ids($id);
    $rules = icct_nms_fault_validate($rules, $catalogue, $associated);
    // Device limits are refreshed on the collector, never trusted from a browser.
    if ($source === 'rrd' || $source === '') {
        $current = array_column(icct_nms_fault_rules($id),null,'preset_key');
        foreach ($rules as $i=>$rule) {
            $bound = $current[$rule['preset_key']] ?? [];
            if (empty($rule['limit_graph_id']) && empty($bound['limit_graph_id'])) continue;
            if (!empty($bound['limit_missing']) || empty($bound['limit_graph_id']) ||
                $bound['limit_graph_id'] !== ($rule['limit_graph_id'] ?? null)) {
                throw new InvalidArgumentException('Device limit changed. Reload the device and review the sensor.');
            }
            foreach (['condition','minimum','maximum','template_id','metric_id','parameter','units'] as $field) {
                $rules[$i][$field] = $bound[$field];
            }
        }
        foreach ($current as $bound) {
            if (!empty($bound['limit_missing']) && !icct_nms_fault_device_editor_hidden_rule($bound, $hiddenIds)) {
                unset($bound['limit_missing']);
                $rules[] = $bound;
            }
        }
    }
    $ntpRules = array_filter($rules, fn($rule) => $rule['source'] === 'ntp');
    $supportedNtp = [];
    if ($ntpRules || $source === 'ntp') {
        $assignment = icct_nms_ntp_assignment($id);
        if ($ntpRules && !$assignment) {
            throw new InvalidArgumentException('Configure NTP collection in Protocol Config first.');
        }
        $sample = ($assignment['method'] ?? '') === 'auto' ? icct_nms_ntp_current($id)['sample'] : null;
        $supportedNtp = icct_nms_ntp_fault_parameters(icct_nms_ntp_fault_method($assignment, $sample));
        foreach ($ntpRules as $rule) {
            if (!isset($supportedNtp[$rule['parameter']])) {
                throw new InvalidArgumentException('This NTP collection method cannot measure the selected parameter.');
            }
        }
    }

    $key = 'fault_rules_' . $id;
    $write = static function ($rules) use ($key) {
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            [$key, json_encode($rules, JSON_THROW_ON_ERROR)],
        );
    };
    icct_backend_category_execute('START TRANSACTION', []);
    try {
        // Ensure there is a row to lock even when no rules have been saved yet.
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ' .
                'ON DUPLICATE KEY UPDATE meta_key=meta_key',
            [$key, json_encode(icct_nms_type_alarm_defaults($id, 'fault_rules'), JSON_THROW_ON_ERROR)],
        );
        $stored = db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=? FOR UPDATE',
            [$key],
        );
        $otherRules = array_filter(
            json_decode($stored, true, 64, JSON_THROW_ON_ERROR),
            static fn($rule) => icct_nms_fault_device_editor_hidden_rule($rule, $hiddenIds) ||
                ($source !== '' && (($rule['source'] ?? 'rrd') !== $source ||
                ($source === 'ntp' && !isset($supportedNtp[$rule['parameter']])))),
        );
        if (count($otherRules) + count($rules) > 250) {
            throw new InvalidArgumentException('Use no more than 250 fault rules.');
        }
        $write(array_merge($otherRules, $rules));
        if ($source === 'rrd' || $source === '') {
            $profileKey = 'fault_basic_profile_' . $id;
            $rawProfile = db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=? FOR UPDATE', [$profileKey]
            );
            $profile = json_decode((string)$rawProfile, true);
            if (is_array($profile) && isset($profile['graph_ids'], $profile['preset_keys'])) {
                $createdQueries = icct_nms_fault_query_graph_ids($id, true);
                foreach ($rules as $rule) {
                    if (($rule['source'] ?? '') === 'rrd' && !empty($rule['preset_key']) &&
                        in_array((int)$rule['template_id'], $createdQueries, true)) {
                        $profile['preset_keys'][] = $rule['preset_key'];
                    }
                }
                $profile['preset_keys'] = array_values(array_unique($profile['preset_keys']));
                icct_backend_category_execute(
                    'UPDATE plugin_icct_nms_meta SET meta_value=?,updated_at=NOW() WHERE meta_key=?',
                    [json_encode($profile, JSON_THROW_ON_ERROR), $profileKey]
                );
            }
        }
        icct_backend_category_execute('COMMIT', []);
    } catch (Throwable $e) {
        icct_backend_category_execute('ROLLBACK', []);
        throw $e;
    }
}
/** Display saved alarm comparisons without confusing them with observed extrema. */
function icct_nms_fault_summary_fields($rule, $readings)
{
    $minimum = $rule['minimum'] ?? null;
    $maximum = $rule['maximum'] ?? null;
    $condition = $rule['condition'] ?? 'outside';
    if ($minimum === null && $maximum === null) $condition = '—';
    if ($condition === 'outside' && $minimum === null) $condition = 'above';
    if ($condition === 'outside' && $maximum === null) $condition = 'below';
    $labels = [
        'above' => '> Above', 'at_or_above' => '≥ At or above',
        'below' => '< Below', 'at_or_below' => '≤ At or below',
        'equals' => '= Equals', 'not_equals' => '≠ Not equal',
        'outside' => '< Lower or > Upper',
    ];
    $threshold = $condition === 'outside'
        ? ($minimum ?? '—') . ' to ' . ($maximum ?? '—')
        : (in_array($condition, ['below', 'at_or_below'], true) ? $minimum : $maximum);
    $units = trim((string) ($rule['units'] ?? ''));
    $values = [];
    foreach ($readings as $reading) {
        if ($units === '') $units = trim((string) ($reading['units'] ?? ''));
        $value = $reading['value'] ?? null;
        $text = is_numeric($value) && is_finite((float) $value)
            ? number_format((float) $value, 2, '.', '')
            : ($reading['reason'] ?? 'Unavailable (no fresh sample)');
        if (count($readings) > 1 && !empty($reading['graph'])) $text = $reading['graph'] . ': ' . $text;
        $values[] = $text;
    }
    return [
        'condition' => $labels[$condition] ?? $condition,
        'threshold' => $threshold ?? '—',
        'units' => $units ?: 'Not specified',
        'reading' => $values ? implode("\n", $values) : 'Unavailable (no fresh sample)',
    ];
}

function icct_nms_fault_state($rule, $value)
{
    if (!$rule['enabled']) {
        return 'Disabled';
    }
    if ($value === null || !is_numeric($value) || !is_finite((float) $value)) {
        return 'Unknown';
    }
    if (!empty($rule['limit_missing']) ||
        (($rule['minimum'] ?? null) === null && ($rule['maximum'] ?? null) === null)) return 'Unknown';
    $condition = $rule['condition'] ?? 'outside';
    switch ($condition) {
        case 'at_or_above':
            $alarm = $value >= $rule['maximum'];
            break;
        case 'at_or_below':
            $alarm = $value <= $rule['minimum'];
            break;
        case 'above':
            $alarm = $value > $rule['maximum'];
            break;
        case 'below':
            $alarm = $value < $rule['minimum'];
            break;
        case 'equals':
            $alarm = (float) $value === (float) $rule['maximum'];
            break;
        case 'not_equals':
            $alarm = (float) $value !== (float) $rule['maximum'];
            break;
        default:
            $alarm =
                ($rule['minimum'] !== null && $value < $rule['minimum']) ||
                ($rule['maximum'] !== null && $value > $rule['maximum']);
    }
    return $alarm ? $rule['severity'] : 'Normal';
}
/** Evaluate recorded values against enabled thresholds without creating alarm events. */
function icct_nms_fault_threshold_matches(array $values, array $rulesByMetric): array
{
    require_once __DIR__ . '/../../shared/services/presentation.php';
    $priority = array_flip(array_keys(icct_nms_severity_colors()));
    $matches = [];
    foreach ($rulesByMetric as $metric => $rules) {
        foreach ($rules as $rule) {
            $severity = icct_nms_fault_state($rule, $values[$metric] ?? null);
            if (!isset($priority[$severity])) continue;
            if (!isset($matches[$metric]) || $priority[$severity] < $priority[$matches[$metric]['severity']]) {
                $matches[$metric] = ['severity' => $severity, 'rule' => $rule['name']];
            }
        }
    }
    return $matches;
}

function icct_backend_collect_faults()
{
    global $config;
    require_once $config['base_path'] . '/lib/rrd.php';
    require_once $config['base_path'] . '/lib/snmp.php';
    $collector = icct_backend_inventory_collector_id();
    $now = time();
    $interval = $baseInterval = icct_nms_poller_seconds();
    $typeClauses = [];
    $args = [$collector];
    $profiles = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['device_type_profiles']);
    foreach (json_decode((string) $profiles, true) ?: [] as $type) {
        if (empty($type['alarms']['fault_rules'])) continue;
        $typeClauses[] = '(c.category_id=? AND c.device_type=?)';
        array_push($args, $type['category_id'], $type['name']);
    }
    $typeFilter = $typeClauses ? ' OR EXISTS(SELECT 1 FROM plugin_icct_nms_device_classification c WHERE c.host_id=h.id AND ('
        . implode(' OR ', $typeClauses) . '))' : '';
    $hosts = db_fetch_assoc_prepared(
        'SELECT h.* FROM host h WHERE h.deleted=\'\' AND h.disabled=\'\' AND h.poller_id=? AND ' .
            '(EXISTS(SELECT 1 FROM plugin_icct_nms_meta m WHERE ' .
            'm.meta_key=CONCAT(\'fault_rules_\',h.id)) OR EXISTS(SELECT 1 FROM host_graph hg JOIN ' .
            'plugin_icct_nms_meta p ON ' .
            'p.meta_key=CONCAT(\'graph_fault_presets_\',hg.graph_template_id) WHERE hg.host_id=h.id) ' .
            'OR EXISTS(SELECT 1 FROM graph_local gl JOIN plugin_icct_nms_meta p ON ' .
            'p.meta_key=CONCAT(\'graph_fault_presets_\',gl.graph_template_id) WHERE gl.host_id=h.id)' . $typeFilter . ')',
        $args,
    );
    foreach ($hosts as $host) {
        $id = (int) $host['id'];
        $limits = [];
        $rules = icct_nms_fault_rules($id,$host,$limits);
        $results = [];
        $cache = [];
        $snmpCache = [];
        $snmpDeadline = microtime(true) + min(60, max(10, $baseInterval / 3));
        foreach ($rules as $number => $rule) {
            // NTP uses its fresh saved observation directly, after the local NTP collector runs.
            if (in_array($rule['source'] ?? 'rrd', ['ntp', 'iperf3_udp'], true)) {
                continue;
            }
            if (($rule['source'] ?? 'rrd') === 'snmp') {
                $value = null;
                if (
                    $rule['enabled'] &&
                    (int) $host['snmp_version'] > 0 &&
                    microtime(true) < $snmpDeadline &&
                    icct_backend_protocol_enabled($id, 'snmp')
                ) {
                    try {
                        $oid = icct_nms_fault_oid($rule['oid']);
                        if (!array_key_exists($oid, $snmpCache)) {
                            $snmpCache[$oid] = icct_nms_fault_snmp_read($host, $oid);
                        }
                        $raw = $snmpCache[$oid];
                        if ($raw !== null && is_finite($raw * (float) $rule['scale'])) {
                            $value = $raw * (float) $rule['scale'];
                        }
                    } catch (Throwable $failure) {
                        $value = null;
                    }
                }
                $results[] = [
                    'rule' => $number,
                    'graph_id' => 0,
                    'graph' => $rule['parameter'],
                    'value' => $value,
                    'sample_time' => $value !== null ? (int) (icct_nms_snmp_known($host, icct_nms_snmp_oid($rule['oid']))['time'] ?? $now) : 0,
                    'state' => icct_nms_fault_state($rule, $value),
                ];
                continue;
            }
            // Bind the chosen template source to actual graphs on this host; never poll another host's data.
            $sources = icct_nms_fault_graph_sources($id, $rule);
            if (!$sources) {
                $results[] = [
                    'rule' => $number,
                    'graph_id' => 0,
                    'graph' => 'No graph instance yet',
                    'value' => null,
                    'sample_time' => 0,
                    'state' => $rule['enabled'] ? 'Unknown' : 'Disabled',
                ];
            }
            foreach ($sources as $source) {
                $key = (int) $source['local_data_id'];
                $interval = icct_nms_rrd_cadence($key, $baseInterval);
                $value = null;
                $sample = 0;
                try {
                    if (!isset($cache[$key])) {
                        $cache[$key] = icct_nms_rrd_fetch(
                            $key,
                            $now - 3 * $interval,
                            $now,
                            $interval,
                            true,
                            null,
                            'AVERAGE',
                        );
                    }
                    $fetch = $cache[$key];
                    $column = array_search(
                        $source['data_source_name'],
                        $fetch['data_source_names'] ?? [],
                        true,
                    );
                    $points = $column === false ? [] : $fetch['values'][$column] ?? [];
                    krsort($points, SORT_NUMERIC);
                    foreach ($points as $timestamp => $point) {
                        if ((int) $timestamp > $now) {
                            continue;
                        }
                        $sample = (int) $timestamp;
                        if (
                            $now - $sample <= 2 * $interval &&
                            is_numeric($point) &&
                            is_finite((float) $point) && icct_core_valid_sample($source['template_hash'], (float)$point)
                        ) {
                            $value = (float) $point;
                        }
                        break; // Never substitute an older good sample for an unknown latest sample.
                    }
                } catch (Throwable $failure) {
                    $value = null;
                }
                $results[] = [
                    'rule' => $number,
                    'graph_id' => (int) $source['graph_id'],
                    'graph' => $source['title_cache'],
                    'value' => $value,
                    'sample_time' => $sample,
                    'state' => icct_nms_fault_state($rule, $value),
                ];
            }
        }
        $snapshot = [
            'time' => $now,
            'rules_hash' => hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR)),
            'results' => $results,
            'limits' => $limits,
        ];
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['fault_status_' . $id, json_encode($snapshot, JSON_THROW_ON_ERROR)],
        );
    }
}
/** Preview the selected native source independently of whether an alarm rule is enabled. */
function icct_nms_fault_rrd_read($host, $templateId, $metricId, int $graphId = 0)
{
    global $config;
    require_once $config['base_path'] . '/lib/rrd.php';
    $allowed = array_map(
        'intval',
        array_column(icct_nms_device_graphs((int) $host['id']), 'local_graph_id'),
    );
    $sources = db_fetch_assoc_prepared(
        'SELECT DISTINCT gl.id AS graph_id,gt.hash AS template_hash,gl.snmp_index,dtr.local_data_id,dtr.data_source_name,di.input_string,gtg.vertical_label AS units ' .
            'FROM graph_local gl JOIN graph_templates gt ON gt.id=gl.graph_template_id JOIN graph_templates_item gti ON gti.local_graph_id=gl.id ' .
            'LEFT JOIN graph_templates_graph gtg ON gtg.graph_template_id=gl.graph_template_id AND gtg.local_graph_id=0 ' .
            'JOIN data_template_rrd dtr ON dtr.id=gti.task_item_id ' .
            'JOIN data_template_rrd origin ON origin.id=? AND origin.local_data_id=0 ' .
            'AND origin.data_template_id=dtr.data_template_id AND origin.data_source_name=dtr.data_source_name ' .
            'JOIN data_local dl ON dl.id=dtr.local_data_id AND dl.host_id=gl.host_id JOIN data_template_data dtd ON dtd.local_data_id=dtr.local_data_id ' .
            'LEFT JOIN data_input di ON di.id=dtd.data_input_id WHERE gl.host_id=? AND gl.graph_template_id=?',
        [$metricId, (int) $host['id'], $templateId],
    );
    $results = [];
    $now = time();
    $interval = $baseInterval = icct_nms_poller_seconds();
    foreach ($sources as $source) {
        if (($graphId && (int)$source['graph_id'] !== $graphId) || !in_array((int) $source['graph_id'], $allowed, true)) {
            continue;
        }
        $interval = icct_nms_rrd_cadence((int) $source['local_data_id'], $baseInterval);
        $value = null;
        $reason = 'No fresh Cacti sample; check Data Source Debug.';
        if ($host['disabled'] !== '') {
            $reason = 'Device polling is disabled.';
        } else {
            $fetch = icct_nms_rrd_fetch(
                (int) $source['local_data_id'],
                $now - 3 * $interval,
                $now,
                $interval,
                true,
                null,
                'AVERAGE',
            );
            $column = array_search(
                $source['data_source_name'],
                $fetch['data_source_names'] ?? [],
                true,
            );
            $points = $column === false ? [] : $fetch['values'][$column] ?? [];
            krsort($points, SORT_NUMERIC);
            foreach ($points as $timestamp => $point) {
                if ((int) $timestamp > $now) {
                    continue;
                }
                if (
                    $now - (int) $timestamp <= 2 * $interval &&
                    is_numeric($point) &&
                    is_finite((float) $point)
                ) {
                    $value = (float) $point;
                }
                break;
            }
            if (
                $value === null &&
                preg_match(
                    '~/plugins/(?:nms/ssh|icct_nms/protocols/ssh)/metrics\.php(?:\s|$)~',
                    $source['input_string'] ?? '',
                )
            ) {
                $monitoring = db_fetch_cell_prepared(
                    'SELECT monitoring FROM plugin_icct_nms_ssh_devices WHERE host_id=?',
                    [(int) $host['id']],
                );
                $reason =
                    (int) $monitoring === 1
                        ? 'No fresh SSH sample; check SSH collection status.'
                        : 'SSH monitoring is disabled in Protocol Config.';
            }
        }
        $states = icct_core_state_labels($source['template_hash']);
        if ($value !== null && !icct_core_valid_sample($source['template_hash'],$value)) {
            $value = null;
            $reason = 'No discrete status in the latest graph sample.';
        }
        $results[] = ['state_label'=>$value !== null ? ($states[(int)$value] ?? '') : '',
            'index'=>(string)$source['snmp_index'], 'value' => $value, 'reason' => $value === null ? $reason : '',
            'units' => $source['units'] ?? ''];
    }
    return $results ?: [
            ['value' => null, 'reason' => 'No accessible graph instance for this data source.'],
        ];
}

function icct_nms_fault_observations($host, $collector = false)
{
    if ($collector && (int) $host['poller_id'] !== icct_backend_inventory_collector_id()) {
        throw new RuntimeException('Device belongs to another collector.');
    }
    $id = (int) $host['id'];
    $rules = icct_nms_fault_rules($id);
    $data = json_decode(
        (string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
            ['fault_status_' . $id],
        ),
        true,
    );
    $ntp = icct_nms_ntp_fault_observations($host, $rules);
    $udp = icct_nms_udp_fault_observations($host, $rules);
    $age = time() - (int) ($data['time'] ?? 0);
    if (
        $host['disabled'] !== '' ||
        $age < 0 ||
        $age > 2 * icct_nms_poller_seconds() ||
        ($data['rules_hash'] ?? '') !== hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR))
    ) {
        return array_merge(icct_nms_port_faults($host, $collector), $ntp, $udp);
    }
    $allowed = $collector
        ? array_map(
            'intval',
            array_column(
                db_fetch_assoc_prepared('SELECT id FROM graph_local WHERE host_id=?', [$id]),
                'id',
            ),
        )
        : array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id'));
    return array_merge(
        array_values(
            array_filter(
                $data['results'] ?? [],
                static fn($row) => !(int) $row['graph_id'] ||
                    in_array((int) $row['graph_id'], $allowed, true),
            ),
        ),
        icct_nms_port_faults($host, $collector),
        $ntp,
        $udp,
    );
}

/** Require a numeric full instance OID; scalar objects include their .0 instance. */
function icct_nms_fault_oid($value)
{
    if (
        !is_string($value) ||
        strlen($value) > 512 ||
        !preg_match('/^\.?([0-2])\.([0-9]+)(?:\.[0-9]+)+$/D', $value, $match)
    ) {
        throw new InvalidArgumentException(
            'Enter a numeric full instance OID, including .0 or the table index.',
        );
    }
    $parts = explode('.', ltrim($value, '.'));
    if (count($parts) > 128 || ((int) $match[1] < 2 && (float) $match[2] > 39)) {
        throw new InvalidArgumentException('Invalid SNMP OID.');
    }
    foreach ($parts as $part) {
        if (strlen($part) > 10 || (float) $part > 4294967295) {
            throw new InvalidArgumentException('Invalid SNMP OID component.');
        }
    }
    return implode('.', $parts);
}
function icct_nms_fault_numeric($value)
{
    if (!is_scalar($value)) {
        return null;
    }
    $text = trim((string) $value);
    $text = preg_replace(
        '/^(INTEGER|Gauge32|Unsigned32|Counter32|Counter64|Timeticks):\s*/i',
        '',
        $text,
    );
    if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*\((-?[0-9]+)\)$/D', $text, $match)) {
        $text = $match[1];
    }
    return is_numeric($text) && is_finite((float) $text) ? (float) $text : null;
}
function icct_nms_fault_snmp_read($host, $oid)
{
    return icct_nms_fault_numeric(
        icct_nms_snmp_read($host, $oid, static fn() => cacti_snmp_get(
            $host['hostname'],
            $host['snmp_community'],
            $oid,
            $host['snmp_version'],
            $host['snmp_username'],
            $host['snmp_password'],
            $host['snmp_auth_protocol'],
            $host['snmp_priv_passphrase'],
            $host['snmp_priv_protocol'],
            $host['snmp_context'],
            $host['snmp_port'],
            min(10000, max(1, (int) $host['snmp_timeout'])),
            min(1, max(0, (int) read_config_option('snmp_retries'))),
            'ICCT Fault',
            $host['snmp_engine_id'],
            SNMP_STRING_OUTPUT_ASCII,
        )),
    );
}

function icct_nms_udp_fault_parameters()
{
    return [
        'throughput' => ['label' => 'Receiver throughput', 'units' => 'Mbit/s'],
        'jitter' => ['label' => 'Receiver jitter', 'units' => 'ms'],
        'loss' => ['label' => 'Receiver packet loss', 'units' => '%'],
    ];
}

function icct_nms_udp_fault_observations($host, $rules)
{
    $rules = array_filter($rules, static fn($rule) => ($rule['source'] ?? '') === 'iperf3_udp');
    if (!$rules) {
        return [];
    }

    $latest = [];
    if ($host['disabled'] === '') {
        try {
            $assignment = icct_backend_diag_assignment((int) $host['id'], 'iperf3_udp');
            $latest =
                db_fetch_row_prepared(
                    "SELECT status, result_json, UNIX_TIMESTAMP(finished_at) AS sample_time
                 FROM plugin_icct_nms_diagnostic_jobs
                 WHERE host_id=? AND poller_id=? AND tool='iperf3_udp' AND config_hash=?
                     AND status IN ('complete','failed')
                 ORDER BY id DESC LIMIT 1",
                    [
                        (int) $host['id'],
                        (int) $host['poller_id'],
                        icct_backend_diag_signature($assignment),
                    ],
                ) ?:
                [];
        } catch (RuntimeException | InvalidArgumentException $failure) {
            // A disabled or unavailable diagnostic assignment has no current measurement.
        }
    }

    $result = json_decode($latest['result_json'] ?? '', true);
    $metrics =
        ($latest['status'] ?? '') === 'complete' && empty($result['self_test'])
            ? $result['udp_metrics'] ?? []
            : [];
    $parameters = icct_nms_udp_fault_parameters();
    $observations = [];
    foreach ($rules as $index => $rule) {
        $parameter = $rule['parameter'];
        $value = $metrics[$parameter] ?? null;
        $observations[] = [
            'rule' => $index,
            'graph_id' => 0,
            'graph' => $parameters[$parameter]['label'] ?? $parameter,
            'value' => $value,
            'sample_time' => $value !== null ? (int) $latest['sample_time'] : 0,
            'state' => $host['disabled'] !== '' ? 'Disabled' : icct_nms_fault_state($rule, $value),
        ];
    }
    return $observations;
}

