<?php
require_once __DIR__.'/cadence.php';

/** Retry provisioning after discovery, credential approval or rule edits. Never replace a device template here. */
function nms_ssh_reconcile(): void
{
    global $config;
    $collector = (int)$config['poller_id'];
    if ($collector < 1 || !icct_backend_ssh_enabled()) return;
    nms_ssh_sync_cadence($collector);
    if (!read_config_option('automation_graphs_enabled')) return;
    $hosts = db_fetch_assoc_prepared("SELECT h.id,h.host_template_id,h.snmp_sysDescr,h.snmp_sysObjectID,h.snmp_sysName
        FROM host h JOIN plugin_icct_nms_ssh_devices d ON d.host_id=h.id
        JOIN plugin_icct_nms_ssh_presets p ON p.id=d.preset_id
        WHERE h.poller_id=? AND h.deleted='' AND h.disabled='' AND d.monitoring=1 AND p.enabled=1
        AND d.host_key<>'' AND d.verified_endpoint=CONCAT(LOWER(h.hostname),':',p.port)",[$collector]);
    if (!$hosts) return;
    require_once $config['base_path'].'/lib/api_automation.php';
    require_once $config['base_path'].'/lib/template.php';
    require_once $config['base_path'].'/lib/utility.php';
    require_once __DIR__.'/../../graphs/services/indexed_graph_removal.php';
    require_once __DIR__.'/../../inventory/discovery/services/automation_onboarding.php';
    foreach ($hosts as $host) {
        $id = (int)$host['id'];
        try {
            if (!icct_backend_protocol_enabled($id,'ssh')) continue;
            $type = icct_nms_device_type_preset($id);
            if (isset($type['protocols']) && !in_array('ssh',$type['protocols'],true)) continue;
            if (icct_nms_type_selected_ids($type,'automation_rule_ids','automation_rule_id')) {
                $rule = icct_nms_selected_device_rule($type,$host);
                if (!$rule || (int)$rule['host_template'] !== (int)$host['host_template_id']) continue;
            }
            icct_nms_sync_ssh_graphs($id,$type);
        } catch (Throwable $e) {
            cacti_log("SSH provisioning for host $id: ".$e->getMessage(),false,'ICCT NMS');
        }
    }
}
