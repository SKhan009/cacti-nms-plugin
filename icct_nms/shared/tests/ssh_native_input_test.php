<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../../protocols/ssh/native_input.php';
function icct_nms_poller_seconds() { return $GLOBALS['step']; }
function db_fetch_row_prepared($sql, $args) {
    if ($args !== [123]) throw new Exception('Unexpected device');
    return $GLOBALS['row'];
}
foreach ([60,300] as $step) {
    $start = intdiv(time(),$step)*$step;
    foreach ([
        [null, 'due'],
        [['attempted'=>$start-1, 'status'=>'failed'], 'due'],
        [['attempted'=>$start, 'status'=>'collecting'], 'waiting'],
        [['attempted'=>$start, 'status'=>'failed','succeeded'=>$start-1], 'failed'],
        [['attempted'=>$start, 'status'=>'ok','succeeded'=>$start-1], 'failed'],
        [['attempted'=>$start, 'status'=>'ok','succeeded'=>$start], 'ok'],
    ] as [$row,$expected]) {
        if (nms_ssh_cycle_state(123) !== $expected) throw new Exception($expected);
    }
    // A second graph in this slot must succeed even with no helper configuration.
    nms_ssh_refresh_input(123, []);
}
echo "PASS native SSH slot reuse, interval changes, concurrent and failed collections.\n";
