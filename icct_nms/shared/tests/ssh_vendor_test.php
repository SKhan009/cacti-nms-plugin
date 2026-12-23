<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../../protocols/ssh/metric_profile.php';
$fixtures = [
    'ios'=>["CPU utilization for five seconds: 23%/2%; one minute: 11%", "Processor Pool Total: 8000 Used: 6000 Free: 2000", "switch uptime is 1 week, 2 days, 3 hours, 4 minutes"],
    'routeros'=>["23\r\n","8000\r\n2000\r\n","1w2d3h4m\r\n"],
];
foreach ($fixtures as $name=>$outputs) {
    $profile = nms_ssh_validate_profile(json_decode(file_get_contents(__DIR__."/../../protocols/ssh/cacti/profiles/$name.json"),true));
    $ssh = new class {
        public array $responses;
        function setTimeout($t) {}
        function exec($cmd,$receive) { $receive(array_shift($this->responses)); }
        function isTimeout() { return false; }
        function getExitStatus() { return 0; }
    };
    $ssh->responses = $outputs;
    $actual = nms_ssh_template_readings($ssh,$profile,5);
    if ($actual !== ['cpu_percent'=>23.0,'memory_percent'=>75.0,'uptime_seconds'=>788640.0]) throw new Exception($name);
    if (nms_ssh_profile_selector([$name.'__cpu_percent','uptime_seconds']) !== $name) throw new Exception('Selector');
    echo "PASS $name CPU, RAM and uptime parsing\n";
}
if (nms_ssh_numeric_capture(['',0,3],'used_percent') !== null || nms_ssh_numeric_capture(['','unknown'],'duration') !== null) throw new Exception('Unknown');
try { nms_ssh_profile_selector(['ios__cpu_percent','routeros__memory_percent']); }
catch (RuntimeException $e) {echo "PASS conflicting command profiles rejected\n";exit;}
throw new Exception('Mixed profiles accepted');
