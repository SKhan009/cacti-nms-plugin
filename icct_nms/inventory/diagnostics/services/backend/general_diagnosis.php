<?php

/** Validate an ad hoc target without creating or changing a managed device. */
function icct_backend_general_diagnosis_context(array $input, int $collector): array
{
    $target = $input['address'] ?? '';
    if (!is_string($target) || !filter_var(trim($target), FILTER_VALIDATE_IP)) {
        throw new InvalidArgumentException('Enter a valid IPv4 or IPv6 address.');
    }
    $target = inet_ntop(inet_pton(trim($target)));
    $tools = $input['diagnostic_tools'] ?? [];
    if (!is_array($tools) || !$tools) {
        throw new InvalidArgumentException('Select at least one diagnostic method.');
    }
    foreach ($tools as $tool) {
        if (!is_string($tool) || !isset(icct_backend_diag_labels()[$tool])) {
            throw new InvalidArgumentException('Unsupported diagnostic method.');
        }
    }
    if (in_array('arp', $tools, true) && filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        throw new InvalidArgumentException('ARP supports IPv4 only. For IPv6, select another diagnostic method.');
    }
    foreach (['ping_count', 'trace_hops', 'bandwidth_seconds', 'pathchar_hops', 'pathchar_timeout'] as $field) {
        if (isset($input[$field]) && filter_var($input[$field], FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException('Diagnostic limits must be whole numbers.');
        }
    }
    // Only shared numeric parameters are accepted; target, collector and scope are server-owned.
    $profile = icct_backend_diag_profile_validate([
        'diagnostic_profile_name' => 'General Diagnosis',
        'diagnostic_tools' => $tools,
    ] + array_intersect_key($input, array_flip([
        'ping_count', 'trace_hops', 'bandwidth_seconds', 'pathchar_hops', 'pathchar_timeout',
    ])));
    return [
        'host_id' => 0,
        'hostname' => $target,
        'poller_id' => $collector,
        'scope' => 'general',
    ] + $profile;
}

function icct_backend_general_diagnosis_run(array $input, string $tool): int
{
    icct_backend_require_management(3);
    $row = icct_backend_general_diagnosis_context($input, icct_backend_inventory_collector_id());
    if (!in_array($tool, icct_backend_diag_tools($row['tools']), true)) {
        throw new InvalidArgumentException('Select the diagnostic method before running it.');
    }
    return icct_backend_diag_submit($row, $tool, json_encode($row, JSON_THROW_ON_ERROR));
}

/** Revalidate the stored request at execution time; browser input never becomes command arguments. */
function icct_backend_general_diagnosis_job_context(array $job): array
{
    $saved = json_decode((string) ($job['request_json'] ?? ''), true);
    if ((int) $job['host_id'] !== 0 || !is_array($saved) || ($saved['scope'] ?? '') !== 'general') {
        throw new RuntimeException('Invalid general diagnostic request.');
    }
    $row = icct_backend_general_diagnosis_context([
        'address' => $saved['hostname'] ?? '',
        'diagnostic_tools' => icct_backend_diag_tools($saved['tools'] ?? ''),
    ] + $saved, (int) $job['poller_id']);
    if (!in_array($job['tool'], icct_backend_diag_tools($row['tools']), true)) {
        throw new RuntimeException('Diagnostic method is not part of this request.');
    }
    return $row;
}
