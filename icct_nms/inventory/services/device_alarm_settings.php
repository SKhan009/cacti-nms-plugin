<?php

// Display-only selection: do not change saved rules or alarm evaluation.
function icct_nms_enabled_alarm_settings(array $rules): array
{
    return array_values(array_filter($rules, static fn ($rule) => !empty($rule['enabled'])));
}

function icct_nms_enabled_port_alarm_settings(array $settings): array
{
    $rules = [];
    if (empty($settings['enabled'])) return $rules;

    foreach ($settings['ports'] as $index => $port) {
        if (empty($port['alarm'])) continue;
        foreach (['oper_severity' => 'Operational down', 'admin_severity' => 'Administrative down'] as $key => $condition) {
            if (empty($port[$key])) continue;
            $rules[] = [
                'name' => $port['name'] . ((int)$index <= 2147483647 ? ' (ifIndex ' . $index . ')' : '') . ' — ' . $condition,
                'severity' => $port[$key],
                'condition' => $condition,
                'enabled' => true,
            ];
        }
    }
    return $rules;
}

/** Display the actual saved passive match predicates, not invented OID readings. */
function icct_nms_passive_alarm_condition(array $rule): string
{
    $parts = [];
    if ($rule['source'] === 'trap') {
        $parts[] = 'SNMP Trap: ' . $rule['oid'];
        if (!empty($rule['varbind'])) $parts[] = $rule['varbind'] . ' = ' . ($rule['value'] ?? '');
    } else {
        $parts[] = 'Syslog';
        foreach (['severity_code'=>'Severity code', 'facility_code'=>'Facility code', 'program'=>'Program', 'message'=>'Message contains'] as $field=>$label) {
            if (isset($rule[$field]) && $rule[$field] !== '') $parts[] = $label . ': ' . $rule[$field];
        }
    }
    return implode(' · ', $parts);
}
