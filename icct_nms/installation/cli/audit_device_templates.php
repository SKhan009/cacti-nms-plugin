<?php
/** Read-only inventory. A name or numeric suffix alone does not prove ownership. */
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 4) . '/include/cli_check.php';

$templates = db_fetch_assoc('SELECT id,name,hash FROM host_template ORDER BY id');
$hashes = array_column($templates, 'hash');
$hosts = db_fetch_assoc("SELECT id,description,host_template_id FROM host WHERE deleted='' ORDER BY id");
$assigned = [];
$owners = [];
foreach ($hosts as $host) {
    $assigned[$host['host_template_id']][] = $host['description'] . ' (#' . $host['id'] . ')';
    $owners[md5('icct_nms:device-protocols:v1:' . $host['id'])] = $host['id'];
}
$rules = [];
foreach (db_fetch_assoc('SELECT id,host_template FROM automation_templates') as $rule) {
    $rules[$rule['host_template']][] = $rule['id'];
}
foreach ($templates as $template) {
    $id = $template['id'];
    $hash = $template['hash'];
    $owner = $owners[$hash] ?? null;
    // Secondary copies were possible only if the primary copy already existed.
    if (!$owner && isset($assigned[$id])) {
        foreach ($hosts as $host) {
            if ($host['host_template_id'] != $id) continue;
            $key = md5('icct_nms:device-protocols:v1:' . $host['id']);
            foreach ($hashes as $base) {
                if (md5($key . ':' . $base) === $hash) {
                    $owner = $host['id'];
                    break 2;
                }
            }
        }
    }
    echo json_encode([
        'template_id'=>$id, 'name'=>$template['name'],
        'protocol_copy'=>$owner ? 'Matched ICCT host #' . $owner : 'No matching ICCT copy signature',
        'assigned_devices'=>$assigned[$id] ?? [], 'automation_rule_ids'=>$rules[$id] ?? [],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
}
