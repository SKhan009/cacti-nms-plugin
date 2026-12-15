<?php
require_once __DIR__ . '/../../ports/services/backend/ports.php';
function icct_nms_token() {}
function icct_nms_h($text) { return htmlspecialchars((string)$text, ENT_QUOTES); }
function checkPortColor($ok) {
    if (!$ok) throw new RuntimeException('Incorrect interface field colour');
}
$columns = ['ifOperStatus'=>'Status','ifAdminStatus'=>'AdminStatus','ifName'=>'Name'];
$queryId = 16;
$options = ['types'=>[], 'indexes'=>[]];
$expected = [];
foreach (['Up'=>'up','Down'=>'down','Testing'=>'amber','Unknown'=>'unknown',
    'Dormant'=>'amber','Not present'=>'amber','Lower layer down'=>'down'] as $text=>$tone) {
    $i = count($options['indexes']) + 1;
    $admin = $i === 1 ? 2 : 1;
    $options['indexes'][] = ['snmp_index'=>$i,'label'=>'test'];
    $values[$i] = ['ifOperStatus'=>$text,'ifAdminStatus'=>$admin,'ifName'=>'Up'];
    $expected[] = $tone;
    $expected[] = $admin === 1 ? 'up' : 'down';
    $display = icct_nms_port_display_state(['oper'=>$i,'admin'=>$admin],true,100);
    checkPortColor($display['field_tones'] === ['admin'=>end($expected),'oper'=>$tone]);
}
$graphStates = [1=>['ifOperStatus'=>91,'ifAdminStatus'=>92]];
ob_start();
require __DIR__ . '/../../graphs/templates/query_instances.php';
$html = ob_get_clean();
preg_match_all('/class="port-state ([a-z]+)"/',$html,$matches);
checkPortColor($matches[1] === $expected && substr_count($html,'data-port-graph=') === 2);
echo "PASS: independent operational and administrative colours in query cells and dashboard data.\n";
