<?php
const NMS_SSH_INPUT = '<path_php_binary> -q <path_cacti>/plugins/icct_nms/protocols/ssh/metrics.php <host_id> <metric>';

function nms_ssh_profile_selector(array $keys): ?string
{
    $selected = null;
    foreach ($keys as $key) {
        if (!str_contains($key,'__')) continue;
        if (!preg_match('/^([a-z][a-z0-9_]{0,30}?)__([a-z][a-z0-9_]{0,63})$/D',$key,$m)
            || ($selected !== null && $selected !== $m[1])) {
            throw new RuntimeException('Invalid or conflicting SSH template profiles.');
        }
        $selected = $m[1];
    }
    return $selected;
}

function nms_ssh_numeric_capture(array $match, string $format): ?float
{
    if (!isset($match[1])) return null;
    if ($format === 'duration') {
        $units = ['week'=>604800,'day'=>86400,'hour'=>3600,'minute'=>60,'second'=>1,
                  'w'=>604800,'d'=>86400,'h'=>3600,'m'=>60,'s'=>1];
        $total = 0;
        $text = strtolower(trim($match[1]));
        if ($text === '') return null;
        while ($text !== '') {
            if (!preg_match('/^([0-9]+) *(weeks?|days?|hours?|minutes?|seconds?|[wdhms])[, ]*/',$text,$part)) return null;
            $unit = strlen($part[2]) > 1 ? rtrim($part[2],'s') : $part[2];
            $total += (float)$part[1] * $units[$unit];
            $text = substr($text, strlen($part[0]));
        }
        return $total;
    }
    if (!is_numeric($match[1])) return null;
    if ($format === 'number') return (float)$match[1];
    if (!is_numeric($match[2] ?? null) || $match[1] <= 0 || $match[2] < 0 || $match[2] > $match[1]) return null;
    $ratio = $match[2] / $match[1];
    return 100 * ($format === 'free_percent' ? 1 - $ratio : $ratio);
}

/** Only local administrator-installed files may supply commands. Never interpolate poller input. */
function nms_ssh_metric_profile(int $host): ?array
{
    $dir = '/etc/icct-nms-ssh-templates';
    // The Cacti metric field can select a reviewed profile across device templates.
    // A single device must use one command set, independent of graph polling order.
    $keys = db_fetch_assoc_prepared("SELECT DISTINCT v.value FROM data_local l
        JOIN data_template_data d ON d.local_data_id=l.id AND d.active='on'
        JOIN data_input i ON i.id=d.data_input_id
        JOIN data_input_fields f ON f.data_input_id=i.id AND f.data_name='metric'
        JOIN data_input_data v ON v.data_template_data_id=d.id AND v.data_input_field_id=f.id
        WHERE l.host_id=? AND i.input_string=? AND LOCATE('__',v.value)>0", [$host,NMS_SSH_INPUT]);
    $profile = nms_ssh_profile_selector(array_column($keys,'value'));
    if ($profile !== null) {
        $hash = $profile;
        if (!file_exists("$dir/$profile.json")) $dir = __DIR__.'/cacti/profiles';
    } else {
        if (!file_exists($dir)) return null;
        $hash = db_fetch_cell_prepared('SELECT t.hash FROM host h LEFT JOIN host_template t ON t.id=h.host_template_id WHERE h.id=?', [$host]);
        if (!$hash) return null;
        if (!preg_match('/^[a-f0-9]{32}$/iD', $hash)) throw new RuntimeException('Invalid template hash.');
    }
    if (!is_readable($dir) || !is_executable($dir) || is_link($dir) || fileowner($dir) !== 0 || (fileperms($dir) & 0022)) {
        throw new RuntimeException('Unsafe SSH template directory.');
    }
    $file = "$dir/$hash.json";
    if ($profile !== null && !is_file($file)) throw new RuntimeException('Missing SSH profile.');
    if (!is_link($file) && !file_exists($file)) return null;
    if (is_link($file) || !is_file($file) || fileowner($file) !== 0 || (fileperms($file) & 0022)) {
        throw new RuntimeException('Unsafe SSH template file.');
    }
    $raw = file_get_contents($file, false, null, 0, 65537);
    if (!$raw || strlen($raw)>65536) throw new RuntimeException('Invalid SSH template size.');
    return nms_ssh_validate_profile(json_decode($raw, true, 12, JSON_THROW_ON_ERROR))
        + ['revision'=>hash('sha256', $hash.$raw)];
}

/** Validate the entire command list before opening SSH. Unique keys keep one source per reading. */
function nms_ssh_validate_profile(array $p): array
{
    $invalid = new RuntimeException('Invalid SSH metric template.');
    if (!in_array($p['mode'] ?? '', ['extend-linux','replace'], true) ||
        !is_array($p['commands'] ?? null) || !$p['commands'] || count($p['commands']) > 8) throw $invalid;
    $seen = array_fill_keys(['hostname','kernel','os'], true);
    if ($p['mode'] === 'extend-linux') {
        $seen += array_fill_keys(['cpu_percent','memory_percent','uptime_seconds'], true);
    }
    foreach ($p['commands'] as $spec) {
        $cmd = $spec['command'] ?? null;
        if (!is_string($cmd) || trim($cmd)==='' || strlen($cmd)>2048 || preg_match('/[[:cntrl:]]/', $cmd)
            || empty($spec['metrics']) || !is_array($spec['metrics'])) throw $invalid;
        foreach ($spec['metrics'] as $key=>$rule) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) || isset($seen[$key]) ||
                !in_array($rule['format'] ?? 'number',['number','duration','used_percent','free_percent'],true) ||
                !is_string($rule['pattern'] ?? null) || strlen($rule['pattern'])>512 ||
                @preg_match($rule['pattern'], '') === false) throw $invalid;
            foreach (['scale','min','max'] as $field) {
                if (array_key_exists($field,$rule) && (!is_numeric($rule[$field]) || !is_finite((float)$rule[$field]))) throw $invalid;
            }
            if (($rule['min'] ?? -INF) > ($rule['max'] ?? INF)) throw $invalid;
            $seen[$key] = true;
        }
    }
    return ['mode'=>$p['mode'], 'commands'=>$p['commands']];
}

/** Run each command once for all its metrics within one timeout budget. Missing captures stay unknown. */
function nms_ssh_template_readings($ssh, array $profile, int $timeout): array
{
    $values = [];
    $deadline = microtime(true) + $timeout;
    foreach ($profile['commands'] as $spec) {
        $left = $deadline - microtime(true);
        if ($left <= 0) break;
        $ssh->setTimeout($left);
        $text = '';
        $ssh->exec($spec['command'], static function ($chunk) use (&$text) {
            $text .= $chunk;
            if (strlen($text)>65536) throw new RuntimeException('SSH template output too large.');
        });
        if ($ssh->isTimeout()) break;
        if (!in_array($ssh->getExitStatus(), [0,false,null], true)) continue;
        // Capture group 1 is numeric. Apply the unit conversion before checking final bounds.
        foreach ($spec['metrics'] as $key=>$rule) {
            if (preg_match($rule['pattern'], $text, $match) !== 1) continue;
            $number = nms_ssh_numeric_capture($match, $rule['format'] ?? 'number');
            if ($number === null) continue;
            $value = $number * ($rule['scale'] ?? 1);
            if (is_finite($value) && $value >= ($rule['min'] ?? -INF) && $value <= ($rule['max'] ?? INF)) {
                $values[$key] = $value;
            }
        }
    }
    return $values;
}
