<?php
/** Run with a MariaDB account allowed to create/drop ONLY these disposable test databases.
 * Example on a RHEL development VM: sudo php chat/tests/integration.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/Worker.php';
use IcctChat\Protocol;
use IcctChat\Store;
use IcctChat\Worker;
use IcctChat\Pairing;

function check($condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . "\n";
}
function rejected(callable $fn, string $label): void {
    try { $fn(); } catch (InvalidArgumentException $e) { check(true,$label); return; }
    throw new RuntimeException('FAIL: ' . $label);
}
function pump(array $workers, callable $until, int $seconds=15): void {
    $end=microtime(true)+$seconds;
    do { foreach($workers as $w)$w->tick(); if($until())return; usleep(50000); }while(microtime(true)<$end);
    throw new RuntimeException('Transport timed out.');
}
function signedPairing(Store $store, array $data): string {
    $identity=$store->query('SELECT * FROM plugin_icct_chat_identity WHERE id=1')->fetch();
    $data['pub']=$identity['public_key'];$json=json_encode($data,JSON_THROW_ON_ERROR);
    $signed='ICP1'.pack('n',strlen($json)).$json;
    openssl_sign($signed,$signature,$identity['private_key'],OPENSSL_ALGO_SHA256);
    return $signed.$signature;
}
$admin = new PDO(getenv('CHAT_TEST_DSN') ?: 'mysql:host=localhost;charset=utf8mb4', getenv('CHAT_TEST_USER') ?: 'root', getenv('CHAT_TEST_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$databases=[];$workers=[];$stores=[];$nodes=[];$keys=[];
try {
    $key=random_bytes(32);$from=Protocol::id();$to=Protocol::id();
    $packet=Protocol::encode($from,$to,$key,['type'=>'message','body'=>'hello']);
    check(Protocol::decode($packet,$to,$key)['body']==='hello','authenticated encryption round trip');
    $bad=$packet;$bad[70]=chr(ord($bad[70])^1);
    rejected(fn()=>Protocol::decode($bad,$to,$key),'tampered datagram rejected');
    rejected(fn()=>Protocol::decode($packet,$to,random_bytes(32)),'wrong pairing key rejected');
    rejected(fn()=>Protocol::decode($packet,$from,$key),'wrong destination rejected');
    rejected(fn()=>Protocol::decode(str_repeat('x',1201),$to,$key),'oversized datagram rejected');
    check(strlen(Protocol::text(str_repeat('a',20000)))===20000,'text beyond the old 512-byte limit accepted');
    rejected(fn()=>Protocol::text("\xff"),'invalid UTF-8 rejected');
    $nonce=random_bytes(12);$header=substr($packet,0,36);
    $cipher=openssl_encrypt(json_encode(['time'=>time()-600,'data'=>['type'=>'ack']]),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,$header,16);
    rejected(fn()=>Protocol::decode($header.$nonce.$tag.$cipher,$to,$key),'expired authenticated packet rejected');

    foreach(['Primary A','Primary B','Remote A','Remote B'] as $index=>$name){
        $database='icct_chat_test_'.bin2hex(random_bytes(5));$databases[]=$database;
        $admin->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
        $db=new PDO((getenv('CHAT_TEST_DSN') ?: 'mysql:host=localhost;charset=utf8mb4').';dbname='.$database,
            getenv('CHAT_TEST_USER') ?: 'root',getenv('CHAT_TEST_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        $db->exec("CREATE TABLE user_auth(id INT PRIMARY KEY,username VARCHAR(50),full_name VARCHAR(100),enabled VARCHAR(2));
            CREATE TABLE settings(name VARCHAR(100),value VARCHAR(100)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
            CREATE TABLE plugin_realms(id INT,plugin VARCHAR(100),file VARCHAR(100));
            CREATE TABLE user_auth_realm(user_id INT,realm_id INT);
            CREATE TABLE user_auth_group_members(user_id INT,group_id INT);
            CREATE TABLE user_auth_group(id INT,enabled VARCHAR(2));
            CREATE TABLE user_auth_group_realm(group_id INT,realm_id INT);
            INSERT INTO plugin_realms VALUES(1,'icct_nms','chat.php');
            INSERT INTO user_auth_realm VALUES(1,101),(3,101),(4,101),(5,101);
            INSERT INTO user_auth_group_members VALUES(2,1),(6,2);
            INSERT INTO user_auth_group VALUES(1,'on'),(2,'');
            INSERT INTO user_auth_group_realm VALUES(1,101),(2,101);
            INSERT INTO settings VALUES('guest_user','4');
            INSERT INTO user_auth VALUES(1,'alice','Alice','on'),(2,'bob','Bob','on'),(3,'disabled','Disabled',''),(4,'guest','Guest','on'),(5,'charlie','Charlie','on'),(6,'denied','Denied group','on'),(7,'no_realm','No permission','on')");
        $store=new Store($db);$store->install($name);$stores[$index]=$store;
        // Reserve an available test port before the worker binds it.
        $socket=stream_socket_server('udp://127.0.0.1:0',$errno,$error,STREAM_SERVER_BIND);
        $port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
        $store->query('UPDATE plugin_icct_chat_node SET bind_address=?,port=? WHERE id=1',['0.0.0.0',$port]);
        $nodes[$index]=$store->node();$workers[$index]=new Worker($store);
    }
    $pairings=array_map(static fn($s)=>new Pairing($s),$stores);
    $input=['connection_id'=>$pairings[1]->connectionId(),'name'=>$nodes[1]['name'],'address'=>'127.0.0.1','port'=>$nodes[1]['port']];
    $id=$pairings[0]->request($input);
    rejected(fn()=>$pairings[0]->request($input),'duplicate pending connection request rejected');
    $wire=$pairings[0]->outgoing()[0]['packet'];
    $tampered=$wire;$tampered[strlen($wire)-1]=chr(ord($wire[strlen($wire)-1])^1);
    rejected(fn()=>$pairings[1]->receive($tampered,'127.0.0.1:'.$nodes[0]['port']),'tampered signed request rejected');
    rejected(fn()=>$pairings[2]->receive($wire,'127.0.0.1:'.$nodes[0]['port']),'wrong target identity rejected');
    $pairings[1]->receive($wire,'127.0.0.1:'.$nodes[0]['port']);
    $pairings[1]->receive($wire,'127.0.0.1:'.$nodes[0]['port']);
    check(count($pairings[1]->listing())===1,'duplicate request creates one pending entry');
    check(!$stores[0]->peers() && !$stores[1]->peers(),'pending request does not enable either peer');
    rejected(fn()=>$stores[0]->enqueue(1,$nodes[1]['node_id'],2,'Not accepted',Protocol::id()),'pending request cannot send a message');
    check(!isset($pairings[1]->listing()[0]['local_private'],$pairings[1]->listing()[0]['derived_key']),'request listing excludes private material');
    $pairings[1]->decide($id,false);
    $reply=$pairings[1]->outgoing()[0]['packet'];
    $replyData=json_decode(substr($reply,6,unpack('n',substr($reply,4,2))[1]),true);
    $forged=signedPairing($stores[2],$replyData);
    rejected(fn()=>$pairings[0]->receive($forged,'127.0.0.1:'.$nodes[1]['port']),'valid signature from an unpinned identity cannot impersonate destination');
    $pairings[0]->receive($reply,'127.0.0.1:'.$nodes[1]['port']);
    check($pairings[0]->listing()[0]['status']==='rejected' && !$stores[1]->peers(),'rejection reaches requester without enabling chat');
    rejected(fn()=>$pairings[1]->decide($id,true),'rejected request cannot later be accepted');

    // All six server pairs connect by request/accept, with real UDP workers (no manual shared keys).
    foreach($stores as $i=>$store)foreach($stores as $j=>$unused)if($i<$j){
        $id=$pairings[$i]->request(['address'=>($j===2 ? '::1' : '127.0.0.1'),'port'=>$nodes[$j]['port']]);
        pump($workers,fn()=>(bool)$stores[$j]->query('SELECT request_id FROM plugin_icct_chat_requests WHERE request_id=?',[$id])->fetchColumn());
        check(!$stores[$j]->query('SELECT node_id FROM plugin_icct_chat_peers WHERE node_id=?',[$nodes[$i]['node_id']])->fetch(),'incoming request waits for administrator acceptance');
        $pairings[$j]->decide($id,true);
        if($i===0 && $j===1) {
            // Drop the first acceptance and restart the accepting worker. Persisted retry must recover.
            $pairings[$j]->outgoing();$workers[$j]->close();$workers[$j]=new Worker($stores[$j]);
        }
        pump($workers,fn()=>$stores[$i]->query('SELECT status FROM plugin_icct_chat_requests WHERE request_id=?',[$id])->fetchColumn()==='accepted' &&
            $stores[$j]->query('SELECT status FROM plugin_icct_chat_requests WHERE request_id=?',[$id])->fetchColumn()==='accepted',25);
        $keyA=$stores[$i]->query('SELECT shared_key FROM plugin_icct_chat_peers WHERE node_id=?',[$nodes[$j]['node_id']])->fetchColumn();
        $keyB=$stores[$j]->query('SELECT shared_key FROM plugin_icct_chat_peers WHERE node_id=?',[$nodes[$i]['node_id']])->fetchColumn();
        check(strlen($keyA)===64 && hash_equals($keyA,$keyB),'accepted peers independently derive matching encryption keys');
    }
    $accepted=$stores[0]->query("SELECT * FROM plugin_icct_chat_requests WHERE node_id=? AND status='accepted'",[$nodes[1]['node_id']])->fetch();
    $confirm=['type'=>'confirm','id'=>$accepted['request_id'],'from'=>$nodes[0]['node_id'],'to'=>$nodes[1]['node_id'],
        'target'=>$accepted['fingerprint'],'time'=>time(),'expires'=>(int)$accepted['expires_at'],
        'proof'=>hash_hmac('sha256','confirm|'.$accepted['request_id'],hex2bin($accepted['derived_key']))];
    $badProof=$confirm;$badProof['proof']=str_repeat('0',64);
    rejected(fn()=>$pairings[1]->receive(signedPairing($stores[0],$badProof),'127.0.0.1:'.$nodes[0]['port']),'signed but incorrect key confirmation rejected');
    $stores[1]->query('UPDATE plugin_icct_chat_peers SET enabled=0 WHERE node_id=?',[$nodes[0]['node_id']]);
    $pairings[1]->receive(signedPairing($stores[0],$confirm),'127.0.0.1:'.$nodes[0]['port']);
    check((int)$stores[1]->query('SELECT enabled FROM plugin_icct_chat_peers WHERE node_id=?',[$nodes[0]['node_id']])->fetchColumn()===0,'replayed confirmation does not re-enable a disabled connection');
    $stores[1]->query('UPDATE plugin_icct_chat_peers SET enabled=1 WHERE node_id=?',[$nodes[0]['node_id']]);
    $before=$pairings[0]->connectionId();$stores[0]->install('Ignored replacement name');
    check((new Pairing($stores[0]))->connectionId()===$before,'schema reinstall preserves public identity');
    $expiryId=$pairings[0]->request(['connection_id'=>Protocol::id().':'.str_repeat('a',64),'name'=>'Expiry test','address'=>'127.0.0.1','port'=>45999]);
    $stores[0]->query('UPDATE plugin_icct_chat_requests SET expires_at=? WHERE request_id=?',[time()-1,$expiryId]);$pairings[0]->outgoing();
    check($stores[0]->query('SELECT status FROM plugin_icct_chat_requests WHERE request_id=?',[$expiryId])->fetchColumn()==='expired','expired request stops retrying without connecting');
    check(true,'request acceptance survives a lost acceptance datagram and worker restart');
    pump($workers,function()use($stores){foreach($stores as $store)if((int)$store->query('SELECT COUNT(*) FROM plugin_icct_chat_users')->fetchColumn()!==9)return false;return true;});
    check(true,'four peers discover enabled users over UDP; disabled/guest users excluded');
    foreach($stores as $i=>$store)foreach($stores as $j=>$unused)if($i!==$j)$store->enqueue(1,$nodes[$j]['node_id'],2,"From $i to $j",Protocol::id());
    pump($workers,function()use($stores){foreach($stores as $s)if((int)$s->query("SELECT COUNT(*) FROM plugin_icct_chat_messages WHERE status='queued'")->fetchColumn())return false;return true;});
    foreach($stores as $s)check((int)$s->query("SELECT COUNT(*) FROM plugin_icct_chat_messages WHERE status='delivered'")->fetchColumn()===6,'P↔P, P↔R and R↔R messages saved and acknowledged');
    $s=$stores[2];$local=$nodes[2]['node_id'];$id=Protocol::id();
    $s->enqueue(1,$local,2,'Local message',$id);$s->enqueue(1,$local,2,'Local message',$id);
    check(count($s->messages(2,$local,1))===1,'same-server chat and idempotent browser resend');
    check(count($s->messages(5,$local,1))===0,'unrelated user cannot read another conversation');
    rejected(fn()=>$s->enqueue(1,$local,3,'Disabled target',Protocol::id()),'disabled recipient rejected');
    rejected(fn()=>$s->enqueue(4,$local,2,'Guest sender',Protocol::id()),'guest sender rejected');
    rejected(fn()=>$s->enqueue(6,$local,2,'Disabled group',Protocol::id()),'disabled permission group rejected');
    rejected(fn()=>$s->enqueue(7,$local,2,'No realm',Protocol::id()),'user without Chat permission rejected');
    rejected(fn()=>$s->enqueue(5,$local,2,'Local message',$id),'message ID reuse cannot impersonate another sender');

    // Long messages and binary attachments use durable encrypted chunks.
    $long=str_repeat('Long message नमस्ते 🌍 ',900);$longId=Protocol::id();
    $file=['name'=>'sample.bin','data'=>str_repeat("\xff\x00\x01",22000)];
    $s->enqueue(1,$nodes[3]['node_id'],2,$long,$longId,$file);
    pump($workers,fn()=>$s->query('SELECT status FROM plugin_icct_chat_messages WHERE message_id=?',[$longId])->fetchColumn()==='delivered',35);
    $received=$stores[3]->query('SELECT * FROM plugin_icct_chat_messages WHERE message_id=?',[$longId])->fetch();
    check($received['body']===$long && $stores[3]->download(2,(int)$received['seq'])['content']===$file['data'],'long Unicode text and binary attachment delivered intact');
    rejected(fn()=>$stores[3]->download(5,(int)$received['seq']),'unrelated user cannot download attachment');
    check((int)$s->query('SELECT read_at FROM plugin_icct_chat_messages WHERE message_id=?',[$longId])->fetchColumn()===0,'delivery is not reported as read');
    $stores[3]->markRead(5,$local,1,[(int)$received['seq']]);
    check((int)$stores[3]->query('SELECT read_at FROM plugin_icct_chat_messages WHERE seq=?',[$received['seq']])->fetchColumn()===0,'another user cannot mark a recipient message read');
    $stores[3]->markRead(2,$local,1,[(int)$received['seq']]);
    pump($workers,fn()=>(int)$s->query('SELECT read_at FROM plugin_icct_chat_messages WHERE message_id=?',[$longId])->fetchColumn()>0);
    check(true,'recipient read receipt travels back over UDP');
    pump($workers,fn()=>(int)$stores[3]->query('SELECT receipt_pending FROM plugin_icct_chat_messages WHERE seq=?',[$received['seq']])->fetchColumn()===0);
    check(true,'read receipt acknowledgement clears durable retry queue');
    rejected(fn()=>$s->retry(1,$longId),'delivered message cannot be retried as a duplicate');
    $fileOnly=Protocol::id();$s->enqueue(1,$local,2,'',$fileOnly,['name'=>'notes.txt','data'=>'File only']);
    $fileOnlySeq=$s->query('SELECT seq FROM plugin_icct_chat_messages WHERE message_id=?',[$fileOnly])->fetchColumn();
    check($s->download(2,(int)$fileOnlySeq)['content']==='File only','attachment-only local message supported');
    $s->markRead(2,$local,1,[(int)$fileOnlySeq]);
    check((int)$s->query('SELECT read_at FROM plugin_icct_chat_messages WHERE message_id=?',[$fileOnly])->fetchColumn()>0,'same-server read receipt belongs to recipient');
    rejected(fn()=>$s->enqueue(1,$local,2,'Bad filename',Protocol::id(),['name'=>'../escape.php','data'=>'x']),'unsafe attachment filename rejected');

    // Deliberate loss/reordering, process restart and lost final ACK for a file transfer.
    $a=$stores[0];$b=$stores[1];$transferId=Protocol::id();
    $a->enqueue(1,$nodes[1]['node_id'],2,'Resume transfer',$transferId,['name'=>'resume.bin','data'=>str_repeat("\xff",9000)]);
    $outMessage=$a->query('SELECT * FROM plugin_icct_chat_messages WHERE message_id=?',[$transferId])->fetch();
    $tx=new \IcctChat\Transfer($a);$rx=new \IcctChat\Transfer($b);$tx->prepare($nodes[1]['node_id'],$outMessage,$a->outgoingData($outMessage));
    $window=$tx->outgoing($nodes[1]['node_id']);
    foreach(array_reverse(array_slice($window,1)) as $part)$rx->receive($nodes[0]['node_id'],$part);
    $badPart=$window[1];$badPart['data']=base64_encode(str_repeat('x',512));
    rejected(fn()=>$rx->receive($nodes[0]['node_id'],$badPart),'conflicting duplicate chunk rejected');
    $tx=new \IcctChat\Transfer($a);$rx=new \IcctChat\Transfer($b);$finished=false;
    for($round=0;$round<100&&!$finished;$round++) {
        $a->query("UPDATE plugin_icct_chat_transfers SET next_attempt=0 WHERE message_id=? AND direction='out'",[$transferId]);
        foreach($tx->outgoing($nodes[1]['node_id']) as $part) {
            $reply=$rx->receive($nodes[0]['node_id'],$part);
            if($reply['type']==='ack'){$finished=true;break;}
            $tx->acknowledge($nodes[1]['node_id'],$reply);
        }
    }
    check($finished,'file transfer resumes after missing/out-of-order chunks and reconstructed workers');
    // The first final ACK is intentionally not applied. Repeat the final window.
    $a->query("UPDATE plugin_icct_chat_transfers SET next_attempt=0 WHERE message_id=? AND direction='out'",[$transferId]);
    $again=$tx->outgoing($nodes[1]['node_id']);$reply=$rx->receive($nodes[0]['node_id'],$again[0]);$a->acknowledge($nodes[1]['node_id'],$reply);
    check((int)$b->query('SELECT COUNT(*) FROM plugin_icct_chat_messages WHERE source_node=? AND message_id=?',[$nodes[0]['node_id'],$transferId])->fetchColumn()===1 && $reply['ok'],
        'lost final file acknowledgement retries without duplicating the attachment');

    // Stop both primary workers; direct remote communication must still succeed.
    $workers[0]->close();$workers[1]->close();unset($workers[0],$workers[1]);
    $id=Protocol::id();$s->enqueue(1,$nodes[3]['node_id'],2,'Both primary services are stopped',$id);
    pump($workers,fn()=>$s->query('SELECT status FROM plugin_icct_chat_messages WHERE source_node=? AND message_id=?',[$local,$id])->fetchColumn()==='delivered');
    check(true,'remote-to-remote delivery with both primary workers stopped');

    // The destination has persisted a message but its ACK is lost. Retrying is safe after restart.
    $workers[3]->close();unset($workers[3]);
    $id=Protocol::id();$s->enqueue(1,$nodes[3]['node_id'],2,'Persist once, acknowledge twice',$id);
    $data=['type'=>'message','id'=>$id,'from'=>1,'name'=>'alice','to'=>2,'body'=>'Persist once, acknowledge twice'];
    $stores[3]->receive($local,$data); // Deliberately discard this first ACK.
    $s->acknowledge($nodes[1]['node_id'],['id'=>$id,'ok'=>true]);
    check($s->query('SELECT status FROM plugin_icct_chat_messages WHERE message_id=?',[$id])->fetchColumn()==='queued','another peer cannot forge delivery acknowledgement');
    rejected(fn()=>$s->retry(5,$id),'another sender cannot retry a message');
    $s->retry(1,$id);
    rejected(fn()=>$s->retry(1,$id),'manual retry is rate limited');
    $workers[2]->tick();
    $workers[3]=new Worker($stores[3]);
    pump($workers,fn()=>$s->query('SELECT status FROM plugin_icct_chat_messages WHERE message_id=?',[$id])->fetchColumn()==='delivered');
    check((int)$stores[3]->query('SELECT COUNT(*) FROM plugin_icct_chat_messages WHERE source_node=? AND message_id=?',[$local,$id])->fetchColumn()===1,
        'lost ACK, stopped receiver, restart and UDP retry do not duplicate messages');
    $stores[3]->query("UPDATE user_auth SET enabled='' WHERE id=2");
    $id=Protocol::id();$s->enqueue(1,$nodes[3]['node_id'],2,'Directory is stale',$id);
    pump($workers,fn()=>$s->query('SELECT status FROM plugin_icct_chat_messages WHERE message_id=?',[$id])->fetchColumn()==='failed');
    check(true,'recipient disabled after discovery receives no message and sender gets refusal');
    for($n=0;$n<30;$n++)$stores[0]->enqueue(5,$nodes[0]['node_id'],2,'Rate check '.$n,Protocol::id());
    rejected(fn()=>$stores[0]->enqueue(5,$nodes[0]['node_id'],2,'Over limit',Protocol::id()),'per-user sending limit enforced');
} finally {
    foreach($workers as $worker)$worker->close();
    foreach($databases as $database)$admin->exec("DROP DATABASE `$database`");
}
echo "All chat integration checks passed.\n";
