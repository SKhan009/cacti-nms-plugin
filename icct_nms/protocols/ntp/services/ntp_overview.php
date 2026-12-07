<?php

require_once __DIR__ . '/ntp_history.php';
require_once __DIR__ . '/ntp_metrics.php';

function icct_nms_ntp_report_time($value): string
{
    return implode("\n", array_reverse(explode(' / ', icct_nms_protocol_time($value))));
}

/** Format one recorded observation for both the overview and History. */
function icct_nms_ntp_overview_values(array $current, array $device): array
{
    $sample = $current['sample'] ?? [];
    $attempt = $current['attempted_epoch'] ?? null;
    $direct = ($sample['collection_method'] ?? icct_nms_ntp_effective_method($device)) === 'udp';
    $deviceTime = $direct ? ($sample['server_sent_epoch'] ?? null) : ($sample['target_clock_epoch'] ?? null);
    $reference = $sample['reference_epoch'] ?? null;
    $clock = static function ($epoch): string {
        if (!is_numeric($epoch) || !is_finite((float) $epoch) || $epoch <= 0) {
            return 'Not reported';
        }
        $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $epoch));
        if (!$date) {
            return 'Not reported';
        }
        return $date->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('h:i:s.v A T · d M Y') .
            "\n" . $date->setTimezone(new DateTimeZone('UTC'))->format('h:i:s.v A T · d M Y');
    };
    $metrics = icct_nms_ntp_metric_values($current);
    $offset = $metrics['offset_ms'];
    $pollExponent = $sample['poll_exponent'] ?? null;
    $pollSeconds = is_numeric($pollExponent) ? 2 ** (int) $pollExponent : ($sample['update_interval_s'] ?? null);
    $endpoint = $direct ? (($sample['server_address'] ?? '') ?: ($device['server_address'] ?? '') ?: ($device['hostname'] ?? ''))
        : ($sample['source_address'] ?? '');
    return [
        'polled' => icct_nms_ntp_report_time($attempt),
        'device_time' => $clock($deviceTime),
        'source_time' => $clock($sample['source_clock_epoch'] ?? null),
        'reference' => $clock($reference),
        'reference_age' => isset($reference, $deviceTime) && $reference <= $deviceTime
            ? round($deviceTime - $reference) . ' seconds before the reported device time'
            : '',
        'offset' => is_numeric($offset) ? sprintf('%+.3F ms', $offset) : 'Unavailable',
        'jitter' => is_numeric($metrics['jitter_ms']) ? sprintf('%.3F ms', $metrics['jitter_ms']) : 'Not reported',
        'delay' => is_numeric($metrics['peer_delay_ms']) ? sprintf('%.3F ms', $metrics['peer_delay_ms']) : 'Unavailable',
        'stratum' => isset($metrics['stratum']) ? (string) $metrics['stratum'] : 'Unavailable',
        'poll' => is_numeric($pollSeconds) ? $pollSeconds . ((float) $pollSeconds === 1.0 ? ' second' : ' seconds') : 'Not reported',
        'endpoint' => $endpoint ?: 'Not reported',
        'port' => $direct && $endpoint !== '' ? 'UDP ' . (int) ($sample['server_port'] ?? $device['server_port'] ?? 123) : '',
        'endpoint_status' => $sample ? ($direct ? 'Responded' : ($endpoint !== '' ? 'Selected' : 'Not reported')) : $current['status'],
    ];
}

function icct_nms_ntp_reachability(int $id, array $device): string
{
    $filter = [
        'where' => "host_id=? AND CASE WHEN JSON_VALID(context_json) THEN " .
            "JSON_UNQUOTE(JSON_EXTRACT(context_json, '$.assignment_revision'))=? AND " .
            "JSON_UNQUOTE(JSON_EXTRACT(context_json, '$.poller_id'))=? ELSE 0 END",
        'args' => [$id, (int) $device['revision'], (int) $device['poller_id']],
    ];
    $attempts = icct_nms_ntp_history_rows($filter, 8);
    if (!$attempts) {
        return 'No recorded polls for this configuration';
    }
    $responses = count(array_filter($attempts, static fn ($row) => $row['sample'] !== null));
    return round(100 * $responses / count($attempts)) . '% · ' . $responses . ' of ' . count($attempts) . ' recent polls returned a reading';
}

function icct_nms_ntp_overview(int $id, array $current, array $device): array
{
    $last = $current['status'] === 'Stale' ? ($current['last_observation'] ?? null) : null;
    $values = icct_nms_ntp_overview_values($last ?? $current, $device);
    $values['reading_notice'] = $last ? 'Showing the last recorded reading. Waiting for a fresh Cacti poll.' : '';
    if ($last) {
        $values['endpoint_status'] = 'Stale · last poll replied';
    }
    $values['reachability'] = icct_nms_ntp_reachability($id, $device);
    return $values;
}
