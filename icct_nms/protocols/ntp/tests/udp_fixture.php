<?php
/** Standalone loopback-only fixture; does not load Cacti or share a database connection. */
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../services/ntp_udp.php';
$port = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
if (!$port) exit(2);
$socket = stream_socket_server('udp://127.0.0.1:' . $port, $errno, $error, STREAM_SERVER_BIND);
if (!$socket) exit(3);
echo "READY\n"; flush();
stream_set_timeout($socket, 10);
$request = stream_socket_recvfrom($socket, 2048, 0, $peer);
if (strlen($request ?: '') !== 48) exit(4);
$now = microtime(true);
$packet = chr(0x24) . chr(2) . chr(6) . chr(236) . pack('NN', 655, 327) . 'LOCL' .
    icct_nms_ntp_timestamp($now - 1) . substr($request, 40, 8) .
    icct_nms_ntp_timestamp($now + .020) . icct_nms_ntp_timestamp($now + .020);
stream_socket_sendto($socket, $packet, 0, $peer);
fclose($socket);
