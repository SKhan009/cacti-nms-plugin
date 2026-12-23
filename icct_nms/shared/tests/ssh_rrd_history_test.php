<?php
/** Exercise real RRDtool on a disposable file. No Cacti connection or live RRD paths. */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../../protocols/ssh/cadence.php';
function read_config_option($key) { return $GLOBALS['argv'][1] ?? '/usr/bin/rrdtool'; }
$dir = sys_get_temp_dir().'/ssh-step-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create fixture');
try {
    $file = "$dir/test.rrd";
    $now = intdiv(time(),300)*300;
    nms_ssh_rrd(['create',$file,'--step','300','--start',(string)($now-3600),
        'DS:reading:GAUGE:600:0:U','RRA:AVERAGE:0.5:1:100']);
    for ($i=1;$i<=12;$i++) nms_ssh_rrd(['update',$file,($now-3600+300*$i).':'.($i*3)]);
    $read = ['fetch',$file,'AVERAGE','--resolution','300','--start',(string)($now-3300),'--end',(string)$now];
    $before = nms_ssh_rrd($read);
    foreach ([60,30,300] as $step) {
        $digest = hash_file('sha256',$file);
        $target = ['step'=>$step,'heartbeat'=>2*$step,'archives'=>['AVERAGE:1'=>1000],'x_files_factor'=>0.5];
        [, $backup] = nms_ssh_stage_rrd($file,$target);
        if (hash_file('sha256',$backup)!==$digest || nms_ssh_rrd($read)!==$before ||
            nms_ssh_stage_rrd($file,$target)!==null) throw new RuntimeException('RRD history or idempotency failed');
    }
    echo "PASS SSH RRD step changes, retained readings, backups and repeat sync\n";
} finally {
    foreach (glob("$dir/*") as $path) unlink($path);
    rmdir($dir);
}
