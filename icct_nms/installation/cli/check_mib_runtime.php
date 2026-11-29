<?php
/** Read-only installed-Cacti smoke check. Does not save MIBs or contact devices. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

try {
    $cactiRoot = dirname(__DIR__, 4);
    if (!is_file($cactiRoot . '/include/cli_check.php')) {
        throw new RuntimeException('Run this check from the installed Cacti plugin directory.');
    }
    require $cactiRoot . '/include/cli_check.php';
    $pluginRoot = dirname(__DIR__, 2);
    $before = db_fetch_row_prepared('SELECT version,status FROM plugin_config WHERE directory=?', ['icct_nms']);
    if ((int) ($before['status'] ?? 0) !== 1) {
        throw new RuntimeException('ICCT NMS is not enabled. This check does not change plugin state.');
    }
    require_once $pluginRoot . '/protocols/snmp/mibs/services/mib_repository_service.php';
    $sample = <<<'MIB'
ICCT-RUNTIME-CHECK DEFINITIONS ::= BEGIN
IMPORTS OBJECT-TYPE FROM RFC-1212 TRAP-TYPE FROM RFC-1215
        enterprises, Gauge FROM RFC1155-SMI DisplayString FROM RFC1213-MIB;
checkRoot OBJECT IDENTIFIER ::= { enterprises 55555 }
checkValue OBJECT-TYPE SYNTAX Gauge ACCESS read-only STATUS mandatory ::= { checkRoot 1 }
checkAlarm TRAP-TYPE ENTERPRISE checkRoot DESCRIPTION "Runtime check" ::= 2
END
MIB;
    $preview = icct_mib_preview(['name' => ['runtime-check.mib'], 'stored_content' => [$sample]], '__mib_unassigned__');
    if (count($preview['records']) !== 2) {
        throw new RuntimeException('The legacy dependency parser returned an unexpected record count.');
    }
    // Exercise the same repository comparison as the upload page, without committing a draft.
    $comparison = icct_mib_repository_comparison($preview);
    if (!isset($comparison['fingerprint'])) {
        throw new RuntimeException('Repository comparison did not complete.');
    }
    $after = db_fetch_row_prepared('SELECT version,status FROM plugin_config WHERE directory=?', ['icct_nms']);
    if ($before !== $after) {
        throw new RuntimeException('Plugin status/version changed during the check.');
    }
    echo 'PASS: MIB parsing, offline dependencies and repository comparison; plugin remains enabled (' . $after['version'] . ").\n";
} catch (Throwable $error) {
    // An uncaught test exception reaches Cacti's shutdown handler, which disables plugins.
    fwrite(STDERR, 'MIB runtime check failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
