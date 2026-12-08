<?php

require_once __DIR__ . '/netflow_graph_upgrade.php';
require_once __DIR__ . '/netflow_scoped_graph.php';
require_once __DIR__ . '/netflow_rrd.php';
require_once __DIR__ . '/netflow_service.php';

/** These replace the legacy detectors. Aggregate trend presets remain optional. */
function icct_nms_netflow_cutover_metrics(): array
{
    return [
        'collector_ok', 'flow_age', 'bandwidth', 'bw_base_ratio', 'scan_peer_peak', 'scan_port_peak',
        'smb_peer_peak', 'syn_source_peak', 'distributed_syn', 'udp_dest_peak', 'icmp_dest_peak',
        'indicator_matches', 'port_util_peak',
    ];
}

function icct_nms_netflow_activate_graph_alarms(int $id, int $afterEpoch): array
{
    $assignment = icct_nms_netflow_assignment($id);
    if (!$assignment || empty($assignment['enabled'])) {
        throw new RuntimeException('An enabled NetFlow assignment is required.');
    }
    $sample = icct_nms_netflow_rrd_current($id, icct_nms_netflow_sample_interval($id));
    if (($sample['observed_epoch'] ?? 0) <= $afterEpoch) {
        throw new RuntimeException('Waiting for a completed post-migration Cacti poll.');
    }
    foreach (icct_nms_netflow_cutover_metrics() as $metric) {
        if (!is_numeric($sample['values'][$metric] ?? null)) {
            throw new RuntimeException('Waiting for a numeric RRD reading: ' . $metric);
        }
    }

    return icct_nms_netflow_rule_lock($id, static function () use ($id, $assignment, $sample) {
        $ruleKey = 'fault_rules_' . $id;
        $flag = 'netflow_graph_alarm_cutover_' . $id;
        $thresholdFields = [
            'bandwidth' => 'bandwidth_limit_mbps', 'scan_peer_peak' => 'scan_threshold',
            'scan_port_peak' => 'scan_threshold', 'smb_peer_peak' => 'scan_threshold',
            'syn_source_peak' => 'syn_pps_threshold', 'distributed_syn' => 'syn_pps_threshold',
            'udp_dest_peak' => 'udp_pps_threshold', 'icmp_dest_peak' => 'icmp_pps_threshold',
            'port_util_peak' => 'port_utilization_percent',
        ];
        $base = json_decode((string) db_fetch_cell_prepared(
            'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['netflow_alarm_preset_catalogue_v1'],
        ), true, 32, JSON_THROW_ON_ERROR);
        $primary = [];
        foreach (icct_nms_netflow_cutover_metrics() as $metric) {
            $rule = $base[$metric] ?? [];
            if (empty($rule['template_id']) || empty($rule['metric_id']) || !db_fetch_cell_prepared(
                'SELECT id FROM graph_local WHERE host_id=? AND graph_template_id=?', [$id, $rule['template_id']],
            )) {
                throw new RuntimeException('Missing device graph binding: ' . $metric);
            }
            if (isset($thresholdFields[$metric])) {
                $rule['maximum'] = $assignment[$thresholdFields[$metric]];
            }
            $rule['enabled'] = true;
            $primary[$rule['template_id'] . ':' . $rule['metric_id']] = $rule;
        }
        foreach (icct_nms_netflow_rules($id) as $rule) {
            if (!empty($rule['enabled'])) {
                throw new RuntimeException('An enabled custom rule needs a verified scoped RRD before cutover: ' . $rule['name']);
            }
            $bound = icct_nms_netflow_provision_scoped_graph($id, $rule)['rule'];
            $bound['preset_key'] = hash('sha256', 'netflow-scoped:' . $id . ':' . $rule['id']);
            $primary[$bound['template_id'] . ':' . $bound['metric_id']] = $bound;
        }
        icct_backend_category_execute('START TRANSACTION', []);
        try {
            $stored = db_fetch_cell_prepared(
                'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=? FOR UPDATE', [$ruleKey],
            );
            $rules = $stored ? json_decode($stored, true, 64, JSON_THROW_ON_ERROR)
                : icct_nms_type_alarm_defaults($id, 'fault_rules');
            $updated = [];
            foreach ($rules as &$existing) {
                $binding = ($existing['template_id'] ?? 0) . ':' . ($existing['metric_id'] ?? 0);
                if (($existing['source'] ?? 'rrd') !== 'rrd' || !isset($primary[$binding])) continue;
                if (($existing['preset_key'] ?? '') === $primary[$binding]['preset_key']) {
                    $existing = array_replace($primary[$binding], $existing, ['enabled' => $primary[$binding]['enabled']]);
                    $updated[$binding] = true;
                } else {
                    $existing['enabled'] = false;
                }
            }
            unset($existing);
            $rules = array_merge($rules, array_values(array_diff_key($primary, $updated)));
            icct_backend_category_execute(
                "UPDATE plugin_icct_nms_netflow_events SET state='Resolved', closed_at=NOW(), updated_at=NOW()
                 WHERE host_id=? AND state='Active'", [$id],
            );
            foreach ([$ruleKey => json_encode($rules, JSON_THROW_ON_ERROR), $flag => '1'] as $key => $value) {
                icct_backend_category_execute(
                    'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())
                     ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()', [$key, $value],
                );
            }
            icct_backend_category_execute('COMMIT', []);
        } catch (Throwable $error) {
            icct_backend_category_execute('ROLLBACK', []);
            throw $error;
        }
        return $sample;
    });
}
