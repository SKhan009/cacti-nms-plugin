<?php

/** Parse measured seconds without accepting NaN, negative durations or overflow as clock data. */
function icct_nms_ntp_milliseconds($value)
{
    if (
        !is_string($value) ||
        !is_numeric($value) ||
        !is_finite((float) $value) ||
        (float) $value < 0 ||
        !is_finite((float) $value * 1000)
    ) {
        throw new RuntimeException('Invalid measured NTP duration.');
    }
    return (float) $value * 1000;
}

/** Chrony reports residual offset standard deviation per source, distinct from tracking RMS offset. */
function icct_nms_ntp_jitter($output, $source)
{
    $found = null;
    foreach (explode("\n", trim($output)) as $line) {
        $fields = str_getcsv(trim($line), ',', '"', '');
        if (count($fields) !== 8) {
            throw new RuntimeException('Unsupported chrony source statistics response.');
        }
        // Unselected reference clocks can be named IDs (e.g. PPS0), not network addresses.
        if (
            !filter_var($fields[0], FILTER_VALIDATE_IP) ||
            inet_pton($fields[0]) !== inet_pton($source)
        ) {
            continue;
        }
        if (
            $found !== null ||
            !preg_match('/^[0-9]+$/D', $fields[1]) ||
            (int) $fields[1] < 3 ||
            !preg_match('/^[0-9]+$/D', $fields[3]) ||
            (int) $fields[3] < 1
        ) {
            throw new RuntimeException(
                'Selected NTP source has insufficient or ambiguous jitter statistics.',
            );
        }
        $found = [
            'jitter_ms' => icct_nms_ntp_milliseconds($fields[7]),
            'jitter_samples' => (int) $fields[1],
            'jitter_span_seconds' => (int) $fields[3],
        ];
        if (!preg_match('/^[0-9]+$/D', $fields[2])) throw new RuntimeException('Invalid source statistics runs.');
        $found['jitter_runs'] = (int) $fields[2];
        foreach ([4 => 'source_frequency_ppm', 5 => 'source_skew_ppm', 6 => 'source_offset_ms'] as $index => $key) {
            $found[$key] = icct_nms_ntp_detail_number($fields[$index], $key === 'source_offset_ms' ? 1000 : 1);
        }
    }
    if ($found === null) {
        throw new RuntimeException('Selected NTP source is missing from chrony source statistics.');
    }
    return $found;
}

/** Parse named peer fields so appended chrony diagnostics cannot shift the measured delay column. */
function icct_nms_ntp_peer_details($output, $source)
{
    $selected = null;
    $current = null;
    foreach (explode("\n", trim($output)) as $line) {
        if (
            preg_match(
                '/^Remote address\s*:\s*(\S+)\s+\([A-Fa-f0-9]{8}\)\s*$/D',
                trim($line),
                $match,
            )
        ) {
            if (!filter_var($match[1], FILTER_VALIDATE_IP)) {
                throw new RuntimeException('Invalid chrony peer address.');
            }
            $current = inet_pton($match[1]) === inet_pton($source);
            if ($current) {
                if ($selected !== null) {
                    throw new RuntimeException('Ambiguous selected NTP peer.');
                }
                $selected = [];
            }
        } elseif (
            $current &&
            preg_match(
                '/^([^:]+?)\s*:\s*(.*?)\s*$/D',
                trim($line),
                $match,
            )
        ) {
            $match[1] = trim($match[1]);
            if (isset($selected[$match[1]])) {
                throw new RuntimeException('Duplicated chrony peer measurement.');
            }
            $selected[$match[1]] = $match[2];
        }
    }
    foreach (['Total valid RX', 'Total good RX'] as $counter) {
        if (
            $selected === null ||
            !isset($selected[$counter]) ||
            !preg_match('/^[0-9]+$/D', $selected[$counter]) ||
            (int) $selected[$counter] < 1
        ) {
            throw new RuntimeException('Selected NTP peer has no valid measured response.');
        }
    }
    if (
        !isset($selected['Peer delay']) ||
        !preg_match('/^(\S+) seconds$/D', $selected['Peer delay'], $match)
    ) {
        throw new RuntimeException('Selected NTP peer delay is unavailable.');
    }
    $out = ['peer_delay_ms' => icct_nms_ntp_milliseconds($match[1]), 'peer_details' => $selected];
    foreach (['Root delay' => 'peer_root_delay_ms', 'Root dispersion' => 'peer_root_disp_ms', 'Offset' => 'peer_offset_ms', 'Peer dispersion' => 'peer_dispersion_ms', 'Response time' => 'response_time_ms'] as $label => $key) {
        if (!isset($selected[$label])) continue;
        if (!preg_match('/^(\S+) seconds$/D', $selected[$label], $m)) throw new RuntimeException('Invalid peer duration: ' . $label);
        $out[$key] = icct_nms_ntp_detail_number($m[1], 1000);
        if (!in_array($key, ['peer_root_delay_ms', 'peer_offset_ms'], true) && $out[$key] < 0) throw new RuntimeException('Negative peer duration: ' . $label);
    }
    foreach (['Total TX'=>'total_tx', 'Total RX'=>'total_rx', 'Total valid RX'=>'total_valid_rx', 'Total good RX'=>'total_good_rx', 'Total kernel TX'=>'total_kernel_tx', 'Total kernel RX'=>'total_kernel_rx', 'Total HW TX'=>'total_hw_tx', 'Total HW RX'=>'total_hw_rx', 'Version'=>'ntp_version', 'Stratum'=>'peer_stratum', 'Remote port'=>'peer_remote_port'] as $label => $key) {
        if (!isset($selected[$label])) continue;
        if (!preg_match('/^[0-9]+$/D', $selected[$label])) throw new RuntimeException('Invalid peer counter: ' . $label);
        $out[$key] = icct_nms_ntp_detail_number($selected[$label]);
    }
    foreach (['Poll interval'=>'poll_exponent', 'Precision'=>'precision_exponent'] as $label => $key) {
        if (!isset($selected[$label])) continue;
        if (!preg_match('/^(-?[0-9]+)(?: \(.*\))?$/D', $selected[$label], $m)) throw new RuntimeException('Invalid peer exponent: ' . $label);
        $out[$key] = (int) $m[1];
    }
    if (isset($selected['Jitter asymmetry'])) {
        $out['jitter_asymmetry'] = icct_nms_ntp_detail_number($selected['Jitter asymmetry']);
        if (abs($out['jitter_asymmetry']) > 0.5) throw new RuntimeException('Invalid jitter asymmetry.');
    }
    foreach (['Authenticated'=>'authenticated','Interleaved'=>'interleaved'] as $label => $key) {
        if (!isset($selected[$label])) continue;
        if (!in_array($selected[$label], ['Yes','No'], true)) throw new RuntimeException('Invalid peer flag: ' . $label);
        $out[$key] = $selected[$label] === 'Yes' ? 1 : 0;
    }
    if (isset($selected['NTP tests'])) {
        if (!preg_match('/^[01]+(?: [01]+)*$/D', $selected['NTP tests'])) throw new RuntimeException('Invalid NTP tests.');
        $out['ntp_tests_passed'] = str_contains($selected['NTP tests'], '0') ? 0 : 1;
        $out['ntp_tests'] = $selected['NTP tests'];
    }
    foreach (['Local address'=>'peer_local_address', 'Mode'=>'peer_mode', 'Reference ID'=>'peer_reference_id', 'Reference time'=>'peer_reference_time', 'TX timestamping'=>'tx_timestamping', 'RX timestamping'=>'rx_timestamping'] as $label => $key) {
        if (isset($selected[$label])) $out[$key] = $selected[$label];
    }
    return $out;
}

function icct_nms_ntp_detail_number(string $value, int $scale = 1): float
{
    if (!is_numeric($value) || !is_finite((float) $value * $scale)) throw new RuntimeException('Invalid numeric NTP peer measurement.');
    return (float) $value * $scale;
}

function icct_nms_ntp_peer_delay($output, $source)
{
    return icct_nms_ntp_peer_details($output, $source)['peer_delay_ms'];
}

/** Bracket the detail reads with tracking so measurements from different selected sources never mix. */
function icct_nms_ntp_observe($read)
{
    $sample = icct_nms_ntp_parse($read('tracking'));
    if (!$sample['synchronized']) {
        return $sample;
    }
    $source = $sample['source_address'];
    if ($source === null) {
        throw new RuntimeException('A selected NTP peer address is required for jitter and delay.');
    }
    $details = icct_nms_ntp_jitter($read('jitter'), $source);
    $details += icct_nms_ntp_peer_details($read('delay'), $source);
    $after = icct_nms_ntp_parse($read('tracking'));
    if (
        !$after['synchronized'] ||
        $after['source_id'] !== $sample['source_id'] ||
        $after['source_address'] !== $source ||
        $after['reference_epoch'] !== $sample['reference_epoch']
    ) {
        throw new RuntimeException(
            'NTP source or reference measurement changed during collection.',
        );
    }
    return array_replace($sample, $details);
}
