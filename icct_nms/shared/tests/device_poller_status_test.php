<?php

define('HOST_UNKNOWN', 0);
define('HOST_DOWN', 1);
define('HOST_RECOVERING', 2);
define('HOST_UP', 3);
define('HOST_ERROR', 4);
require __DIR__ . '/../services/backend/functions.php';

$statuses = [
    HOST_UNKNOWN => 'Unknown',
    HOST_DOWN => 'Down',
    HOST_RECOVERING => 'Recovering',
    HOST_UP => 'Up',
    HOST_ERROR => 'Error',
];

foreach ($statuses as $status => $label) {
    foreach (['0000-00-00 00:00:00', '2020-01-01 00:00:00'] as $updated) {
        $device = ['id' => 28, 'status' => $status, 'disabled' => '', 'last_updated' => $updated];
        if (icct_backend_device_status_name($device) !== $label) {
            throw new RuntimeException("Expected Cacti state $label for timestamp $updated.");
        }
        $device['disabled'] = 'on';
        if (icct_backend_device_status_name($device) !== 'Disabled') {
            throw new RuntimeException('A disabled device must display Disabled.');
        }
    }
}
echo "PASS: Device status follows Cacti regardless of the last poll timestamp.\n";
