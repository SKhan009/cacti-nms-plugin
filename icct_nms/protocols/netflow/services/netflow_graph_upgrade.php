<?php

require_once __DIR__ . '/netflow_templates.php';
require_once __DIR__ . '/../../../shared/services/backend.php';

/** Run RRDtool and copy operations without a shell or an inherited cache daemon. */
function icct_nms_netflow_upgrade_command(array $command): string
{
    $environment = getenv();
    unset($environment['RRDCACHED_ADDRESS']);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
    if (!is_resource($process)) throw new RuntimeException('Unable to start ' . basename($command[0]));
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException(basename($command[0]) . ' failed: ' . trim((string) $output));
    }
    return $output;
}

function icct_nms_netflow_upgrade_rrd(string $path, string $rrdtool, array $fields, bool $apply): array
{
    $info = icct_nms_netflow_upgrade_command([$rrdtool, 'info', $path]);
    preg_match_all('/^ds\[([^\]]+)\]\.type = /m', $info, $matches);
    $missing = array_diff_key($fields, array_fill_keys($matches[1], true));
    if (!$apply || !$missing) return array_keys($missing);

    // RRDtool 1.7 tune can append fields while keeping the existing step, RRAs and values.
    $temporary = tempnam(dirname($path), '.icct-netflow-');
    if ($temporary === false || dirname($temporary) !== dirname($path)) {
        if ($temporary !== false) unlink($temporary);
        throw new RuntimeException('Cannot stage the RRD beside the original.');
    }
    try {
        $digest = hash_file('sha256', $path);
        if ($digest === false) throw new RuntimeException('Unable to hash the original RRD.');
        icct_nms_netflow_upgrade_command(['/usr/bin/cp', '--preserve=all', '--', $path, $temporary]);
        $args = [];
        foreach ($missing as $name => $field) {
            if (!preg_match('/^[a-z_][a-z0-9_]{0,18}$/D', $name) || (int) $field['data_source_type_id'] !== 1 ||
                (int) $field['rrd_heartbeat'] < 1) {
                throw new RuntimeException('Unexpected NetFlow template definition: ' . $name);
            }
            $bounds = [];
            foreach (['rrd_minimum', 'rrd_maximum'] as $bound) {
                $value = (string) $field[$bound];
                if ($value !== 'U' && (!is_numeric($value) || !is_finite((float) $value))) {
                    throw new RuntimeException('Invalid RRD bound for ' . $name);
                }
                $bounds[] = $value;
            }
            $args[] = implode(':', ['DS', $name, 'GAUGE', (int) $field['rrd_heartbeat'], ...$bounds]);
        }
        icct_nms_netflow_upgrade_command([$rrdtool, 'tune', $temporary, ...$args]);
        $expanded = icct_nms_netflow_upgrade_command([$rrdtool, 'info', $temporary]);
        preg_match_all('/^ds\[([^\]]+)\]\.type = /m', $expanded, $names);
        if (array_diff([...$matches[1], ...array_keys($fields)], $names[1]) ||
            hash_file('sha256', $path) !== $digest) {
            throw new RuntimeException('RRD expansion was incomplete or a writer is still updating the original.');
        }
        // Protect the byte-identical original even if the SQL phase has to be retried.
        $backup = $path . '.icct-netflow-10-to-19-' . $digest . '.bak';
        if ((!file_exists($backup) && !link($path, $backup)) || hash_file('sha256', $backup) !== $digest ||
            !rename($temporary, $path)) {
            throw new RuntimeException('Could not retain the backup and publish the expanded RRD.');
        }
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
    return array_keys($missing);
}

/** Repair existing objects only. Never reprovision graphs or write assignment/preset records. */
function icct_nms_netflow_bind_expanded_graphs(int $hostId, bool $apply = false): array
{
    global $config;
    require_once $config['base_path'] . '/lib/utility.php';
    require_once $config['base_path'] . '/lib/api_data_source.php';
    $lock = 'icct_netflow_native_' . $hostId;
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,10)', [$lock]) !== 1) {
        throw new RuntimeException('NetFlow graph provisioning is busy.');
    }
    try {
        $sources = db_fetch_assoc_prepared(
            'SELECT dl.id,dl.data_template_id FROM data_local dl
             JOIN data_template dt ON dt.id=dl.data_template_id WHERE dl.host_id=? AND dt.hash=?',
            [$hostId, icct_nms_netflow_template_hash('data')],
        );
        if (count($sources) !== 1) throw new RuntimeException('Expected one existing NetFlow data source for this device.');
        $source = (int) $sources[0]['id'];
        $template = (int) $sources[0]['data_template_id'];
        $fields = array_column(db_fetch_assoc_prepared(
            'SELECT * FROM data_template_rrd WHERE data_template_id=? AND local_data_id=0',
            [$template],
        ), null, 'data_source_name');
        $fields = array_intersect_key($fields, icct_nms_netflow_metrics());
        if (count($fields) !== count(icct_nms_netflow_metrics())) {
            throw new RuntimeException('Install the expanded native NetFlow template first.');
        }
        $localRows = db_fetch_assoc_prepared('SELECT data_source_name FROM data_template_rrd WHERE local_data_id=?', [$source]);
        $localNames = array_column($localRows, 'data_source_name');
        if (count(array_unique($localNames)) !== count($localNames)) {
            throw new RuntimeException('Duplicate local NetFlow metric definitions require review.');
        }
        $missingLocal = array_diff_key($fields, array_fill_keys($localNames, true));
        $unbound = ' FROM graph_templates_item gi JOIN graph_local gl ON gl.id=gi.local_graph_id
            JOIN graph_templates_item ti ON ti.id=gi.local_graph_template_item_id
            JOIN data_template_rrd tr ON tr.id=ti.task_item_id
            WHERE gl.host_id=? AND tr.data_template_id=? AND tr.local_data_id=0 AND gi.task_item_id=0';
        $broken = db_fetch_assoc_prepared('SELECT gi.id,tr.data_source_name' . $unbound, [$hostId, $template]);
        $path = get_data_source_path($source, true);
        if (is_link($path) || !is_file($path)) throw new RuntimeException('Existing NetFlow RRD is missing or is a symbolic link.');
        $missingRrd = icct_nms_netflow_upgrade_rrd($path, read_config_option('path_rrdtool'), $fields, $apply);
        if ($apply) {
            icct_backend_category_execute('START TRANSACTION');
            try {
                foreach ($missingLocal as $field) {
                    $field['local_data_template_rrd_id'] = (int) $field['id'];
                    $field['local_data_id'] = $source;
                    $field['id'] = 0;
                    $field['hash'] = '';
                    if (!sql_save($field, 'data_template_rrd')) {
                        throw new RuntimeException('Could not add local NetFlow metric ' . $field['data_source_name']);
                    }
                }
                foreach ($broken as $item) {
                    $metricId = (int) db_fetch_cell_prepared(
                        'SELECT id FROM data_template_rrd WHERE local_data_id=? AND data_source_name=?',
                        [$source, $item['data_source_name']],
                    );
                    if (!$metricId) throw new RuntimeException('No local metric for NetFlow graph item ' . $item['id']);
                    icct_backend_category_execute('UPDATE graph_templates_item SET task_item_id=? WHERE id=? AND task_item_id=0', [$metricId, $item['id']]);
                }
                if (db_fetch_cell_prepared('SELECT COUNT(*)' . $unbound, [$hostId, $template])) {
                    throw new RuntimeException('Unbound NetFlow graph items remain.');
                }
                icct_backend_category_execute('COMMIT');
            } catch (Throwable $error) {
                icct_backend_category_execute('ROLLBACK');
                throw $error;
            }
            update_poller_cache($source, true);
            $active = db_fetch_cell_prepared(
                "SELECT COUNT(*) FROM data_template_data d JOIN host h ON h.id=?
                 WHERE d.local_data_id=? AND d.active='on' AND h.disabled=''",
                [$hostId, $source],
            );
            if ((int) $active > 0 && !db_fetch_cell_prepared(
                'SELECT COUNT(*) FROM poller_item WHERE local_data_id=? AND host_id=? AND present=1',
                [$source, $hostId],
            )) {
                throw new RuntimeException('Cacti did not rebuild the active poller cache entry. Check the Cacti log and rerun the migration.');
            }
        }
        return ['host_id' => $hostId, 'local_data_id' => $source, 'rrd_fields' => $missingRrd,
            'local_fields' => array_keys($missingLocal), 'unbound_items' => count($broken)];
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}
