<?php
require_once __DIR__ . '/polling_cadence.php';

/** The Cacti hook is the sole producer. One bounded mailbox per collector, no catch-up polling. */
function icct_nms_publish_cycle(): void
{
    global $config, $loop_start;
    $id = (int) ($config['poller_id'] ?? 0);
    if (PHP_SAPI !== 'cli' || $id < 1 || read_config_option('poller_enabled', true) !== 'on') return;
    $seconds = icct_nms_poller_seconds();
    $start = (int) ($loop_start ?? time());
    $cycle = [
        'collector' => $id, 'start' => $start, 'seconds' => $seconds,
        'expires' => time() + $seconds, 'nonce' => bin2hex(random_bytes(32)),
    ];
    icct_backend_category_execute(
        'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        ['poll_cycle_' . $id, json_encode($cycle, JSON_THROW_ON_ERROR)]
    );
}

/**
 * Inspect the latest request without claiming it. The listener and SSH gateway
 * both need to verify the same collector and expiry before work can start.
 */
function icct_nms_pending_cycle(int $collector): ?array
{
    $raw = db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['poll_cycle_' . $collector]
    );
    $job = json_decode((string) $raw, true);
    if (!is_array($job) || ($job['collector'] ?? null) !== $collector ||
        !is_int($job['start'] ?? null) || !is_int($job['seconds'] ?? null) ||
        !is_int($job['expires'] ?? null) || $job['expires'] <= time() ||
        !is_string($job['nonce'] ?? null) || strlen($job['nonce']) !== 64) return null;
    return $job;
}

/** The existing listener holds a per-collector DB lock and runs as the broker socket group. */
function icct_nms_take_cycle(int $collector): ?array
{
    static $claimed = [];
    $job = icct_nms_pending_cycle($collector);
    if (!$job || ($claimed[$collector] ?? null) === $job['nonce']) return null;
    $key = 'poll_taken_' . $collector;
    $stamp = $job['seconds'] . ':' . $job['start'];
    if (db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [$key]) === $stamp) {
        $claimed[$collector] = $job['nonce'];
        return null;
    }
    if ($job['seconds'] !== icct_nms_poller_seconds() ||
        read_config_option('poller_enabled', true) !== 'on') return null;
    icct_backend_category_execute(
        'REPLACE INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW())',
        [$key, $stamp]
    );
    $claimed[$collector] = $job['nonce'];
    return $job;
}
