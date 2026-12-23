<?php
require_once __DIR__.'/metric_profile.php';

/** Use the site's configured binary without a shell. A failed command aborts the swap. */
function nms_ssh_rrd(array $args): string
{
    $bin = read_config_option('path_rrdtool');
    if (!$bin || !is_executable($bin)) throw new RuntimeException('RRDtool unavailable.');
    $p = proc_open(array_merge([$bin],$args),[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['redirect',1]],$pipes);
    if (!is_resource($p)) throw new RuntimeException('Cannot start RRDtool.');
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($p) !== 0) throw new RuntimeException('SSH RRD migration failed: '.substr($text,0,200));
    return $text;
}

function nms_ssh_rrd_info(string $file): array
{
    $info = [];
    foreach (explode("\n", nms_ssh_rrd(['info',$file])) as $line) {
        $pair = explode(' = ', $line, 2);
        if (count($pair) === 2) $info[$pair[0]] = trim($pair[1], '" ');
    }
    return $info;
}

function nms_ssh_target_profile(int $step): array
{
    global $consolidation_functions;
    $profile = db_fetch_row_prepared('SELECT id,step,heartbeat,x_files_factor FROM data_source_profiles
        WHERE step=? ORDER BY `default` DESC,id LIMIT 1', [$step]);
    if (!$profile) throw new RuntimeException("Create a Cacti data source profile for $step seconds.");
    $rows = db_fetch_assoc_prepared('SELECT r.steps,r.rows,c.consolidation_function_id
        FROM data_source_profiles_rra r JOIN data_source_profiles_cf c ON c.data_source_profile_id=r.data_source_profile_id
        WHERE r.data_source_profile_id=? ORDER BY c.consolidation_function_id,r.steps',[$profile['id']]);
    if (!$rows) throw new RuntimeException('Missing Cacti archive definitions.');
    foreach ($rows as $r) {
        $cf = $consolidation_functions[$r['consolidation_function_id']];
        $profile['archives'][$cf.':'.(int)$r['steps']] = (int)$r['rows'];
    }
    return $profile;
}

/**
 * Pre-fill a sibling file before changing the live path. Keep the original bytes
 * for rollback, including fine samples a coarser target cannot represent.
 */
function nms_ssh_stage_rrd(string $file, array $profile): ?array
{
    if (is_link($file) || !is_file($file)) throw new RuntimeException('Invalid SSH RRD path.');
    $step = (int)$profile['step'];
    $info = nms_ssh_rrd_info($file);
    if ((int)$info['step'] === $step) return null;
    $last = (int)$info['last_update'];
    $backup = $file.'.before-'.$step.'-'.bin2hex(random_bytes(6)).'.rrd';
    $tmp = $backup.'.new';
    $args = ['create',$tmp,'--no-overwrite','--source',$file,'--step',(string)$step,'--start',(string)$last];
    $ds = [];
    foreach ($info as $field=>$type) {
        if (!preg_match('/^ds\[([A-Za-z0-9_]+)\]\.type$/D',$field,$m)) continue;
        if (!in_array($type,['GAUGE','COUNTER','DERIVE','ABSOLUTE'],true)) throw new RuntimeException('Unsupported SSH data source type.');
        $key = $m[1];
        $ds[] = $key;
        $min = $info["ds[$key].min"];
        $max = $info["ds[$key].max"];
        $args[] = implode(':',['DS',$key,$type,(int)$profile['heartbeat'],is_numeric($min)?$min:'U',is_numeric($max)?$max:'U']);
    }
    if (!$ds || !$last) throw new RuntimeException('Incomplete SSH RRD metadata.');
    $archives = $profile['archives'];
    // Retain at least the original time span for each consolidation function.
    for ($i=0;isset($info["rra[$i].cf"]);$i++) {
        $period = (int)$info['step'] * (int)$info["rra[$i].pdp_per_row"];
        $multiple = max(1,(int)ceil($period/$step));
        $key = $info["rra[$i].cf"].':'.$multiple;
        $archives[$key] = max($archives[$key] ?? 0,(int)ceil($period*$info["rra[$i].rows"]/($multiple*$step)));
    }
    foreach ($archives as $key=>$rows) {
        [$cf,$multiple] = explode(':',$key);
        $args[] = implode(':',['RRA',$cf,$profile['x_files_factor'],$multiple,$rows]);
    }
    try {
        nms_ssh_rrd($args);
        $new = nms_ssh_rrd_info($tmp);
        if ((int)$new['step'] !== $step || (int)$new['last_update'] !== $last) throw new RuntimeException('SSH RRD verification failed.');
        foreach ($ds as $name) {
            if (($new["ds[$name].type"] ?? '') !== $info["ds[$name].type"]) throw new RuntimeException('SSH RRD source changed.');
        }
        if (!chmod($tmp,fileperms($file)&0777) || !link($file,$backup)) throw new RuntimeException('Cannot retain SSH RRD backup.');
        if ((int)nms_ssh_rrd(['last',$file]) !== $last || !rename($tmp,$file)) {
            unlink($backup);
            throw new RuntimeException('SSH RRD changed during migration.');
        }
        return [$file,$backup];
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

/** Update this input's local sources only. Other device types may share the Cacti profile. */
function nms_ssh_sync_cadence(int $collector): void
{
    global $config;
    $step = icct_nms_poller_seconds();
    $sources = db_fetch_assoc_prepared("SELECT DISTINCT d.local_data_id FROM data_template_data d
        JOIN data_local l ON l.id=d.local_data_id JOIN host h ON h.id=l.host_id
        JOIN data_input i ON i.id=d.data_input_id
        LEFT JOIN data_source_profiles p ON p.id=d.data_source_profile_id
        LEFT JOIN poller_item pi ON pi.local_data_id=l.id
        WHERE i.input_string=? AND h.poller_id=? AND h.deleted='' AND d.active='on'
        AND (d.rrd_step<>? OR p.step<>? OR p.id IS NULL OR pi.rrd_step<>?)", [NMS_SSH_INPUT,$collector,$step,$step,$step]);
    if (!$sources) return;
    $profile = nms_ssh_target_profile($step);
    foreach ($sources as $source) {
        $id = (int)$source['local_data_id'];
        $lock = 'nms_ssh_step_'.$id;
        if ((int)db_fetch_cell_prepared('SELECT GET_LOCK(?,0)',[$lock]) !== 1) continue;
        $swap = null;
        try {
            $path = get_data_source_path($id,true);
            $base = realpath($config['rra_path']);
            if (!$base || !str_starts_with((string)realpath(dirname($path)).'/', $base.'/') ||
                !str_ends_with($path,'.rrd') || is_link($path)) throw new RuntimeException('Check Cacti RRA storage path.');
            if (is_file($path)) $swap = nms_ssh_stage_rrd($path,$profile);
            icct_backend_category_execute('START TRANSACTION',[]);
            icct_backend_category_execute('UPDATE data_template_data SET data_source_profile_id=?,rrd_step=? WHERE local_data_id=?',[$profile['id'],$step,$id]);
            icct_backend_category_execute('UPDATE data_template_rrd SET rrd_heartbeat=? WHERE local_data_id=?',[$profile['heartbeat'],$id]);
            icct_backend_category_execute('UPDATE poller_item SET rrd_step=?,rrd_next_step=0 WHERE local_data_id=?',[$step,$id]);
            icct_backend_category_execute('COMMIT',[]);
            if ($swap) cacti_log("SSH source $id migrated to $step seconds. Original retained at ".$swap[1],false,'ICCT NMS');
        } catch (Throwable $error) {
            db_execute('ROLLBACK');
            if ($swap && !rename($swap[1],$swap[0])) throw new RuntimeException('Restore SSH RRD from '.$swap[1]);
            cacti_log("SSH source $id unchanged: ".$error->getMessage(),false,'ICCT NMS');
        } finally {
            db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
