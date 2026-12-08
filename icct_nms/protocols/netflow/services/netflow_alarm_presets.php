<?php

require_once __DIR__ . '/../../../fcaps/services/graph_alarm_severities.php';

/** Default alarm policies. Unbound policies are stored until their graph sources are installed. */
function icct_nms_netflow_alarm_preset_definitions(): array
{
    return [
        'collector_ok'=>['Collector unavailable','below',1,null,'Major','Check the NetFlow receiver service and its listener.'],
        'flow_age'=>['No recent flow data','above',null,900,'Warning','Check exporter connectivity and expected traffic.'],
        'bandwidth'=>['High bandwidth','at_or_above',null,100,'Major','Review top talkers and expected traffic.'],
        'packet_rate'=>['High aggregate packet rate','at_or_above',null,10000,'Warning','Compare aggregate packet rate with the normal traffic profile.'],
        'flows'=>['High flow record count','at_or_above',null,10000,'Information','Check exporter configuration and changes in traffic volume.'],
        'destinations'=>['High aggregate destination count','at_or_above',null,100,'Minor','Review distinct destination IPs across the exporter.'],
        'ports'=>['High aggregate destination port count','at_or_above',null,100,'Minor','Review distinct destination ports across the exporter.'],
        'smb_destinations'=>['High aggregate SMB/RPC destination count','at_or_above',null,100,'Warning','Review SMB/RPC traffic across the exporter.'],
        'syn_rate'=>['High aggregate SYN rate','at_or_above',null,1000,'Warning','Review the SYN trend alongside per-source and per-destination peaks.'],
        'bw_base_ratio'=>['Bandwidth above recent baseline','above',null,3,'Major','Review traffic against the recent baseline.'],
        'scan_peer_peak'=>['Possible host scan','at_or_above',null,100,'Major','Review distinct destinations for the source.'],
        'scan_port_peak'=>['Possible port scan','at_or_above',null,100,'Major','Review destination ports for the source.'],
        'smb_peer_peak'=>['Possible SMB/RPC lateral scan','at_or_above',null,100,'Major','Investigate the originating endpoint.'],
        'syn_source_peak'=>['Possible SYN flood','at_or_above',null,1000,'Critical','Review sources and affected destinations.'],
        'distributed_syn'=>['Possible distributed SYN flood','at_or_above',null,1000,'Critical','Review contributing sources and the affected destination.'],
        'udp_dest_peak'=>['Possible UDP flood','at_or_above',null,10000,'Critical','Review UDP traffic to the destination.'],
        'icmp_dest_peak'=>['Possible ICMP flood','at_or_above',null,1000,'Critical','Review ICMP traffic to the destination.'],
        'indicator_matches'=>['Known malicious IP match','at_or_above',null,1,'Major','Review matching flows and verify the indicator.'],
        'port_util_peak'=>['High monitored port utilization','at_or_above',null,90,'Major','Review interface capacity and top talkers.'],
    ];
}

/** Explain what each graph measures and where to look when its threshold is crossed. */
function icct_nms_netflow_alarm_guidance(): array
{
    return [
        'collector_ok' => ['The Cacti reading drops below 1 when the NetFlow receiver is unavailable.', 'Run Test Reception. Check the receiver service, listener address, transport and destination port.'],
        'flow_age' => ['The last imported flow is older than the configured limit.', 'Check that the exporter is sending traffic to the saved address and port. Confirm packet arrival and decoding in Test Reception.'],
        'bandwidth' => ['Average exported traffic across the device reaches the configured Mbps limit.', 'Open Top Talkers for the alarm window. Check for expected transfers and compare with interface utilization before changing the limit.'],
        'packet_rate' => ['The aggregate packet rate reaches the configured packets-per-second limit.', 'Break down the same time range by protocol and destination. Compare the spike with typical traffic.'],
        'flows' => ['The number of imported flow records reaches the configured limit for a five-minute window.', 'Check for an increase in short connections or a recent change to exporter timeouts or sampling.'],
        'destinations' => ['The device reports an unusually high count of distinct destination IPs.', 'Review Top Talkers and Traffic Records for the source IPs contributing to the increase.'],
        'ports' => ['The device reports an unusually high count of distinct destination ports.', 'Check Traffic Records for the sources and destination hosts using the extra ports.'],
        'smb_destinations' => ['The exporter reports many distinct destinations on SMB or RPC ports.', 'Check the originating systems against expected file sharing, backups or management jobs.'],
        'syn_rate' => ['The aggregate rate of TCP SYN packets without ACK reaches the configured limit.', 'Use Traffic Records and the SYN peak graphs to identify the sources and destinations driving the rate.'],
        'bw_base_ratio' => ['Current bandwidth exceeds the configured multiple of the recent traffic baseline.', 'Compare the bandwidth graph with the preceding hour and look for scheduled work or an unexpected top talker.'],
        'scan_peer_peak' => ['One source contacted at least the configured number of distinct destination IPs within five minutes.', 'Identify the source in Traffic Records and check whether it is an approved discovery or scanning system.'],
        'scan_port_peak' => ['One source contacted at least the configured number of distinct destination ports within five minutes.', 'Review the source and target IPs in Traffic Records and confirm whether the activity was expected.'],
        'smb_peer_peak' => ['One source reached many destinations on SMB or RPC ports within five minutes.', 'Check whether the source is an approved management or backup host. Investigate unexpected endpoint activity.'],
        'syn_source_peak' => ['The highest per-source rate of TCP SYN packets without ACK reaches the configured limit.', 'Identify the source and affected destinations. Check destination service health and correlate with firewall logs.'],
        'distributed_syn' => ['Several sources sent TCP SYN packets without ACK to the same destination at a combined rate above the limit.', 'Identify the destination and contributing sources. Check service availability and correlate with edge or firewall logs.'],
        'udp_dest_peak' => ['The highest UDP packet rate to a single destination reaches the configured limit.', 'Identify the destination and UDP service in Traffic Records. Confirm whether the traffic is expected and whether the service is affected.'],
        'icmp_dest_peak' => ['The highest observed ICMP or ICMPv6 packet rate to a destination reaches the configured limit.', 'Identify the destination and source IPs in Traffic Records. Check expected diagnostics and the destination’s availability.'],
        'indicator_matches' => ['A stored flow endpoint matches a configured IP indicator.', 'Validate the indicator, then review the matching endpoints and timestamps with endpoint or firewall logs.'],
        'port_util_peak' => ['The highest monitored physical-port utilization reaches the configured percentage of link capacity.', 'Open Port Config to identify the busy interface and check its negotiated speed. Review top talkers during the same interval.'],
    ];
}

/** Reuse graph-associated presets and preserve saved operator overrides. */
function icct_nms_netflow_install_alarm_presets(): void
{
    $definitions = icct_nms_netflow_alarm_preset_definitions();
    $metrics = icct_nms_netflow_metrics();
    $catalogue = [];
    $guidance = icct_nms_netflow_alarm_guidance();
    foreach ($definitions as $metric=>[$name,$condition,$minimum,$maximum,$severity,$action]) {
        $health = in_array($metric, ['collector_ok','flow_age'], true);
        $graph=(int)db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE hash=?',[icct_nms_netflow_template_hash('graph:'.$metric)]);
        $field=(int)db_fetch_cell_prepared('SELECT r.id FROM data_template_rrd r JOIN data_template d ON d.id=r.data_template_id WHERE d.hash=? AND r.local_data_id=0 AND r.data_source_name=?',[icct_nms_netflow_template_hash('data'),$metric]);
        if ($health && (!$graph || !$field)) throw new RuntimeException('NetFlow alarm graph is missing: '.$metric);
        $rule=[
            'preset_key'=>hash('sha256','icct_nms:netflow:alarm:v1:'.$metric),
            'source'=>'rrd','template_id'=>$graph,'metric_id'=>$field,'parameter'=>$metric,
            'name'=>'NetFlow '.$name,'units'=>$metrics[$metric][1] ?? '','oid'=>'','scale'=>1,
            'condition'=>$condition,'minimum'=>$minimum,'maximum'=>$maximum,'severity'=>$severity,
            'description'=>$guidance[$metric][0],
            'corrective_action'=>$guidance[$metric][1],'email_recipients'=>'','enabled'=>$health,'email'=>false,'audio'=>false,
        ];
        $catalogue[$metric] = $rule;
        if (!$graph || !$field) continue;
        icct_nms_seed_graph_alarm_severities($rule);
    }
    icct_backend_category_execute(
        'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())
         ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
        ['netflow_alarm_preset_catalogue_v1', json_encode($catalogue, JSON_THROW_ON_ERROR)]);
}

/** Materialize effective built-in thresholds once; later edits and upgrades preserve them. */
function icct_nms_netflow_seed_alarm_settings(int $id): void
{
    require_once __DIR__.'/netflow_service.php';
    $assignment=icct_nms_netflow_assignment($id);
    if (!$assignment) return;
    $thresholds=array_intersect_key($assignment,icct_nms_netflow_alarm_ranges());
    icct_backend_category_execute('INSERT IGNORE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['netflow_alarm_thresholds_'.$id,json_encode($thresholds,JSON_THROW_ON_ERROR)]);
}
