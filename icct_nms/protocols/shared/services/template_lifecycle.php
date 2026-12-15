<?php
require_once __DIR__.'/../../snmp/services/cisco_core.php';

require_once __DIR__ . '/../../ntp/services/ntp_template_lifecycle.php';
require_once __DIR__ . '/../../netflow/services/netflow_template_lifecycle.php';

/** Cacti permits one callback per plugin/hook; dispatch both native protocol families. */
function icct_nms_protocol_template_associated($data)
{
    $data = icct_nms_ntp_template_associated($data);
    if (is_array($data)) icct_snmp_core_associated($data);
    return icct_nms_netflow_template_associated($data);
}
