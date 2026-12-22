<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../../protocols/shared/services/protocol_service.php';
require __DIR__.'/../../protocols/ssh/services/backend/ssh_linux.php';
require __DIR__.'/../../protocols/ssh/services/backend/ssh_broker.php';
require __DIR__.'/../../protocols/shared/services/backend/protocol_state.php';
function checkWizard($ok) { if (!$ok) throw new Exception('SSH verification invariant failed'); }
function icct_backend_ssh_https(){}
function icct_backend_ssh_manage(){}
function icct_backend_require_device_access($id){}
function icct_backend_ssh_require_schema(){}
function icct_backend_current_user_id(){return 9;}
function icct_backend_now(){return date('Y-m-d H:i:s');}
function read_config_option($name){return '';}
function db_fetch_row_prepared($sql,$args){return str_contains($sql,'SELECT p.*')?$GLOBALS['old']:[];}
function db_fetch_cell_prepared($sql,$args){
    if (str_contains($sql,'SELECT observed_key')) return $GLOBALS['key'];
    if ($args[0]==='protocol_defaults') return json_encode(['ssh'=>['command_timeout'=>83,'retries'=>0,'keepalive'=>13]]);
    return '';
}
function icct_backend_ssh_ticket($kind,$host=0){return ['kind'=>$kind];}
function icct_backend_ssh_rpc($request){
    return $request['kind']==='credential' ? ['credential_ref'=>'fixture'] :
        ['fingerprint'=>icct_backend_ssh_fingerprint($GLOBALS['key']),'endpoint'=>'demo:22'];
}
function sql_save($values,$table){$GLOBALS['saved']=$values;return 7;}
function icct_backend_category_execute($sql,$args){
    if (str_contains($sql,'host_key=observed_key')) $GLOBALS['verified']=true;
    if (str_contains($sql,'preset_id,monitoring')) $GLOBALS['monitoring']=$args[2];
}
function icct_backend_ssh_device($id){return ['endpoint'=>'demo:22','device_revision'=>8,
    'verified_endpoint'=>$GLOBALS['verified']?'demo:22':'','host_key'=>$GLOBALS['verified']?$GLOBALS['key']:''];}
$key='ssh-ed25519 '.base64_encode('fixture');$verified=false;$old=[];
$input=['port'=>22,'username'=>'demo','auth_method'=>'password','secret'=>'fixture','connect_timeout'=>5];
$pending=icct_nms_save_ssh(21,$input,true);
checkWizard(!$verified && $monitoring===1 && $saved['command_timeout']===83 && $saved['retries']===0 && $saved['keepalive']===13);
$approval=array_map('strval',$pending);
foreach (['revision','endpoint','fingerprint'] as $field) {
    try {icct_nms_confirm_ssh_host(21,[$field=>'changed']+$approval);throw new Exception('Accepted mismatched key');}
    catch (RuntimeException $expected) {checkWizard(!$verified);}
}
icct_nms_confirm_ssh_host(21,$approval);
checkWizard($verified);
$old=['command_timeout'=>45,'retries'=>2,'keepalive'=>0]+$saved;
$input['secret']='';
checkWizard(icct_nms_save_ssh(21,$input,true)===null && $saved['keepalive']===0 && $saved['retries']===2 && $saved['command_timeout']===45);
echo "PASS: wizard monitoring, inherited and saved execution settings, explicit endpoint-bound key approval.\n";
