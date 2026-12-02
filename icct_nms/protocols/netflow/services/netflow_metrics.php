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
        'collector_ok' => ['Collector available', '0/1', 'health'],
        'flow_age' => ['Last imported flow age', 'seconds', 'health'],
    ];
}
function icct_nms_netflow_output(array $values): string
{
    $out = [];
    foreach (icct_nms_netflow_metrics() as $key => $unused) {
        $v = $values[$key] ?? null;
        $out[] = $key . ':' . (is_numeric($v) && is_finite((float) $v) ? sprintf('%.10F', (float) $v) : 'U');
    }
    return implode(' ', $out);
}
