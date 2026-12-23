<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../../protocols/ssh/metric_profile.php';
$ssh = new class {
    public array $calls = [];
    function setTimeout($t) {}
    function exec($cmd, $receive) {
        $this->calls[] = $cmd;
        $receive($cmd === 'show temperature' ? 'sensor -125' : '0.50 1.25 0.70');
    }
    function isTimeout() {return false;}
    function getExitStatus() {return 0;}
};
$linux = json_decode(file_get_contents(__DIR__.'/../../protocols/ssh/cacti/linux-load.example.json'),true);
if (nms_ssh_template_readings($ssh,nms_ssh_validate_profile($linux),5) !== ['load_1m'=>0.5,'load_5m'=>1.25]) throw new Exception('Load');
$temp = ['pattern'=>'~sensor (-?[0-9]+)~','scale'=>0.1];
$p = ['mode'=>'replace','commands'=>[['command'=>'show temperature','metrics'=>[
    'temp_c'=>$temp,'missing'=>['pattern'=>'~unknown (.+)~'],'invalid'=>$temp+['min'=>0]
]]]];
if (nms_ssh_template_readings($ssh,nms_ssh_validate_profile($p),5) !== ['temp_c'=>-12.5] ||
    $ssh->calls !== ['cat /proc/loadavg','show temperature']) throw new Exception('Custom readings');
foreach (['bad;cmd','_profile','temp_c'] as $key) {
    $bad = $p;
    $bad['commands'][] = ['command'=>'test','metrics'=>[$key=>$temp]];
    try { nms_ssh_validate_profile($bad); } catch (RuntimeException $e) {continue;}
    throw new Exception('Unsafe or duplicate key accepted');
}
echo "PASS SSH custom readings\n";
