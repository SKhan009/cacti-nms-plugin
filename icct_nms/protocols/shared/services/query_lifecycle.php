<?php
require_once __DIR__.'/../../snmp/services/cisco_core.php';
require_once __DIR__.'/../../snmp/services/sample_lifecycle.php';
require_once __DIR__.'/../../netflow/services/netflow_template_lifecycle.php';

/** Cacti has one callback per plugin/hook: preserve SNMP invalidation as well. */
function icct_nms_protocol_query_changed($data)
{
    $data = icct_nms_snmp_query_changed($data);
    if (is_array($data)) icct_snmp_core_associated($data);
    return icct_nms_netflow_query_associated($data);
}
