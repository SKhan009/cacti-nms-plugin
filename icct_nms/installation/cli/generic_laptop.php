<?php
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 4) . '/include/cli_check.php';
require_once __DIR__ . '/../services/generic_laptop.php';
$id = icct_install_generic_laptop(true);
if (!$id) {
    fwrite(STDERR, "Run this installer on the main Cacti poller.\n");
    exit(1);
}
echo "Generic Laptop - NMS ready (device template ID $id).\n";
