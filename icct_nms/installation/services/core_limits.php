<?php
require_once dirname(__DIR__,2).'/protocols/snmp/services/cisco_alarm_presets.php';

/** Match the entire 1.4.86 factory rule except server-local IDs. Edited rules never match. */
function icct_limit_signature(array $rule): string
{
    unset($rule['template_id'],$rule['metric_id']);
    ksort($rule);
    return hash('sha256',json_encode($rule,JSON_THROW_ON_ERROR));
}

function icct_upgrade_core_limits(): void
{
    global $config;
    if ((int)($config['poller_id'] ?? 1)>1) return;
    $factory = json_decode(file_get_contents(__DIR__.'/core_limits_1_4_86.json'),true,16,JSON_THROW_ON_ERROR);
    $rows = db_fetch_assoc("SELECT m.meta_key,m.meta_value,g.hash,g.name,g.id FROM plugin_icct_nms_meta m
        JOIN graph_templates g ON m.meta_key=CONCAT('graph_fault_presets_',g.id)
        WHERE m.meta_value LIKE '%Example threshold in %'");
    foreach ($rows as $row) {
        $rules = json_decode($row['meta_value'],true,64,JSON_THROW_ON_ERROR);
        $next = [];
        $seen = [];
        foreach ($rules as $rule) {
            $field = $rule['parameter'] ?? '';
            if (!in_array(icct_limit_signature($rule),$factory[$field] ?? [],true) ||
                (int)$rule['template_id'] !== (int)$row['id']) {
                $next[] = $rule;
                continue;
            }
            if (isset($seen[$field])) continue;
            $seen[$field] = true;
            $ups = $row['hash'] === icct_ups_hash('graph:'.$field);
            $options = match ($field) {
                'on_battery','line_bads','alarms_present' => icct_ups_scalars()[$field][3],
                'output_load' => icct_ups_lines()['Output'][1][$field][3],
                default => [],
            };
            $replacement = icct_core_alarm_rules([['name'=>$row['name'],'hash'=>$row['hash'],'graph_id'=>$row['id'],
                'metric_id'=>$rule['metric_id'],'data_source_name'=>$field,'units'=>$rule['units'],'options'=>$options]],
                $ups?'ups':'cisco');
            array_push($next,...$replacement);
        }
        if ($next !== $rules) {
            icct_mib_write('UPDATE plugin_icct_nms_meta SET meta_value=?,updated_at=NOW() WHERE meta_key=? AND BINARY meta_value=?',
                [json_encode($next,JSON_THROW_ON_ERROR),$row['meta_key'],$row['meta_value']]);
        }
    }
    icct_upgrade_policy_presets();
}


/** Upgrade only blank factory Core presets with a verified native metric and policy identity. */
function icct_core_upgrade_policy_rules(array $rules, string $hash, string $label, int $template, array $metrics): array
{
    $next = [];
    $keys = array_fill_keys(array_filter(array_column($rules,'preset_key')),true);
    foreach ($rules as $rule) {
        $field = $rule['parameter'] ?? '';
        $metric = (int)($rule['metric_id'] ?? 0);
        $family = $hash === icct_ups_hash('graph:'.$field) ? 'ups' : 'cisco';
        $legacyKey = icct_core_policy_legacy_key($family,$hash,$field);
        $legacyCondition = $family === 'ups' && $field==='charge_left' ? 'below' : 'above';
        if (($rule['source'] ?? '') !== 'rrd' || ($rule['preset_key'] ?? '') !== $legacyKey ||
            (int)($rule['template_id'] ?? 0) !== $template || ($metrics[$metric] ?? '') !== $field ||
            ($rule['condition'] ?? '') !== $legacyCondition || ($rule['minimum'] ?? null) !== null ||
            ($rule['maximum'] ?? null) !== null || !empty($rule['limit_graph_id']) ||
            !icct_core_policy_options($family,$field,$rule['units'] ?? '')) {
            $next[]=$rule;
            continue;
        }
        $defaults = icct_core_alarm_rules([['name'=>$label,'hash'=>$hash,'graph_id'=>$template,
            'metric_id'=>$metric,'data_source_name'=>$field,'units'=>$rule['units']]],$family);
        foreach ($defaults as $default) {
            if ($default['preset_key'] === $legacyKey) {
                // Preserve user names, severity overrides, switches and notifications.
                $primary = $rule;
                foreach (['minimum','maximum','condition','policy_default'] as $key) $primary[$key]=$default[$key];
                if (($rule['name'] ?? '') === $label.' — Threshold') $primary['name']=$default['name'];
                if (($rule['description'] ?? '') === 'Enter the approved limit in '.$rule['units'].' before enabling this alarm.') {
                    $primary['description']=$default['description'];
                }
                if (($rule['severity'] ?? '') === 'Warning') $primary['severity']=$default['severity'];
                $next[]=$primary;
            } elseif (!isset($keys[$default['preset_key']])) {
                $next[]=$default;
                $keys[$default['preset_key']]=true;
            }
        }
    }
    return $next;
}

function icct_upgrade_policy_presets(): void
{
    $rows = db_fetch_assoc("SELECT m.meta_key,m.meta_value,g.hash,g.name,g.id FROM plugin_icct_nms_meta m
        JOIN graph_templates g ON m.meta_key=CONCAT('graph_fault_presets_',g.id)
        WHERE m.meta_value LIKE '%null%'");
    foreach ($rows as $row) {
        $rules = json_decode($row['meta_value'],true,64,JSON_THROW_ON_ERROR);
        $metrics = array_column(db_fetch_assoc_prepared(
            'SELECT DISTINCT r.id,r.data_source_name FROM graph_templates_item i JOIN data_template_rrd r ON r.id=i.task_item_id
             WHERE i.graph_template_id=? AND i.local_graph_id=0 AND r.local_data_id=0',[(int)$row['id']]),'data_source_name','id');
        $next = icct_core_upgrade_policy_rules($rules,$row['hash'],$row['name'],(int)$row['id'],$metrics);
        if ($next !== $rules) {
            icct_mib_write('UPDATE plugin_icct_nms_meta SET meta_value=?,updated_at=NOW() WHERE meta_key=? AND BINARY meta_value=?',
                [json_encode($next,JSON_THROW_ON_ERROR),$row['meta_key'],$row['meta_value']]);
        }
    }
}
