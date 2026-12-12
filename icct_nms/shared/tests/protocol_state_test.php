<?php
if (PHP_SAPI !== 'cli') exit(1);
set_error_handler(static function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
require __DIR__ . '/../../protocols/shared/services/backend/protocol_state.php';
require __DIR__ . '/../../inventory/discovery/services/automation_onboarding.php';
require_once __DIR__ . '/../../protocols/shared/services/protocol_service.php';
$meta = []; $writes = [];
function db_fetch_cell_prepared($sql, $args) { if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return 1; return $GLOBALS['meta'][$args[0]] ?? ''; }
function db_fetch_assoc($sql) { return []; }
function icct_backend_category_execute($sql, $args = []) {
    $GLOBALS['writes'][] = [$sql, $args];
    if (str_contains($sql, 'INTO plugin_icct_nms_meta') && !(str_contains($sql, 'meta_key=VALUES(meta_key)') && array_key_exists($args[0], $GLOBALS['meta']))) $GLOBALS['meta'][$args[0]] = $args[1];
}
function icct_backend_require_management($realm = 3) {}
function icct_backend_require_device_access($id) {}
function icct_backend_device_save($id, $values) { $GLOBALS['savedHost'] = $values; return $id; }
function checkState($value, $message) { if (!$value) throw new RuntimeException($message); }
foreach (['snmp', 'ssh', 'serial', 'syslog', 'netflow', 'ntp', 'cdp', 'lldp'] as $protocol) {
    checkState(icct_backend_protocol_enabled(7, $protocol), 'Legacy state remains enabled');
    icct_backend_protocol_state_write(7, $protocol, false);
    $action = in_array($protocol, ['cdp', 'lldp']) ? 'discovery' : $protocol;
    try {
        icct_backend_require_protocol_write(7, $action, ['discovery_protocol' => $protocol]);
        throw new LogicException('Disabled write accepted: ' . $protocol);
    } catch (RuntimeException $expected) {}
    icct_backend_protocol_state_write(7, $protocol, true);
    icct_backend_require_protocol_write(7, $action, ['discovery_protocol' => $protocol]);
}
$native = ['id'=>7, 'snmp_version'=>3, 'snmp_username'=>'test-user', 'snmp_context'=>'preserved'];
icct_nms_toggle_protocol(7, $native, ['protocol'=>'snmp', 'enabled'=>'0']);
checkState($savedHost['snmp_version'] === 0 && $savedHost['snmp_context'] === 'preserved', 'Disable stops native polling without dropping settings');
icct_nms_toggle_protocol(7, $savedHost, ['protocol'=>'snmp', 'enabled'=>'1']);
checkState($savedHost['snmp_version'] === 3 && $savedHost['snmp_username'] === 'test-user', 'Re-enable restores native version and settings');
$legacy = $native + ['snmp_auth_protocol'=>'', 'snmp_priv_protocol'=>'', 'snmp_password'=>'retained'];
icct_nms_remove_protocol(7, $legacy, ['protocol'=>'snmp']);
checkState($savedHost === array_replace($legacy, ['snmp_version'=>0]), 'Removing SNMP must preserve unused authentication fields without validating them as edits');
icct_backend_protocol_state_write(7, 'snmp', false);
foreach (['discovery'] as $action) {
    try { icct_backend_require_protocol_write(7, $action, []); throw new LogicException('Disabled SNMP child accepted'); }
    catch (RuntimeException $expected) {}
}
icct_backend_require_protocol_write(7, 'snmp', ['enable_protocol' => '1']);
checkState(!icct_backend_protocol_enabled(7, 'snmp'), 'Validation permission must not itself enable polling');
icct_backend_require_protocol_write(7, 'diagnostics', []);
icct_backend_require_protocol_write(7, 'trap_sender', []); // Independent receiver control.
$type = ['name'=>'Test', 'category_id'=>1, 'protocols'=>[], 'configured_protocols'=>['snmp', 'syslog', 'ntp']];
$meta['device_type_profiles'] = json_encode(['test'=>$type]);
$meta['discovery_network_4'] = json_encode(['onboard_type'=>'test']);
checkState(icct_nms_automation_defaults(4)[1] === [], 'Legacy syslog extra must not override a disabled type');
$meta['discovery_network_4'] = json_encode(['onboard_type'=>'test', 'onboard_protocols'=>['ssh']]);
checkState(icct_nms_automation_defaults(4)[1] === [], 'Legacy extras cannot override the selected preset');
$meta['discovery_network_4'] = json_encode(['onboard_type'=>'test', 'onboard_protocols'=>[]]);
icct_nms_automation_host_created(['id'=>8,'hostname'=>'192.0.2.8','poller_id'=>1,'snmp_version'=>2], 4);
foreach ($type['configured_protocols'] as $protocol) checkState(!icct_backend_protocol_enabled(8, $protocol), 'Automatic onboarding ignores disabled ' . $protocol);
checkState($meta['protocol_snmp_version_8'] === '2', 'Native SNMP version retained for re-enable');
checkState(count(array_filter($writes, fn($w)=>$w[0]==='UPDATE host SET snmp_version=0 WHERE id=?'))===1, 'Native SNMP polling stopped');
$type['protocols'] = ['ntp'];
$meta['device_type_profiles'] = json_encode(['test'=>$type]);
checkState(icct_nms_automation_defaults(4)[1] === ['ntp'], 'Network reads current enabled defaults');
icct_nms_remove_protocol(8, [], ['protocol'=>'ntp']);
checkState(end($writes)[0] === 'DELETE FROM plugin_icct_nms_ntp_monitors WHERE host_id=?', 'NTP removal must delete the collector assignment, not an obsolete table');
echo "PASS: protocol write guards, disable/re-enable state and network onboarding defaults.\n";

require_once __DIR__ . '/../../protocols/shared/services/backend/discovery.php';
require_once __DIR__ . '/../../protocols/shared/services/protocol_preset_service.php';
function read_config_option($key) { return $GLOBALS['testCadence'] ?? 60; }
foreach (['cdp', 'lldp', 'snmp_discovery'] as $section) {
    $meta['device_preset_overrides_7_' . $section] = '["interval_seconds","stale_seconds"]';
    $fields = ['interval_seconds' => 60, 'refresh_seconds' => 30];
    $expected = $fields + ($section === 'snmp_discovery' ? [] : ['enabled' => 1]);
    checkState(icct_nms_protocol_preset_validate($section, $fields) === $expected, 'Discovery settings save without a stale threshold');
    checkState(icct_nms_protocol_device_overrides(7)[$section] === ['interval_seconds'], 'Legacy overrides still load');
}
foreach ([10, 60, 300] as $cadence) {
    $GLOBALS['testCadence'] = $cadence;
    foreach (['lldp', 'cdp', 'snmp_discovery'] as $section) {
        foreach ([null, 61, 3600, []] as $oldInterval) {
            $input = $oldInterval === null ? [] : ['refresh_seconds' => 120];
            if ($oldInterval !== null) $input['interval_seconds'] = $oldInterval;
            checkState(icct_nms_protocol_preset_validate($section, $input) ===
                (['interval_seconds' => $cadence, 'refresh_seconds' => 30] + ($section === 'snmp_discovery' ? [] : ['enabled' => 1])),
                'Discovery must always use the current poller cadence');
        }
    }
}
echo "PASS: Discovery intervals follow poller changes and ignore submitted overrides.\n";

foreach (['cdp', 'lldp'] as $protocol) {
    $settings = icct_nms_protocol_preset_validate($protocol, ['enabled' => '0']);
    checkState($settings['enabled'] === 0 && $settings['refresh_seconds'] === 30, 'Automatic discovery requires no timing inputs');
}
$meta['protocol_defaults'] = '{"cdp":{"enabled":0},"lldp":{"enabled":1}}';
icct_backend_protocol_state_write(7, 'snmp', true);
icct_backend_protocol_state_write(7, 'cdp', true);
icct_backend_protocol_state_write(7, 'lldp', true);
$discoveryHost = ['host_id'=>7, 'protocol'=>'cdp,lldp'];
checkState(icct_backend_nd_host_methods($discoveryHost + ['snmp_version'=>2]) === ['lldp'], 'Inactive discovery was collected');
$meta['protocol_defaults'] = '{"cdp":{"enabled":1},"lldp":{"enabled":1}}';
foreach ([null, 0, '0', 4, '2c', true, ''] as $version) {
    $device = $discoveryHost + ['snmp_version'=>$version];
    checkState(icct_backend_nd_host_methods($device) === [], 'Discovery ran without a selected SNMP version');
    checkState(icct_backend_nd_host_methods($device, false) === ['cdp','lldp'], 'Saved methods lost while paused');
    foreach (['cdp', 'lldp'] as $method) {
        icct_nms_toggle_protocol(7, $device, ['protocol'=>$method, 'enabled'=>'0']);
        icct_nms_toggle_protocol(7, $device, ['protocol'=>$method, 'enabled'=>'1']);
        checkState(icct_backend_protocol_enabled(7, $method), 'Neighbour selection must be independent of SNMP');
    }
}
foreach ([1, '1', 2, '2', 3, '3'] as $version) {
    $device = $discoveryHost + ['snmp_version'=>$version];
    checkState(icct_backend_nd_host_methods($device) === ['cdp','lldp'], 'Selected version should be sufficient for neighbour validation');
    foreach (['cdp', 'lldp'] as $method) {
        icct_nms_toggle_protocol(7, $device, ['protocol'=>$method, 'enabled'=>'1']);
    }
}
echo "PASS: Automatic discovery status saves without timings and controls background collection.\n";

foreach (['snmp', 'snmp_notifications', 'ssh', 'serial', 'syslog', 'netflow', 'ntp', 'tacacs'] as $protocol) {
    icct_nms_save_protocol_preset(['preset_protocol'=>$protocol, 'preset_switch_only'=>'1', 'enabled'=>'0']);
    $meta['protocol_default_disabled_' . $protocol] = '1';
    checkState(!icct_backend_protocol_enabled(0, $protocol), 'Inactive preset did not reach new device state');
    icct_backend_protocol_state_write(7, $protocol, true);
    checkState(icct_backend_protocol_enabled(7, $protocol), 'Preset unexpectedly disabled an existing device');
    icct_nms_save_protocol_preset(['preset_protocol'=>$protocol, 'preset_switch_only'=>'1', 'enabled'=>'1']);
    $meta['protocol_default_disabled_' . $protocol] = '0';
    checkState(icct_backend_protocol_enabled(0, $protocol), 'Preset did not re-enable');
}
echo "PASS: All protocol preset switches preserve existing device state.\n";
