<?php
require_once __DIR__.'/../../protocols/snmp/services/cisco_core.php';
require_once __DIR__.'/../../protocols/shared/services/backend/protocol_state.php';

/** Read configuration only. Measurements always come from the corresponding graph RRD. */
function icct_limit_spec(string $hash, string $index): ?array
{
    if ($hash === icct_ups_hash('graph:runtime_left')) {
        return ['at_or_below',['.1.3.6.1.2.1.33.1.9.7.0'],'Low battery runtime'];
    }
    if (!ctype_digit($index)) return null;
    $base = '.1.3.6.1.4.1.9.9.13.1.';
    return match ($hash) {
        icct_cisco_hash('graph:temperature') => ['at_or_above',[$base.'3.1.4.'.$index],'Shutdown temperature'],
        icct_cisco_hash('graph:voltage') => ['outside',[$base.'2.1.4.'.$index,$base.'2.1.5.'.$index],'Shutdown voltage range'],
        default => null,
    };
}

function icct_read_limit(array $spec, callable $read): ?array
{
    [$condition,$oids] = $spec;
    $values = [];
    foreach ($oids as $oid) {
        $value = $read($oid);
        if (!is_numeric($value) || !is_finite((float)$value) || (float)(int)$value !== (float)$value) return null;
        $values[] = (int)$value;
    }
    if ($condition === 'outside') return $values[0] < $values[1] ? $values : null;
    if ($condition === 'at_or_below') return $values[0] >= 0 ? [$values[0],null] : null;
    return $values[0] <= 0 ? null : [null,$values[0]];
}

/** Per-graph keys prevent a limit on one sensor being applied to another. */
function icct_fault_device_limits(array $rules, int $id, ?array $collectHost, array &$snapshot): array
{
    $candidates = [];
    foreach ($rules as $rule) {
        if (($rule['source'] ?? '') === 'rrd' && !empty($rule['preset_key']) &&
            in_array($rule['parameter'],['temperature','voltage','runtime_left'],true)) {
            $candidates[(int)$rule['template_id']] = true;
        }
    }
    if (!$candidates || !$id) return $rules;
    $snapshot = [];
    $host = $collectHost ?? db_fetch_row_prepared('SELECT * FROM host WHERE id=?',[$id]);
    $active = $host && (int)$host['id']===$id && $host['disabled']==='' && (int)$host['snmp_version']>0 && icct_backend_protocol_enabled($id,'snmp');
    $profile = $active ? icct_nms_snmp_profile($host) : '';
    if ($collectHost === null && $active) {
        $saved = json_decode((string)db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',['fault_status_'.$id]),true);
        $age = time() - (int)($saved['time'] ?? 0);
        if ($age>=0 && $age<=2*icct_nms_poller_seconds() && ($saved['limits']['profile'] ?? '')===$profile) {
            $snapshot = $saved['limits'];
        }
    } else {
        $snapshot = ['profile'=>$profile,'bounds'=>[]];
    }
    $graphs = db_fetch_assoc_prepared('SELECT gl.id,gl.graph_template_id,gl.snmp_index,g.hash FROM graph_local gl
        JOIN graph_templates g ON g.id=gl.graph_template_id WHERE gl.host_id=? AND gl.graph_template_id IN ('.
        implode(',',array_keys($candidates)).') ORDER BY gl.id',[$id]);
    $limits = [];
    $deadline = $collectHost === null ? 0 : microtime(true) + min(60,max(10,icct_nms_poller_seconds()/3));
    foreach ($graphs as $graph) {
        $index = (string)$graph['snmp_index'];
        $spec = icct_limit_spec($graph['hash'],$index);
        if (!$spec) continue;
        $key = hash('sha256',"icct:limit:$id:".$graph['hash'].':'.$graph['id'].':'.$index);
        if ($collectHost !== null && $active && microtime(true)<$deadline) {
            try {
                $bounds = icct_read_limit($spec,static fn($oid)=>icct_nms_fault_snmp_read($host,$oid));
                if ($bounds !== null) $snapshot['bounds'][$key] = $bounds;
            } catch (Throwable $error) {
                // A missing SNMP object cannot supply an alarm limit.
            }
        }
        $limits[$graph['graph_template_id']][$key] = [$graph,$spec,$snapshot['bounds'][$key] ?? null];
    }
    $out = [];
    $saved = array_column($rules,null,'preset_key');
    foreach ($rules as $rule) {
        if (!empty($rule['limit_graph_id'])) continue;
        $matches = $limits[$rule['template_id'] ?? 0] ?? [];
        if (!$matches || ($rule['minimum'] ?? null) !== null || ($rule['maximum'] ?? null) !== null || empty($rule['preset_key'])) {
            $out[] = $rule;
            continue;
        }
        $manual = false;
        foreach ($matches as $key=>[$graph,$spec,$bounds]) {
            if ($bounds === null) {
                if (isset($saved[$key])) {
                    $missing = $saved[$key];
                    $missing['minimum'] = $missing['maximum'] = null;
                    $missing['limit_missing'] = true;
                    $out[] = $missing;
                }
                $manual = true;
                continue;
            }
            $bound = $saved[$key] ?? $rule;
            $bound['preset_key'] = $key;
            $bound['limit_graph_id'] = (int)$graph['id'];
            $bound['template_id'] = $rule['template_id'];
            $bound['metric_id'] = $rule['metric_id'];
            $bound['condition'] = $spec[0];
            [$bound['minimum'],$bound['maximum']] = $bounds;
            if (!isset($saved[$key])) {
                $bound['name'] = $spec[2].($graph['snmp_index']!==''?' — sensor '.$graph['snmp_index']:'');
                $bound['description'] = 'Limit reported by the device via SNMP. Updated on each collection.';
                $bound['severity'] = 'Critical';
            }
            $out[] = $bound;
        }
        if ($manual) $out[] = $rule;
    }
    return $out;
}

/** Consolidated RRD averages between codes do not represent a discrete sensor state. */
function icct_core_state_labels(string $hash): array
{
    static $states;
    if ($states === null) {
        $states = [
            icct_ups_hash('graph:battery_status')=>[1=>'Unknown','Normal','Low','Depleted'],
            icct_ups_hash('graph:output_source')=>[1=>'Other','None','Normal','Bypass','Battery','Booster','Reducer'],
            icct_ups_hash('graph:test_result')=>[1=>'Passed','Warning','Error','Aborted','In progress','No tests initiated'],
        ];
        foreach (['temp_state','volt_state','fan_state','power_state'] as $field) {
            $states[icct_cisco_hash('graph:'.$field)] = [1=>'Normal','Warning','Critical','Shutdown','Not present','Not functioning'];
        }
    }
    return $states[$hash] ?? [];
}

function icct_core_valid_sample(string $hash, float $sample): bool
{
    $states = icct_core_state_labels($hash);
    return !$states || ((float)(int)$sample === $sample && isset($states[(int)$sample]));
}
