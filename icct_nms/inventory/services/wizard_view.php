<?php

/** Load editable wizard panels without creating or updating a device. */
// Keep native SNMP availability for query editing; display the retained version for protocol fields.
$queryHost = $host;
if ($id && !icct_backend_protocol_enabled($id, 'snmp')) {
    $host['snmp_version'] = (int) icct_nms_meta('protocol_snmp_version_' . $id);
}
$discovery = icct_nms_discovery_assignment($id);
$diag = db_fetch_row_prepared(
    'SELECT p.* FROM plugin_icct_nms_diagnostic_devices d JOIN plugin_icct_nms_diagnostic_profiles p ON p.id=d.profile_id WHERE d.host_id=?',
    [$id],
);
$ssh = db_fetch_row_prepared(
    'SELECT p.*,d.monitoring FROM plugin_icct_nms_ssh_devices d JOIN plugin_icct_nms_ssh_presets p ON p.id=d.preset_id WHERE d.host_id=?',
    [$id],
);
if ($ssh && !icct_backend_protocol_enabled($id, 'ssh')) {
    $ssh['monitoring'] = (int) icct_nms_meta('protocol_ssh_monitoring_' . $id);
}
$serial = $id ? icct_backend_serial_assignment($id) : [];
$connections = icct_backend_serial_connections((int) $host['poller_id']);
$graphAssociations = $id ? icct_nms_graph_associations($id) : [];
$availableGraphTemplates = icct_nms_available_graph_templates($id);
$dataQueryAssociations = $id ? icct_nms_data_query_associations($id) : [];
$availableDataQueries = $id
    ? icct_nms_available_data_queries($id, $queryHost)
    : db_fetch_assoc('SELECT id,name FROM snmp_query ORDER BY name');
$dataQueryMethods = icct_nms_data_query_methods($queryHost);
$defaultDataQueryMethod = (int) read_config_option('reindex_method');
if (!isset($dataQueryMethods[$defaultDataQueryMethod])) {
    $defaultDataQueryMethod = 0;
}
