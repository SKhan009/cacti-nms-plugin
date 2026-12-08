<?php

/** Read-only alarm picker. Reuse native NMS device and graph permissions. */
function icct_chat_alarm_listing(int $deviceId, string $ticket): array
{
    if (!api_user_realm_auth('alarms.php')) {
        throw new InvalidArgumentException('Your account does not have permission to view alarms.');
    }
    if (!in_array($ticket, ['All', 'Raised', 'NotRaised'], true)) {
        throw new InvalidArgumentException('Choose a valid ticket filter.');
    }
    $devices = [];
    foreach (icct_nms_inventory() as $device) {
        $devices[(int)$device['id']] = [
            'id'=>(int)$device['id'], 'name'=>$device['description'], 'address'=>$device['hostname'],
        ];
    }
    $result = ['devices'=>array_values($devices), 'alarms'=>[], 'truncated'=>false];
    if ($deviceId === 0) return $result;
    if (!isset($devices[$deviceId])) throw new InvalidArgumentException('This device is unavailable or you do not have access.');
    $graphs = array_map('intval', array_column(icct_nms_device_graphs($deviceId), 'local_graph_id'));
    $graphFilter = 'graph_id=0' . ($graphs ? ' OR graph_id IN ('.implode(',', $graphs).')' : '');
    $rows = db_fetch_assoc_prepared(
        'SELECT alarm_key,name,description,severity,state,source,acknowledged,escalated,ticket_state,first_seen,last_seen ' .
        'FROM plugin_icct_nms_alarms WHERE host_id=? AND ('.$graphFilter.')' .
        ($ticket === 'All' ? '' : ' AND escalated=' . ($ticket === 'Raised' ? '1' : '0')) .
        ' ORDER BY last_seen DESC,alarm_key LIMIT 501', [$deviceId]
    );
    if (!is_array($rows)) throw new RuntimeException('Could not load alarms.');
    $result['truncated'] = count($rows)>500;
    $result['alarms'] = array_slice($rows,0,500);
    $keys = array_column($result['alarms'], 'alarm_key');
    if (!$keys) return $result;
    // Bound history to four latest workflow events per authorized alarm. A new
    // occurrence resets acknowledgement/tickets; never share details from an old one.
    $events = db_fetch_assoc_prepared(
        "SELECT h.id,h.alarm_key,h.event,h.actor_id,h.note,h.snapshot_json,h.created_at," .
        "COALESCE(NULLIF(u.full_name,''),u.username) AS actor_name FROM plugin_icct_nms_alarm_history h " .
        "JOIN (SELECT alarm_key,MAX(CASE WHEN event='Raised' THEN id END) AS raised_id," .
        "MAX(CASE WHEN event IN ('Acknowledged','Automatically acknowledged') THEN id END) AS ack_id," .
        "MAX(CASE WHEN event='Escalated' THEN id END) AS escalation_id," .
        "MAX(CASE WHEN event IN ('Escalated','Ticket progress','Ticket resolved','Ticket closed','Ticket reopened') THEN id END) AS ticket_id " .
        'FROM plugin_icct_nms_alarm_history WHERE alarm_key IN (' . implode(',', array_fill(0,count($keys),'?')) . ') GROUP BY alarm_key) latest ' .
        'ON h.alarm_key=latest.alarm_key AND h.id IN (latest.raised_id,latest.ack_id,latest.escalation_id,latest.ticket_id) ' .
        'LEFT JOIN user_auth u ON u.id=h.actor_id ORDER BY h.id DESC', $keys
    );
    if (!is_array($events)) throw new RuntimeException('Could not load alarm workflow details.');
    $history = [];
    foreach ($events as $event) $history[$event['alarm_key']][] = $event;
    foreach ($result['alarms'] as &$alarm) {
        $alarm['acknowledgement'] = null;
        $alarm['escalation'] = null;
        $alarm['ticket_details'] = null;
        foreach ($history[$alarm['alarm_key']] ?? [] as $event) {
            if ($event['event'] === 'Raised') break;
            $summary = ['actor'=>$event['actor_name'] ?: 'Unknown user', 'at'=>$event['created_at'], 'note'=>$event['note']];
            if ($event['event'] === 'Automatically acknowledged' && !(int)$event['actor_id']) $summary['actor'] = 'Automatic (port monitor)';
            if (!empty($alarm['acknowledged']) && in_array($event['event'], ['Acknowledged','Automatically acknowledged'], true) && $alarm['acknowledgement'] === null) {
                $alarm['acknowledgement'] = $summary;
            }
            if (!empty($alarm['escalated']) && $event['event'] === 'Escalated') $alarm['escalation'] = $summary;
            if (!empty($alarm['escalated']) && ($event['event'] === 'Escalated' || str_starts_with($event['event'], 'Ticket ')) && $alarm['ticket_details'] === null) {
                $snapshot = json_decode((string)$event['snapshot_json'], true);
                if (is_array($snapshot['ticket'] ?? null)) {
                    $details = $snapshot['ticket'];
                    $alarm['ticket_details'] = ['name'=>(string)($details['name'] ?? ''), 'severity'=>(string)($details['severity'] ?? ''), 'remarks'=>(string)($details['remarks'] ?? '')];
                }
            }
        }
    }
    unset($alarm);
    return $result;
}
