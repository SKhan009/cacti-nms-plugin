<?php
require_once __DIR__ . '/../../dashboard/map/services/map_service.php';
set_error_handler(static function($n,$m,$f,$l){throw new ErrorException($m,0,$n,$f,$l);});
$base=30;$step=300;$points=[];$requests=[];
$fixture=sys_get_temp_dir().'/icct-dashboard-'.bin2hex(random_bytes(5));
mkdir($fixture.'/lib',0700,true);file_put_contents($fixture.'/lib/rrd.php','<?php');
$config=['base_path'=>$fixture,'poller_id'=>1];
function read_config_option($name,$force=false){return $GLOBALS['base'];}
function db_fetch_cell_prepared($sql,$args){return $GLOBALS['step'];}
function icct_nms_device_graphs($id){return [['local_graph_id'=>1]];}
function db_fetch_assoc_prepared($sql,$args){return [['local_data_id'=>2,'data_source_name'=>'cpu_percent','title_cache'=>'CPU','vertical_label'=>'%']];}
function rrdtool_function_fetch(...$args){$GLOBALS['requests'][]=$args;return ['data_source_names'=>['cpu_percent'],'values'=>[$GLOBALS['points']]];}
function verifyDashboard($ok,$message){if(!$ok)throw new RuntimeException($message);}
try {
    foreach ([10,30,60,300,600] as $base) {
        $step=300;$now=time();$age=max($base,$step);
        $points=[$now-$age=>42];$GLOBALS['icct_nms_rrd_fetches']=[];
        verifyDashboard((icct_nms_map_readings(1)['cpu_percent']??null)===42.0,'Native slower source must stay available');
        $points=[$now=>null,$now-$age=>42];$GLOBALS['icct_nms_rrd_fetches']=[];
        verifyDashboard(icct_nms_map_readings(1)===[],'Missing latest reading must not resurrect old value');
        $step=$base;$points=[$now-2*$base-2=>42];$GLOBALS['icct_nms_rrd_fetches']=[];
        verifyDashboard(icct_nms_map_readings(1)===[],'Expired source must follow changed native cadence');
        $points=[$now=>0];$GLOBALS['icct_nms_rrd_fetches']=[];
        verifyDashboard((icct_nms_map_readings(1)['cpu_percent']??null)===0.0,'Zero is a valid current reading');
    }
    echo "PASS: map native cadence, missing latest sample, expired sample and valid zero\n";
} finally {unlink($fixture.'/lib/rrd.php');rmdir($fixture.'/lib');rmdir($fixture);}
