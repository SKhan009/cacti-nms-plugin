<?php
/** Interactive terminal inactivity only. Stored durations are seconds. */
const ICCT_SSH_SESSION_DEFAULT = 600;

function icct_nms_ssh_session_choices(): array
{
    $choices = [];
    foreach (range(10, 50, 10) as $seconds) {
        $choices[$seconds] = $seconds . ' sec';
    }
    foreach (range(1, 20) as $minutes) {
        $choices[$minutes * 60] = $minutes . ' min';
    }
    return $choices;
}

function icct_nms_ssh_session_seconds($value): int
{
    if ((!is_int($value) && !is_string($value)) ||
        !isset(icct_nms_ssh_session_choices()[$value])) {
        throw new InvalidArgumentException('Select an SSH session timeout from 10 seconds to 20 minutes.');
    }
    return (int) $value;
}

/** Each SSH save creates a private preset. Link its timeout before publishing the assignment. */
function icct_nms_ssh_saved_timeout(int $preset): int
{
    $value = db_fetch_cell_prepared(
        'SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?',
        ['ssh_session_timeout_' . $preset]
    );
    if ($value === null || $value === false || $value === '') return ICCT_SSH_SESSION_DEFAULT;
    return icct_nms_ssh_session_seconds($value);
}
