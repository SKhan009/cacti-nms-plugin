<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../protocols/syslog/services/local_sshd.php';
$event = ['program'=>'sshd','source_ip'=>'127.0.0.1','transport'=>'tcp'];
foreach ([['program'=>'cron'], ['source_ip'=>'192.0.2.1'], ['transport'=>'udp']] as $change) {
    $input = $change + $event;
    if (icct_nms_local_sshd_binding($input) !== $input['source_ip']) throw new Exception('Unexpected alias');
}
if (isset($argv[1]) && icct_nms_local_sshd_binding($event) !== $argv[1]) throw new Exception('Check local sshd binding');
echo "PASS: local sshd binding checks.\n";
