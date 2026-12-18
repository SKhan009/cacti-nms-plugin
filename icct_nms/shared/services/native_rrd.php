<?php

require_once __DIR__ . '/polling_cadence.php';

/** Keep existing native archives; freshness follows their actual collection cadence. */
function icct_nms_rrd_cadence(int $id, int $base): int
{
    $step = (int) db_fetch_cell_prepared('SELECT rrd_step FROM data_template_data WHERE local_data_id=? LIMIT 1', [$id]);
    return icct_nms_effective_poll_interval($base, $step);
}


/** Exact-request memoization only: a new request must see Boost/rrdcached updates. */
function icct_nms_rrd_fetch($id, $start, $end, $resolution, $showUnknown = true, $rra = null, $cf = 'AVERAGE')
{
    global $config;
    $key = hash('sha256', serialize([$config['poller_id'] ?? 0, $_SESSION['sess_user_id'] ?? 0,
        $id, $start, $end, $resolution, $showUnknown, $rra, $cf]));
    $cache = &$GLOBALS['icct_nms_rrd_fetches'];
    if (!is_array($cache)) $cache = [];
    if (!array_key_exists($key, $cache)) {
        if (count($cache) >= 128) $cache = [];
        $cache[$key] = rrdtool_function_fetch($id, $start, $end, $resolution, $showUnknown, $rra, $cf);
    }
    return $cache[$key];
}


/** Select the newest completed native archive bucket; an unknown is not a
 * license to reuse a previous value. Keep cadence separate from resolution. */
function icct_nms_rrd_latest_bucket(array $fetch, string $name, int $now, int $interval, ?int $through = null): array
{
    $column = array_search($name, $fetch['data_source_names'] ?? [], true);
    $points = $column === false ? [] : ($fetch['values'][$column] ?? []);
    krsort($points, SORT_NUMERIC);
    foreach ($points as $timestamp => $point) {
        $timestamp = (int)$timestamp;
        if ($timestamp > min($now, $through ?? $now)) continue;
        if ($now - $timestamp > 2 * $interval) return ['value'=>null, 'sample_time'=>$timestamp, 'status'=>'Stale'];
        if (!is_numeric($point) || !is_finite((float)$point)) return ['value'=>null, 'sample_time'=>$timestamp, 'status'=>'No data'];
        return ['value'=>(float)$point, 'sample_time'=>$timestamp, 'status'=>'Fresh'];
    }
    return ['value'=>null, 'sample_time'=>0, 'status'=>'No data'];
}

/** A GAUGE is the actual collected value, not an average of completed RRA
 * buckets. RRDtool's last_ds and last_update are native input metadata.
 * Counters/derivatives must instead be read as rates from their archive. */
function icct_nms_rrd_input_sample(array $info, string $name, int $now, int $interval): array
{
    $sample = ['value'=>null, 'sample_time'=>0, 'status'=>'No data', 'reason'=>'Cacti RRD data source is unavailable.'];
    $ds = $info['ds'][$name] ?? null;
    $at = (int)($info['last_update'] ?? 0);
    if (!is_array($ds) || $at <= 0 || $at > $now) return $sample;
    $sample['sample_time'] = $at;
    if ($now - $at > 2 * $interval) {
        return array_replace($sample, ['status'=>'Stale', 'reason'=>'Last Cacti update is older than the data source polling interval allows.']);
    }
    $type = strtoupper((string)($ds['type'] ?? ''));
    if (!in_array($type, ['GAUGE','COUNTER','DERIVE','ABSOLUTE','DCOUNTER','DDERIVE','COMPUTE'], true)) return $sample;
    $raw = $ds['last_ds'] ?? null;
    if ($type !== 'COMPUTE' && (!is_numeric($raw) || !is_finite((float)$raw))) {
        return array_replace($sample, ['reason'=>'The latest Cacti update contains an unknown value. Check the poller and the exact data source.']);
    }
    if ($type !== 'GAUGE') {
        // The caller will read the native rate/derived archive, never the raw counter.
        return array_replace($sample, ['status'=>'Archive', 'reason'=>'No completed native archive sample.']);
    }
    $value = (float)$raw;
    foreach (['min','max'] as $bound) {
        $limit = $ds[$bound] ?? null;
        if (is_numeric($limit) && is_finite((float)$limit) &&
            ($bound === 'min' ? $value < (float)$limit : $value > (float)$limit)) {
            return array_replace($sample, ['reason'=>'Collected value is outside the native RRD data source limits.']);
        }
    }
    return ['value'=>$value, 'sample_time'=>$at, 'status'=>'Fresh', 'reason'=>''];
}

/** Read a single authoritative native source per DS type. Flush Cacti Boost
 * first, use the exact DS name and actual update timestamp, and never replace
 * a missing/unknown reading with an older value or another sensor. */
function icct_nms_rrd_current_sample(int $id, string $name, int $now, int $interval, array &$cache): array
{
    global $config;
    try {
        if (!array_key_exists($id, $cache)) {
            $cache[$id] = ['info'=>[]];
            require_once $config['base_path'] . '/lib/rrd.php';
            require_once $config['library_path'] . '/boost.php';
            // Cacti Boost can emit RRDtool acknowledgements during a flush.
            ob_start();
            try {
                boost_fetch_cache_check($id, false);
                $info = rrdtool_function_info($id);
            } finally {
                ob_end_clean();
            }
            $cache[$id]['info'] = is_array($info) ? $info : [];
        }
        $info = $cache[$id]['info'];
        $sample = icct_nms_rrd_input_sample($info, $name, $now, $interval);
        if ($sample['status'] !== 'Archive') return $sample;
        $step = (int)($info['step'] ?? 0);
        $pdp = [];
        foreach ($info['rra'] ?? [] as $archive) {
            if (($archive['cf'] ?? '') === 'AVERAGE' && (int)($archive['pdp_per_row'] ?? 0) > 0) {
                $pdp[] = (int)$archive['pdp_per_row'];
            }
        }
        if ($step < 1 || !$pdp) return array_replace($sample, ['status'=>'No data']);
        $step *= min($pdp);
        // RRDtool can emit unknown buckets beyond its last real update. Do not
        // treat those zero-data placeholders as if a poll had happened there.
        $end = intdiv($sample['sample_time'], $step) * $step;
        if (!array_key_exists('archive', $cache[$id])) {
            ob_start();
            try {
                $archive = icct_nms_rrd_fetch($id, $end - 4 * $step, $end, $step, true, null, 'AVERAGE');
                $cache[$id]['archive'] = is_array($archive) ? $archive : [];
            } finally {
                ob_end_clean();
            }
        }
        $bucket = icct_nms_rrd_latest_bucket($cache[$id]['archive'], $name, $now, $interval, $end);
        if ($bucket['sample_time'] !== $end) {
            // An archive that did not return the expected bucket cannot be
            // treated as a current reading, even if it contains older values.
            return ['value'=>null, 'sample_time'=>0, 'status'=>'No data', 'reason'=>'Latest native archive bucket is unavailable.'];
        }
        return $bucket + ['reason'=>$bucket['status'] === 'Fresh' ? '' : 'No fresh completed Cacti archive sample for this data source.'];
    } catch (Throwable $error) {
        return ['value'=>null, 'sample_time'=>0, 'status'=>'No data', 'reason'=>'Unable to read the native Cacti RRD; check Data Source Debug.'];
    }
}
