<?php
/** Only local administrator-installed files may supply commands. Never interpolate poller input. */
function nms_ssh_metric_profile(int $host): ?array
{
    $dir = '/etc/icct-nms-ssh-templates';
    if (!file_exists($dir)) return null;
    if (!is_readable($dir) || !is_executable($dir) || is_link($dir) || fileowner($dir) !== 0 || (fileperms($dir) & 0022)) {
        throw new RuntimeException('Unsafe SSH template directory.');
    }
    $hash = db_fetch_cell_prepared('SELECT t.hash FROM host h LEFT JOIN host_template t ON t.id=h.host_template_id WHERE h.id=?', [$host]);
    if (!$hash) return null;
    if (!preg_match('/^[a-f0-9]{32}$/iD', $hash)) throw new RuntimeException('Invalid template hash.');
    $file = "$dir/$hash.json";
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
            if (preg_match($rule['pattern'], $text, $match) !== 1 || !is_numeric($match[1] ?? null)) continue;
            $value = (float)$match[1] * ($rule['scale'] ?? 1);
            if (is_finite($value) && $value >= ($rule['min'] ?? -INF) && $value <= ($rule['max'] ?? INF)) {
                $values[$key] = $value;
            }
        }
    }
    return $values;
}
