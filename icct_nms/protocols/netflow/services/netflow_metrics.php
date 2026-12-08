<?php
/** Stable native RRD names; five-minute traffic windows are GAUGE measurements. */
function icct_nms_netflow_metrics(): array
{
    return [
        'bandwidth' => ['Bandwidth', 'Mbps', 'traffic'],
        'packet_rate' => ['Packet rate', 'packets/s', 'traffic'],
        'flows' => ['Flow records', 'records/5 min', 'traffic'],
        'destinations' => ['Distinct destinations', 'IPs/5 min', 'traffic'],
        'ports' => ['Distinct destination ports', 'ports/5 min', 'traffic'],
        'smb_destinations' => ['SMB RPC destinations', 'IPs/5 min', 'traffic'],
        'syn_rate' => ['TCP SYN rate', 'packets/s', 'traffic'],
        'distributed_syn' => ['Peak distributed SYN rate', 'packets/s', 'traffic'],
        'scan_peer_peak' => ['Peak destinations per source', 'IPs/5 min', 'traffic'],
        'scan_port_peak' => ['Peak destination ports per source', 'ports/5 min', 'traffic'],
        'smb_peer_peak' => ['Peak SMB RPC destinations per source', 'IPs/5 min', 'traffic'],
        'syn_source_peak' => ['Peak SYN rate per source', 'packets/s', 'traffic'],
        'udp_dest_peak' => ['Peak UDP rate per destination', 'packets/s', 'traffic'],
        'icmp_dest_peak' => ['Peak ICMP rate per destination', 'packets/s', 'traffic'],
        'indicator_matches' => ['Known indicator matches', 'records/5 min', 'traffic'],
        'bw_base_ratio' => ['Bandwidth to recent baseline', 'ratio', 'traffic'],
        'port_util_peak' => ['Peak monitored port utilization', '%', 'traffic'],
        'collector_ok' => ['Collector available', '0/1', 'health'],
        'flow_age' => ['Last imported flow age', 'seconds', 'health'],
    ];
}
function icct_nms_netflow_output(array $values): string
{
    $out = [];
    foreach (icct_nms_netflow_metrics() as $key => $unused) {
        $v = $values[$key] ?? null;
        $out[] = $key . ':' . (is_numeric($v) && is_finite((float) $v) ? sprintf('%.8g', (float) $v) : 'U');
    }
    return implode(' ', $out);
}
