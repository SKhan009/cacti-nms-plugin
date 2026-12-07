<?php

/** One numeric contract shared by Cacti, the database and the NTP UI. RRD names <=19 bytes. */
function icct_nms_ntp_metrics(): array
{
    return [
        'offset_ms' => ['Clock offset', 'ms', 'offset'],
        'absolute_offset_ms' => ['Absolute clock offset', 'ms', 'offset'],
        'rms_offset_ms' => ['RMS offset', 'ms', 'quality'],
        'jitter_ms' => ['Source jitter', 'ms', 'quality'],
        'peer_delay_ms' => ['Peer round-trip delay', 'ms', 'delay'],
        'root_delay_ms' => ['Root delay', 'ms', 'delay'],
        'root_dispersion_ms' => ['Root dispersion', 'ms', 'delay'],
        'system_offset_ms' => ['System time offset', 'ms', 'offset'],
        'frequency_ppm' => ['Frequency correction', 'ppm', 'frequency'],
        'residual_freq_ppm' => ['Residual frequency', 'ppm', 'frequency'],
        'skew_ppm' => ['Frequency skew', 'ppm', 'frequency'],
        'update_interval_s' => ['Update interval', 's', 'health'],
        'stratum' => ['Stratum', '', 'sync'],
        'synchronized' => ['Synchronized', '0/1', 'sync'],
        'collection_ok' => ['Collection available', '0/1', 'health'],
        'age_seconds' => ['Collection age', 's', 'health'],
        'duration_ms' => ['Collection duration', 'ms', 'health'],
    ];
}

function icct_nms_ntp_graph_groups(): array
{
    return ['offset' => 'Clock Offset', 'quality' => 'Clock Quality', 'delay' => 'Network Delay',
        'frequency' => 'Frequency', 'sync' => 'Synchronization', 'health' => 'Collection Health'];
}

function icct_nms_ntp_supported_metrics(string $method): array
{
    $metrics = icct_nms_ntp_metrics();
    if ($method === 'udp') {
        foreach (['rms_offset_ms', 'jitter_ms', 'system_offset_ms', 'frequency_ppm', 'residual_freq_ppm', 'skew_ppm', 'update_interval_s'] as $key) unset($metrics[$key]);
    }
    return $metrics;
}

/** Additional reported fields are retained in SQL and available to FCAPS. The
 * established 17-field RRD contract stays stable so existing graph history survives. */
function icct_nms_ntp_reading_parameters(string $method = ''): array
{
    $parameters = icct_nms_ntp_supported_metrics($method);
    $common = [
        'reference_age_s' => ['Reference age', 's', 'health'],
        'ntp_version' => ['Peer NTP version', '', 'peer'],
        'leap_indicator' => ['Leap indicator (3 = unsynchronized)', '', 'peer'],
        'poll_exponent' => ['Peer poll interval exponent', 'log2(s)', 'peer'],
        'precision_exponent' => ['Peer clock precision exponent', 'log2(s)', 'peer'],
        'response_time_ms' => ['Server response time', 'ms', 'peer'],
    ];
    $parameters += $common;
    if ($method !== 'udp') $parameters += [
        'jitter_samples' => ['Source statistics samples', 'samples', 'quality'],
        'jitter_runs' => ['Source statistics runs', 'runs', 'quality'],
        'jitter_span_seconds' => ['Source statistics span', 's', 'quality'],
        'source_frequency_ppm' => ['Source relative frequency', 'ppm', 'frequency'],
        'source_skew_ppm' => ['Source frequency uncertainty', 'ppm', 'frequency'],
        'source_offset_ms' => ['Source estimated offset', 'ms', 'offset'],
        'peer_stratum' => ['Upstream peer stratum', '', 'peer'],
        'peer_root_delay_ms' => ['Upstream peer root delay', 'ms', 'peer'],
        'peer_root_disp_ms' => ['Upstream peer root dispersion', 'ms', 'peer'],
        'peer_offset_ms' => ['Last peer measurement offset', 'ms', 'peer'],
        'peer_dispersion_ms' => ['Peer dispersion', 'ms', 'peer'],
        'jitter_asymmetry' => ['Network jitter asymmetry', '', 'peer'],
        'ntp_tests_passed' => ['All NTP tests passed (1=yes)', '0/1', 'peer'],
        'authenticated' => ['Peer authenticated (1=yes)', '0/1', 'peer'],
        'interleaved' => ['Interleaved response (1=yes)', '0/1', 'peer'],
        'total_tx' => ['Packets transmitted', 'packets', 'packets'],
        'total_rx' => ['Packets received', 'packets', 'packets'],
        'total_valid_rx' => ['Valid packets received', 'packets', 'packets'],
        'total_good_rx' => ['Accepted packets received', 'packets', 'packets'],
        'total_kernel_tx' => ['Kernel transmit timestamps', 'packets', 'packets'],
        'total_kernel_rx' => ['Kernel receive timestamps', 'packets', 'packets'],
        'total_hw_tx' => ['Hardware transmit timestamps', 'packets', 'packets'],
        'total_hw_rx' => ['Hardware receive timestamps', 'packets', 'packets'],
    ];
    return $parameters;
}

function icct_nms_ntp_reading_values(array $current): array
{
    $values = array_fill_keys(array_keys(icct_nms_ntp_reading_parameters()), null);
    $metrics = icct_nms_ntp_metric_values($current);
    $values = array_replace($values, $metrics);
    if (($current['sample'] ?? null) !== null && !in_array($current['status'], ['Disabled', 'Not configured', 'Not collected', 'Settings changed', 'Stale', 'Unavailable'], true)) {
        foreach ($values as $key => $unused) {
            if (!array_key_exists($key, $metrics) && array_key_exists($key, $current['sample'])) $values[$key] = $current['sample'][$key];
        }
        $reference = $current['sample']['reference_epoch'] ?? null;
        $values['reference_age_s'] = is_numeric($reference) && $reference > 0 && $reference <= time() ? time() - $reference : null;
    }
    return $values;
}

/** Never turn a missing, stale or unsupported measurement into a healthy zero. */
function icct_nms_ntp_metric_values(array $current): array
{
    $values = array_fill_keys(array_keys(icct_nms_ntp_metrics()), null);
    $sample = $current['sample'] ?? null;
    $attempt = $current['attempted_epoch'] ?? null;
    if (in_array($current['status'], ['Disabled', 'Not configured', 'Not collected', 'Settings changed'], true)) {
        return $values;
    }
    if ($attempt !== null) {
        // A fresh reading carries the age at collection, as emitted to Cacti.
        // Stale status can still show how long the poller has been missing.
        $observed = $current['status'] === 'Stale' ? time() : (int) ($sample['observed_epoch'] ?? $attempt);
        if ($observed >= $attempt) $values['age_seconds'] = $observed - $attempt;
    }
    $values['collection_ok'] = $sample === null ? 0 : 1;
    if ($sample !== null) {
        foreach ($values as $key => $unused) {
            if (array_key_exists($key, $sample)) $values[$key] = $sample[$key];
        }
        $values['synchronized'] = !empty($sample['synchronized']) ? 1 : 0;
        $values['absolute_offset_ms'] = isset($sample['offset_ms']) ? abs($sample['offset_ms']) : null;
    }
    return $values;
}

function icct_nms_ntp_output(array $values): string
{
    $out = [];
    foreach (icct_nms_ntp_metrics() as $name => $definition) {
        $value = $values[$name] ?? null;
        $out[] = $name . ':' . (is_numeric($value) && is_finite((float) $value)
            ? sprintf('%.9F', (float) $value) : 'U');
    }
    return implode(' ', $out);
}
