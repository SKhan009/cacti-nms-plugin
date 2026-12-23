<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../protocols/ssh/session_timeout.php';
function db_fetch_cell_prepared($sql, $params) {
    return ['ssh_session_timeout_12' => '10', 'ssh_session_timeout_22' => '1200'][$params[0]] ?? '';
}
function checkSessionTimeout($ok) {
    if (!$ok) throw new RuntimeException('SSH session timeout invariant failed');
}
$options = icct_nms_ssh_session_choices();
checkSessionTimeout(count($options) === 25 && $options[10] === '10 sec' && $options[1200] === '20 min');
foreach ($options as $duration => $label) {
    checkSessionTimeout(icct_nms_ssh_session_seconds((string)$duration) === $duration);
}
foreach ([0, 9, '11', '600.0', 1201, '600x', true, [], null] as $invalid) {
    try {
        icct_nms_ssh_session_seconds($invalid);
        throw new RuntimeException('Invalid session timeout accepted.');
    } catch (InvalidArgumentException $expected) {}
}
checkSessionTimeout(icct_nms_ssh_saved_timeout(12) === 10);
checkSessionTimeout(icct_nms_ssh_saved_timeout(22) === 1200);
checkSessionTimeout(icct_nms_ssh_saved_timeout(33) === 600);
echo "PASS: SSH session timeout options, validation, preset isolation and legacy default.\n";
