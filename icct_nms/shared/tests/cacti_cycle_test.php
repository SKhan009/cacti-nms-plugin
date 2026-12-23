<?php
if (PHP_SAPI !== 'cli') exit;
/** Standalone contract test, without a Cacti database or device connections. */
require_once __DIR__ . '/../services/poll_cycle.php';
$config = ['poller_id' => 7];
$loop_start = time();
$settings = ['poller_enabled' => 'on', 'poller_interval' => 300];
$meta = [];
function read_config_option($name, $refresh = false) { return $GLOBALS['settings'][$name]; }
function db_fetch_cell_prepared($sql, $params) { return $GLOBALS['meta'][$params[0]] ?? ''; }
function icct_backend_category_execute($sql, $params) { $GLOBALS['meta'][$params[0]] = $params[1]; }
function cycleCheck($ok) { if (!$ok) throw new RuntimeException('Unexpected cycle state'); }

cycleCheck(icct_nms_take_cycle(7) === null);
icct_nms_publish_cycle();
cycleCheck(icct_nms_take_cycle(8) === null);
cycleCheck(icct_nms_take_cycle(7)['seconds'] === 300);
cycleCheck(icct_nms_take_cycle(7) === null);
icct_nms_publish_cycle();
cycleCheck(icct_nms_take_cycle(7) === null);
$settings['poller_interval'] = 60;
icct_nms_publish_cycle();
cycleCheck(icct_nms_take_cycle(7)['seconds'] === 60);
$loop_start++;
icct_nms_publish_cycle();
$job = json_decode($meta['poll_cycle_7'], true);
$job['expires'] = time() - 1;
$meta['poll_cycle_7'] = json_encode($job);
cycleCheck(icct_nms_take_cycle(7) === null);
$settings['poller_enabled'] = '';
icct_nms_publish_cycle();
cycleCheck(icct_nms_pending_cycle(7) === null);
echo "PASS: Cacti cycle ownership, duplicate suppression, live interval, expiry and disabled poller.\n";
