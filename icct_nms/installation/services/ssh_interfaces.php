<?php
/** One interface identity shared by the Cacti script query and Port Config. */
function icct_nms_ssh_interface_index(array $ports): array
{
    $indexed = [];
    foreach ($ports as $port) {
        $index = $port['index'] ?? null;
        if (!is_int($index) || $index < 1 || ($port['name'] ?? '') === '' || !empty($port['hardware'])) continue;
        if (isset($indexed[$index])) throw new RuntimeException('Duplicate SSH interface index.');
        $indexed[$index] = $port;
    }
    ksort($indexed, SORT_NUMERIC);
    return $indexed;
}

function icct_nms_ssh_interface_fields(array $port): array
{
    $values = [];
    foreach (['ifIndex'=>'index','ifName'=>'name','ifDescr'=>'description','ifAlias'=>'alias',
        'ifPhysAddress'=>'mac','ifMtu'=>'mtu','ifAdminStatus'=>'admin','ifOperStatus'=>'oper'] as $field=>$key) {
        if (isset($port[$key])) {
            $values[$field] = trim(preg_replace('/[[:cntrl:]]/', ' ', (string)$port[$key]));
        }
    }
    foreach (['In'=>'rx', 'Out'=>'tx'] as $direction=>$side) {
        foreach (['HC%sOctets'=>'bytes','%sErrors'=>'errors','%sDiscards'=>'dropped'] as $suffix=>$key) {
            $value = $port['stats'][$side][$key] ?? null;
            if (is_int($value) && $value >= 0) $values['if'.sprintf($suffix,$direction)] = (string)$value;
        }
    }
    return $values;
}

function icct_nms_ssh_interface_snapshot(int $id): array
{
    if (!icct_backend_ssh_enabled()) return [];
    $host = db_fetch_row_prepared("SELECT * FROM host WHERE id=? AND deleted='' AND disabled=''", [$id]);
    if (!$host) return [];
    $snapshot = json_decode((string)db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', ['ports_ssh_snapshot_'.$id]), true);
    $age = time() - (int)($snapshot['time'] ?? 0);
    if (empty($snapshot['ports']) || !empty($snapshot['error']) || $age < 0 ||
        $age > 2 * icct_nms_poller_seconds() ||
        ($snapshot['signature'] ?? '') !== icct_backend_ports_signature($host) ||
        !icct_nms_ssh_ports_permitted($host, $snapshot)) return [];
    try {
        icct_backend_ssh_current_sample($id);
    } catch (RuntimeException | JsonException $error) {
        return [];
    }
    return $snapshot;
}

function icct_nms_ssh_interface_rows(int $id): array
{
    $snapshot = icct_nms_ssh_interface_snapshot($id);
    if (!$snapshot) return [];
    return array_map('icct_nms_ssh_interface_fields', icct_nms_ssh_interface_index($snapshot['ports']));
}

function icct_nms_ssh_interface_query(): int
{
    return (int)db_fetch_cell_prepared('SELECT q.id FROM snmp_query q JOIN data_input i ON q.data_input_id=i.id
        WHERE q.xml_path=? AND i.type_id=? ORDER BY q.id LIMIT 1',
        ['<path_cacti>/resource/script_queries/icct_nms/ssh_interfaces.xml', DATA_INPUT_TYPE_SCRIPT_QUERY]);
}

/** Refresh only changed interface identities. Counters are read directly from the current sample. */
function icct_nms_ssh_reindex_interfaces(): void
{
    global $config;
    $query = icct_nms_ssh_interface_query();
    if (!$query) return;
    $hosts = db_fetch_assoc_prepared("SELECT h.id FROM host h JOIN host_snmp_query q ON q.host_id=h.id
        JOIN plugin_icct_nms_ssh_devices d ON d.host_id=h.id
        WHERE h.poller_id=? AND h.deleted='' AND h.disabled='' AND d.monitoring=1 AND q.reindex_method<>0 AND q.snmp_query_id=?",
        [(int)$config['poller_id'],$query]);
    foreach ($hosts ?: [] as $host) {
        $id = (int)$host['id'];
        try {
            $rows = icct_nms_ssh_interface_rows($id);
            if (!$rows) continue;
            $cached = db_fetch_assoc_prepared("SELECT snmp_index,field_name,field_value FROM host_snmp_cache
                WHERE host_id=? AND snmp_query_id=? AND present=1", [$id,$query]);
            $current = [];
            foreach ($cached ?: [] as $row) $current[$row['snmp_index']][$row['field_name']] = $row['field_value'];
            $wanted = [];
            foreach ($rows as $index=>$values) {
                foreach (['ifIndex','ifName','ifDescr','ifAlias','ifPhysAddress','ifMtu'] as $key) {
                    $wanted[$index][$key] = $values[$key] ?? '';
                }
            }
            if (count($current) === count($wanted)) {
                $different = false;
                foreach ($wanted as $index=>$fields) {
                    foreach ($fields as $key=>$value) {
                        if (($current[$index][$key] ?? '') !== $value) { $different = true; break 2; }
                    }
                }
                if (!$different) continue;
            }
            require_once $config['base_path'].'/lib/data_query.php';
            run_data_query($id, $query);
        } catch (Throwable $error) {
            cacti_log('SSH interface query refresh failed for device '.$id, false, 'ICCT NMS');
            continue;
        }
    }
}
