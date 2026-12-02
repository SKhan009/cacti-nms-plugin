<?php
require_once __DIR__ . '/../services/native_field_help.php';
function check_help($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$source = <<<'SOURCE'
<?php
throw new Exception('Controllers must never execute');
$ignored = ['name' => ['description' => 'Wrong scope']];
$fields = array(
    'name' => array('description' => __('Native <b>name</b><br>help &amp; details.')),
    'literal' => ['description' => 'Cacti\'s path C:\\tmp'],
    'computed' => ['description' => dangerous_function()],
    'nested' => ['options' => ['description' => 'Not field help'], 'description' => 'Correct'],
);
$fields_site_edit = ['name' => ['description' => 'Site name']];
$combined = $fields + ['name' => ['description' => 'Must not replace left side'], 'extra' => ['description' => 'Union field']];
$tail = ['first' => ['description' => 'First']] + $combined + ['last' => ['description' => 'Last']];
SOURCE;
$parsed = icct_nms_help_from_source($source, ['fields', 'fields_site_edit', 'combined', 'tail']);
check_help($parsed['fields']['name'] === 'Native name help & details.', 'Normalize native HTML and entities');
check_help($parsed['fields']['literal'] === "Cacti's path C:\\tmp", 'Decode PHP literal safely');
check_help(!isset($parsed['fields']['computed']), 'Ignore executable descriptions');
check_help(!isset($parsed['ignored']), 'Only read allowlisted arrays');
check_help($parsed['fields']['nested'] === 'Correct', 'Ignore nested non-field descriptions');
check_help($parsed['fields_site_edit']['name'] === 'Site name', 'Keep scopes separate');
check_help($parsed['combined']['name'] === $parsed['fields']['name'], 'Respect native array union precedence');
check_help($parsed['tail']['extra'] === 'Union field' && $parsed['tail']['last'] === 'Last', 'Read inherited and trailing native definitions');
if (isset($argv[1])) {
    $config = ['base_path' => $argv[1]];
    $help = icct_nms_native_field_help();
    check_help(strpos($help['network']['subnet_range'] ?? '', 'Network Ranges') !== false, 'Installed network help');
    check_help(strpos($help['device']['snmp_timeout'] ?? '', 'milliseconds') !== false, 'Installed SNMP help');
    check_help(($help['site']['name'] ?? '') !== ($help['network']['name'] ?? ''), 'Installed scopes stay separate');
    check_help(isset($help['device']['availability_method'], $help['device']['bulk_walk_size'], $help['device']['snmp_retries']), 'Native composed SNMP and availability fields');
    check_help(isset($help['data_source']['active'], $help['data_source_item']['rrd_minimum']), 'Native data source fields');
    foreach ($help as $scope => $fields) echo "$scope: " . count($fields) . " native descriptions\n";
}
echo "Native field help tests passed\n";
