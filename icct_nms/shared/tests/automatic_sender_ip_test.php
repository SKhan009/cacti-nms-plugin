<?php
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../../protocols/syslog/services/syslog_normalize.php';
require_once __DIR__ . '/../../protocols/snmp/traps/services/trap_service.php';
function icct_backend_require_management($realm) {}
function icct_backend_require_device_access($id) {}
function db_fetch_cell_prepared($sql, $args) { return $GLOBALS['deviceIp']; }
function icct_backend_category_execute($sql, $args) { $GLOBALS['saved'] = $args; }
function db_fetch_assoc_prepared($sql, $args) {
    if (!str_contains($sql, 'INET6_ATON(h.hostname)')) throw new RuntimeException('Trap mapping must use the current device IP');
    return [['id' => 7]];
}
foreach (['192.0.2.10', '2001:db8::10'] as $ip) {
    $GLOBALS['deviceIp'] = $ip;
    icct_nms_save_trap_sender(7, ['trap_enabled' => '1', 'trap_source_address' => '192.0.2.99']);
    if ($GLOBALS['saved'] !== ['trap_sender_7', $ip]) throw new RuntimeException('Manual sender overrode the device IP');
    icct_nms_trap_bound_hosts(1, $ip);
}
icct_nms_save_trap_sender(7, ['trap_enabled' => '0']);
if ($GLOBALS['saved'] !== ['trap_sender_7']) throw new RuntimeException('Disabling traps failed');
echo "PASS: Trap sender follows device IPv4/IPv6, ignores manual overrides, and preserves disable.\n";
