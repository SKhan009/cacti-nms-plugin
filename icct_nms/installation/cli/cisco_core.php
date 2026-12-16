<?php
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__,4).'/include/cli_check.php';
require_once dirname(__DIR__).'/services/cisco_core.php';
icct_install_cisco_core(in_array('--optional', $argv, true));
