<?php
/** Project configured site information only for this user's chat server list. */
function icct_chat_server_locations(array $node, array $peers): array
{
    global $config;
    $pollers = db_fetch_assoc('SELECT id,name,hostname FROM poller');
    $sites = array_column(db_fetch_assoc('SELECT id,name,latitude,longitude FROM sites'), null, 'id');
    $metadata = [];
    foreach (db_fetch_assoc("SELECT meta_key,meta_value FROM plugin_icct_nms_meta WHERE meta_key IN ('lnms_poller_sites','lnms_poller_coordinates')") as $row) {
        $metadata[$row['meta_key']] = json_decode($row['meta_value'], true) ?: [];
    }
    $normalize = static fn($name) => preg_replace('/\.local\.?$/', '', strtolower(trim((string)$name)));
    $result = [];
    foreach (array_merge([$node], $peers) as $server) {
        if ($server['node_id'] === $node['node_id']) {
            $matches = array_values(array_filter($pollers, static fn($p) => (int)$p['id'] === (int)($config['poller_id'] ?? 1)));
        } else {
            $name = $normalize($server['name']);
            $matches = array_values(array_filter($pollers, static fn($p) => $name !== '' && in_array($name, [$normalize($p['name']), $normalize($p['hostname'])], true)));
        }
        if (count($matches) !== 1) continue;
        $poller = $matches[0]['id'];
        $site = $sites[$metadata['lnms_poller_sites'][$poller] ?? 0] ?? null;
        if (!$site) continue;
        $point = $metadata['lnms_poller_coordinates'][$poller] ?? [$site['latitude'],$site['longitude']];
        $valid = is_array($point) && count($point) === 2 && isset($point[0],$point[1]) && is_numeric($point[0]) && is_numeric($point[1]) &&
            abs((float)$point[0]) <= 90 && abs((float)$point[1]) <= 180 && ((float)$point[0] != 0 || (float)$point[1] != 0);
        $result[$server['node_id']] = ['site'=>(string)$site['name'], 'coordinates'=>$valid?[(float)$point[0],(float)$point[1]]:null];
    }
    return $result;
}
