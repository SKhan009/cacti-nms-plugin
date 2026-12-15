<?php
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__,4).'/include/cli_check.php';
require_once dirname(__DIR__).'/services/ups_core.php';
$id = icct_install_ups_core();
if ($id) echo "UPS - SNMP Core #$id installed.\n";
