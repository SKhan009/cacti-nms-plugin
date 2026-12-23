<?php
// Exercise native provisioning only in a marked disposable Cacti instance.
$options = getopt('', ['cacti-root:', 'database:']);
$root = realpath($options['cacti-root'] ?? '');
$database = $options['database'] ?? '';
if (!$root || !preg_match('/^icct_discovery_qa_[a-zA-Z0-9_]+$/D', $database) ||
    (json_decode(@file_get_contents($root . '/.icct-disposable-qa.json'), true)['database'] ?? '') !== $database) {
    exit(2);
}
require $root . '/include/cli_check.php';
if (db_fetch_cell('SELECT DATABASE()') !== $database) exit(3);
$plugin = $root . '/plugins/icct_nms';
require_once $plugin . '/shared/services/bootstrap.php';
icct_nms_backend();
require_once $plugin . '/inventory/discovery/services/automation_onboarding.php';
require_once $plugin . '/protocols/ntp/services/ntp_template_selection.php';
require_once $plugin . '/protocols/netflow/services/netflow_template_selection.php';

function verifyPresetSync(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$nonce = bin2hex(random_bytes(3));
$ntp = icct_nms_ntp_default_selection();
$netflow = icct_nms_netflow_default_selection();
$ntp['graphs'] = array_slice($ntp['graphs'], 0, 2);
$netflow['graphs'] = array_slice($netflow['graphs'], 0, 2);
$ntpIndex = icct_nms_ntp_template_catalogue()['graphs'];
$netflowIndex = icct_nms_netflow_template_catalogue()['graphs'];
$ntpIds = array_map(static fn($hash) => $ntpIndex[$hash]['id'], $ntp['graphs']);
$netflowIds = array_map(static fn($hash) => $netflowIndex[$hash]['id'], $netflow['graphs']);
$ruleCatalogue = icct_nms_fault_catalogue();
$alarmRules = [];
foreach (['ntp' => $ntpIds[0], 'netflow' => $netflowIds[0]] as $protocol => $graph) {
    $match = array_values(array_filter($ruleCatalogue, static fn($row) => (int) $row['template_id'] === $graph));
    verifyPresetSync((bool) $match, 'No graph alarm source for ' . $protocol);
    $alarmRules[] = ['source'=>'rrd', 'template_id'=>$graph, 'metric_id'=>(int) $match[0]['metric_id'],
        'name'=>'QA inherited ' . $protocol, 'parameter'=>$match[0]['data_source_name'], 'units'=>'',
        'condition'=>'above', 'minimum'=>null, 'maximum'=>37, 'scale'=>1, 'severity'=>'Major', 'enabled'=>true,
        'email'=>false, 'audio'=>false];
}
$type = ['name'=>'QA protocol sync ' . $nonce, 'category_id'=>0, 'protocols'=>['ntp','netflow'],
    'configured_protocols'=>['ntp','netflow'],
    'protocol_settings'=>[
        'ntp'=>['method'=>'udp', 'server_address'=>'127.0.0.1', 'timeout'=>7, 'template_links'=>$ntp],
        'netflow'=>['collector'=>'127.0.0.1', 'destination_mode'=>'manual', 'port'=>22777, 'transport'=>'udp', 'expected_version'=>9, 'template_links'=>$netflow],
    ], 'alarms'=>['fault_rules'=>$alarmRules]];
$types = icct_nms_device_types();
$types['qa-sync-' . $nonce] = $type;
icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
    ['device_type_profiles', json_encode($types, JSON_THROW_ON_ERROR)]);
$network = random_int(100000, 999999);
icct_backend_category_execute('REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
    ['discovery_network_' . $network, json_encode(['onboard_type'=>'qa-sync-' . $nonce], JSON_THROW_ON_ERROR)]);
$base = (int) sql_save(['id'=>0, 'hash'=>md5($nonce), 'name'=>'QA base template ' . $nonce], 'host_template');
$baseGraph = (int) db_fetch_cell("SELECT id FROM graph_templates WHERE name NOT LIKE 'ICCT NMS - %' ORDER BY id LIMIT 1");
// A native protocol graph on the base template exercises the early Cacti hook.
foreach ([$baseGraph, $netflowIds[0]] as $graph) {
    icct_backend_category_execute('INSERT INTO host_template_graph(host_template_id,graph_template_id) VALUES(?,?)', [$base, $graph]);
}

foreach (['automation','manual'] as $mode) {
    $host = db_fetch_row('SELECT * FROM host ORDER BY id LIMIT 1');
    $host['id'] = 0;
    $host['description'] = "QA $mode protocol sync $nonce";
    $host['hostname'] = '2001:db8::' . $nonce[0] . $nonce[1] . ':' . substr($nonce, 2) . ':' . ($mode === 'automation' ? 'a' : 'b');
    $host['host_template_id'] = $base;
    $host['availability_method'] = 0;
    $host['snmp_version'] = 0;
    $host['disabled'] = '';
    if ($mode === 'automation') {
        icct_backend_category_execute(
            'INSERT INTO automation_processes(pid,poller_id,network_id,task,status,heartbeat) VALUES(?,?,?,?,?,NOW())',
            [getmypid(), (int) $host['poller_id'], $network, 'qa', 'running'],
        );
        try {
            $id = (int) automation_add_device(array_replace($host, [
                'host_template'=>$base, 'snmp_sysName'=>$host['description'], 'ip'=>$host['hostname'],
                'snmp_community'=>'', 'snmp_username'=>'', 'snmp_password'=>'', 'snmp_priv_passphrase'=>'',
            ]));
        } finally {
            icct_backend_category_execute('DELETE FROM automation_processes WHERE pid=? AND network_id=?', [getmypid(),$network]);
        }
        verifyPresetSync($id > 0, 'Native automation did not add the test device');
        $host = db_fetch_row_prepared('SELECT * FROM host WHERE id=?', [$id]);
        $status = json_decode(db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['automation_onboarding_' . $id]
        ), true, 16, JSON_THROW_ON_ERROR);
        verifyPresetSync(!empty($status['complete']), 'Automation failed: ' . json_encode($status));
    } else {
        require_once $root . '/include/global_form.php';
        require_once $root . "/lib/auth.php";
        $_SESSION["sess_user_id"] = (int) db_fetch_cell_prepared('SELECT id FROM user_auth WHERE username=?', ['admin']);
        require_once $plugin . '/shared/services/forms.php';
        require_once $plugin . '/configuration/services/configuration_history.php';
        require_once $plugin . '/inventory/services/inventory.php';
        require_once $plugin . '/graphs/services/graph_service.php';
        require_once $plugin . '/graphs/services/data_query_service.php';
        require_once $plugin . '/inventory/services/device_service.php';
        $id = icct_nms_save_device(0, icct_nms_defaults(), array_replace($host, [
            'category_id'=>0, 'device_type'=>$type['name'], 'short_name'=>'',
            'serial_number'=>'', 'mac_address'=>'', 'chassis_id'=>'', 'rack_id'=>0,
            'rack_position'=>'', 'cross_launch_url'=>'', 'new_device_protocols'=>'["ntp","netflow"]',
            'enabled'=>'1',
        ]));
        verifyPresetSync($id > 0, 'Manual test host could not be created');
        $host = db_fetch_row_prepared('SELECT * FROM host WHERE id=?', [$id]);
        icct_nms_ntp_store_assignment($id, []);
        icct_nms_netflow_store_assignment($id, $host, []);
    }
    $assignment = icct_nms_netflow_assignment($id);
    $ntpBinding = icct_nms_ntp_binding($id);
    verifyPresetSync((int) $assignment['port'] === 22777 && (int) icct_nms_ntp_assignment($id)['timeout'] === 7,
        "$mode settings did not inherit Device Type overrides");
    verifyPresetSync($ntpBinding['settings']['template_links']['graphs'] === $ntp['graphs'], "$mode NTP graph selection differs");
    $templateId = (int) db_fetch_cell_prepared('SELECT host_template_id FROM host WHERE id=?', [$id]);
    verifyPresetSync($templateId === $base, "$mode replaced the device template");
    $linked = array_map('intval', array_column(db_fetch_assoc_prepared(
        'SELECT graph_template_id FROM host_template_graph WHERE host_template_id=?', [$templateId]
    ), 'graph_template_id'));
    foreach (array_merge($ntp['queries'], $netflow['queries']) as $query) {
        verifyPresetSync((bool) db_fetch_cell_prepared(
            'SELECT COUNT(*) FROM host_snmp_query htq JOIN snmp_query sq ON sq.id=htq.snmp_query_id
             WHERE htq.host_id=? AND sq.hash=?', [$id, $query]
        ), "$mode omitted a selected data query from the device");
    }
    $instances = array_map('intval', array_column(db_fetch_assoc_prepared(
        'SELECT graph_template_id FROM graph_local WHERE host_id=? ORDER BY id', [$id]
    ), 'graph_template_id'));
    $expected = array_merge($ntpIds, $netflowIds);
    verifyPresetSync(count($linked) === 2 && !array_diff([$baseGraph,$netflowIds[0]], $linked),
        "$mode modified the shared device template");
    $attached = array_column(db_fetch_assoc_prepared(
        'SELECT graph_template_id FROM host_graph WHERE host_id=?', [$id]
    ), 'graph_template_id');
    verifyPresetSync(!array_diff($expected, $attached), "$mode omitted device protocol graphs");
    $protocolInstances = array_values(array_diff($instances, [$baseGraph]));
    verifyPresetSync(count($protocolInstances) === count($expected) && !array_diff($expected, $protocolInstances),
        "$mode instantiated unexpected protocol graphs");
    $names = array_column(icct_nms_fault_rules($id), 'name');
    verifyPresetSync(!array_diff(array_column($alarmRules, 'name'), $names), "$mode missing selected alarms");
    if ($mode === 'automation') icct_nms_automation_host_created($host, $network);
    icct_nms_ntp_store_assignment($id, []);
    icct_nms_netflow_store_assignment($id, $host, []);
    verifyPresetSync(count($instances) === (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM graph_local WHERE host_id=?', [$id]),
        "$mode repeat assigned duplicate graphs");
    if ($mode === 'manual') {
        icct_nms_netflow_store_assignment($id, $host, ['netflow_destination'=>'', 'netflow_destination_port'=>'22778']);
        $assigned = icct_nms_netflow_assignment($id);
        verifyPresetSync($assigned['destination_mode'] === 'automatic' && (int) $assigned['port'] === 22778,
            'Clearing the NetFlow destination did not restore the assigned collector');
    }
    echo "PASS $mode Device Type overrides, selected graph templates, base Device Template, alarms, and repeat saves.\n";
}
