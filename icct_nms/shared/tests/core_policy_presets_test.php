<?php
require_once __DIR__.'/../../installation/services/core_limits.php';

function expect_policy($pass, string $message): void
{
    if (!$pass) throw new RuntimeException($message);
}

$hash = str_repeat('a',32);
$metric = ['name'=>'Cisco - CPU Usage','hash'=>$hash,'graph_id'=>77,
    'metric_id'=>81,'data_source_name'=>'5min_cpu','units'=>'%'];
$cpu = icct_core_alarm_rules([$metric],'cisco');
expect_policy(array_column($cpu,'maximum') === [50,65,75,85,95], 'CPU preset thresholds');
expect_policy(array_column($cpu,'severity') === ['Information','Warning','Minor','Major','Critical'], 'CPU severities');
foreach ($cpu as $rule) {
    expect_policy(!$rule['enabled'] && $rule['condition']==='above' && !empty($rule['policy_default']), 'CPU preset defaults');
}
$legacy = $cpu[1];
expect_policy($legacy['preset_key'] === icct_core_policy_legacy_key('cisco',$hash,'5min_cpu'), 'Stable legacy identity');
$legacy['maximum'] = null;
$legacy['name'] = 'Cisco - CPU Usage — Threshold';
$legacy['description'] = 'Enter the approved limit in % before enabling this alarm.';
unset($legacy['policy_default']);
$legacy['enabled'] = true;
$migrated = icct_core_upgrade_policy_rules([$legacy],$hash,$metric['name'],77,[81=>'5min_cpu']);
expect_policy(count($migrated)===5 && array_column($migrated,'maximum') === [50,65,75,85,95], 'Legacy CPU upgrade');
expect_policy($migrated[1]['enabled'] && !$migrated[0]['enabled'], 'Retain selection only on original alarm');
expect_policy(icct_core_upgrade_policy_rules($migrated,$hash,$metric['name'],77,[81=>'5min_cpu'])===$migrated, 'Idempotent upgrade');
$custom = $legacy;
$custom['maximum'] = 72;
expect_policy(icct_core_upgrade_policy_rules([$custom],$hash,$metric['name'],77,[81=>'5min_cpu'])===[$custom], 'Do not override saved values');
expect_policy(icct_core_upgrade_policy_rules([$legacy],$hash,$metric['name'],77,[81=>'different'])===[$legacy], 'Verify metric binding');

foreach (['nonunicast_in','nonunicast_out','unicast_in','unicast_out'] as $field) {
    $packet = array_replace($metric,['data_source_name'=>$field,'units'=>'packets/s']);
    $p = icct_core_alarm_rules([$packet],'cisco')[0];
    expect_policy($p['maximum']===10000 && $p['condition']==='above', 'Directional packet threshold');
    $p['maximum']=null;
    unset($p['policy_default']);
    $updated=icct_core_upgrade_policy_rules([$p],$hash,$metric['name'],77,[81=>$field]);
    expect_policy(count($updated)===1 && $updated[0]['maximum']===10000, 'Existing packet preset upgrade');
}
foreach (['temperature'=>'C','voltage'=>'mV'] as $field=>$units) {
    $sensor=icct_core_alarm_rules([array_replace($metric,['data_source_name'=>$field,'units'=>$units])],'cisco')[0];
    expect_policy($sensor['maximum']===null && $sensor['minimum']===null, 'No invented hardware limit');
}

echo "Core policy presets and legacy migration OK\n";
