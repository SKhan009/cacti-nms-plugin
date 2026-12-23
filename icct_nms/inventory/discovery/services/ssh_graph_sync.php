<?php

require_once __DIR__ . '/../../../presets/services/type_selections.php';
require_once __DIR__ . '/../../../protocols/ssh/metric_profile.php';

/** The SSH input is non-indexed. Use native host matches, never attach the rule's SNMP query to SSH. */
function icct_nms_ssh_graph_match(int $id, array $type): bool
{
    $ids = icct_nms_type_selected_ids($type, 'graph_rule_ids', 'graph_rule_id');
    if (!$ids) return true;
    foreach ($ids as $ruleId) {
        $rule = db_fetch_row_prepared('SELECT id,name,snmp_query_id,graph_type_id,enabled FROM automation_graph_rules WHERE id=?', [$ruleId]);
        if ($rule && $rule['enabled'] === 'on' &&
            get_matching_hosts($rule, AUTOMATION_RULE_TYPE_GRAPH_MATCH, 'h.id=' . $id)) return true;
    }
    return false;
}

/** Resolve the shipped graph identities against this site's imported Cacti templates. */
function icct_nms_ssh_graph_hashes(): array
{
    static $known;
    if (isset($known)) return $known;
    $installed = json_decode((string)db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['ssh_health_templates']), true)['graphs'] ?? null;
    if (is_array($installed) && $installed && array_values($installed) === $installed &&
        !array_filter($installed, static fn($hash) => !is_string($hash) || !preg_match('/^[a-f0-9]{32}$/D', $hash))) {
        return $known = $installed;
    }
    $xml = simplexml_load_file(__DIR__ . '/../../../protocols/ssh/cacti/icct_nms_ssh_health_templates.xml', SimpleXMLElement::class, LIBXML_NONET);
    if (!$xml) throw new RuntimeException('Unable to read the SSH template catalogue.');
    $hashes = [];
    foreach ($xml->children() as $key => $node) {
        if (preg_match('/^hash_00[0-9a-f]{4}([0-9a-f]{32})$/i', $key, $match)) $hashes[] = $match[1];
    }
    if (!$hashes) throw new RuntimeException('SSH graph catalogue is empty.');
    return $known = $hashes;
}

function icct_nms_ssh_graph_templates(int $id, ?array $selection = null): array
{
    // Custom Cacti graphs are eligible only when assigned to this device template
    // and every data source in the graph uses the SSH input.
    $custom = db_fetch_assoc_prepared("SELECT gt.id,gt.hash FROM host h
        JOIN host_template_graph link ON link.host_template_id=h.host_template_id
        JOIN graph_templates gt ON gt.id=link.graph_template_id
        JOIN graph_templates_item g ON g.graph_template_id=gt.id AND g.local_graph_id=0
        JOIN data_template_rrd r ON r.id=g.task_item_id
        JOIN data_template_data d ON d.data_template_id=r.data_template_id AND d.local_data_id=0
        JOIN data_input i ON i.id=d.data_input_id WHERE h.id=?
        GROUP BY gt.id,gt.hash HAVING MIN(i.input_string=?)=1",[$id,NMS_SSH_INPUT]);
    $hashes = array_values(array_unique(array_merge(icct_nms_ssh_graph_hashes(),array_column($custom,'hash'))));
    $rows = db_fetch_assoc_prepared(
        'SELECT DISTINCT gt.id,gt.hash,htg.graph_template_id AS assigned FROM graph_templates gt
         JOIN host h ON h.id=?
         LEFT JOIN host_template_graph htg ON htg.host_template_id=h.host_template_id AND htg.graph_template_id=gt.id
         WHERE gt.hash IN (' . implode(',', array_fill(0,count($hashes),'?')) . ')',
        array_merge([$id], $hashes));
    if (!$rows) throw new RuntimeException('Import the SSH health templates in Cacti before enabling SSH graphs.');
    if ($selection !== null) {
        $allowed = array_intersect($hashes, $selection['graphs'] ?? []);
        if (!$allowed) return [];
        $rows = array_filter($rows, static fn($row) => in_array($row['hash'], $allowed, true));
        $hashes = $allowed;
    }
    $linked = array_filter($rows, static fn($row) => !empty($row['assigned']));
    if (!$linked && count($rows) !== count($hashes)) throw new RuntimeException('The imported SSH graph set is incomplete.');
    return array_map('intval', array_column($linked ?: $rows, 'id'));
}

function icct_nms_sync_ssh_graphs(int $id, array $type): void
{
    if (!icct_backend_protocol_enabled($id, 'ssh')) return;
    require_once __DIR__ . '/../../../installation/services/ssh_catalogue.php';
    $selection = $type['protocol_settings']['ssh']['template_links'] ?? null;
    // Older presets have no explicit query selection. Keep their query available
    // even when automation is off or the device fails the graph rule.
    $bind = $selection === null || !empty($selection['queries']);
    if (!read_config_option('automation_graphs_enabled') ||
        !icct_nms_ssh_graph_match($id, $type)) {
        if ($bind) icct_nms_ssh_bind_query($id);
        return;
    }
    $lock = 'icct_ssh_graphs_' . $id;
    if ((int)db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('SSH graph synchronization is busy.');
    }
    try {
        foreach (icct_nms_ssh_graph_templates($id, $selection) as $template) {
            if (icct_nms_indexed_graph_is_suppressed($id, $template)) continue;
            icct_backend_category_execute('INSERT IGNORE INTO host_graph(host_id,graph_template_id) VALUES(?,?)', [$id,$template]);
            if (db_fetch_cell_prepared('SELECT id FROM graph_local WHERE host_id=? AND graph_template_id=? LIMIT 1', [$id,$template])) continue;
            $suggested = [];
            $sources = db_fetch_assoc_prepared('SELECT DISTINCT r.data_template_id FROM graph_templates_item i
                JOIN data_template_rrd r ON r.id=i.task_item_id WHERE i.graph_template_id=? AND i.local_graph_id=0',[$template]);
            if ($sources) {
                $profile = db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE step=? ORDER BY `default` DESC,id LIMIT 1',[(int)read_config_option('poller_interval')]);
                if (!$profile) throw new RuntimeException('No Cacti profile matches the polling interval.');
                foreach ($sources as $source) {
                    $suggested[$template]['data_template'][(int)$source['data_template_id']]['data_source_profile_id'] = (int)$profile;
                }
            }
            $created = create_complete_graph_from_template($template, $id, [], $suggested);
            if (empty($created['local_graph_id'])) throw new RuntimeException('Cacti could not create SSH graph template ' . $template);
            foreach ($created['local_data_id'] ?? [] as $source) push_out_host($id, (int)$source);
        }
        if ($bind) icct_nms_ssh_bind_query($id);
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
