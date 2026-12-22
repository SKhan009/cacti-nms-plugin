<?php
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../../configuration/services/network_configuration_service.php';

$type = ['protocols'=>['snmp','ssh','ntp'], 'configured_protocols'=>['snmp','ssh','ntp','serial']];
foreach ([['ssh'], ['ssh','ntp'], ['snmp','ssh','ntp']] as $selected) {
    $selection = icct_nms_network_selection($type, $selected);
    if (($selection === null) !== ($selected === $type['protocols'])) throw new Exception('Inheritance mismatch');
    [$snapshot, $active] = icct_nms_automation_selection($type, [
        'onboard_selection'=>$selection, 'onboard_protocols'=>['snmp','lldp'],
    ]);
    if ($snapshot['protocols'] !== $selected || $active !== [...$selected, 'lldp'] ||
        $snapshot['configured_protocols'] !== $type['configured_protocols']) throw new Exception('Selection mismatch');
}
foreach ([[], ['serial'], ['unknown'], [['ssh']], 'snmp'] as $bad) {
    try {
        icct_nms_network_selection($type, $bad);
        throw new Exception('Accepted invalid or disabled selection');
    } catch (InvalidArgumentException $expected) {}
}
[, $active] = icct_nms_automation_selection(['protocols'=>['ntp']], ['onboard_selection'=>['ssh','ntp']]);
if ($active !== ['ntp']) throw new Exception('A disabled protocol was revived');
echo "PASS single, multiple, inherited, stale and invalid automation selections\n";
