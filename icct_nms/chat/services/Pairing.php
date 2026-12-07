<?php
namespace IcctChat;
require_once __DIR__ . '/Protocol.php';

/** Signed UDP requests, explicit administrator acceptance, then mutual key confirmation. */
final class Pairing
{
    private Store $store;
    private array $identity;
    private array $node;
    public function __construct(Store $store)
    {
        $this->store=$store; $this->node=$store->node();
        $identity=$store->query('SELECT * FROM plugin_icct_chat_identity WHERE id=1')->fetch();
        if (!$identity) throw new \RuntimeException('Upgrade the local Chat schema.');
        $this->identity=$identity;
    }
    public static function keypair(): array
    {
        $key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        if (!$key || !openssl_pkey_export($key,$private)) throw new \RuntimeException('Could not create server identity.');
        $public=preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']);
        return [$private,$public];
    }
    public static function initialize(Store $store): void
    {
        if ($store->query('SELECT id FROM plugin_icct_chat_identity WHERE id=1')->fetch()) return;
        [$private,$public]=self::keypair();
        $store->query('INSERT IGNORE INTO plugin_icct_chat_identity(id,private_key,public_key) VALUES(1,?,?)',[$private,$public]);
    }
    public static function publicKey(string $public): \OpenSSLAsymmetricKey
    {
        $der=base64_decode($public,true);
        if ($der===false || strlen($der)!==91) throw new \InvalidArgumentException('Invalid public identity.');
        $key=@openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split($public,64,"\n")."-----END PUBLIC KEY-----\n");
        $details=$key ? openssl_pkey_get_details($key) : [];
        if (($details['type'] ?? null)!==OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? '')!=='prime256v1') {
            throw new \InvalidArgumentException('Unsupported identity key.');
        }
        return $key;
    }
    public static function fingerprint(string $public): string { return hash('sha256',base64_decode($public,true)); }
    public function connectionId(): string { return $this->node['node_id'].':'.self::fingerprint($this->identity['public_key']); }
    public function listing(): array
    {
        return $this->store->query('SELECT request_id,direction,node_id,name,address,port,fingerprint,status,expires_at,created_at
            FROM plugin_icct_chat_requests ORDER BY created_at DESC LIMIT 100')->fetchAll();
    }
    public static function endpoint(string $address, int $port): string
    {
        if (!filter_var($address,FILTER_VALIDATE_IP) || $port<1024 || $port>65535) throw new \InvalidArgumentException('Use a reachable IP address and UDP port 1024–65535.');
        if ((strpos($address,':')!==false && stripos($address,'ff')===0) ||
            (strpos($address,':')===false && ((int)explode('.',$address)[0]>=224 || $address==='0.0.0.0'))) throw new \InvalidArgumentException('Use a unicast address.');
        return (strpos($address,':')!==false ? '['.$address.']' : $address).':'.$port;
    }
    public function request(array $input): string
    {
        $code=trim((string)($input['connection_id'] ?? ''));
        $match=[1=>'',2=>''];
        if ($code!=='' && (!preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/D',$code,$match) || $match[1]===$this->node['node_id'])) {
            throw new \InvalidArgumentException('Copy the other server’s public connection ID from its Chat Settings tab.');
        }
        $address=trim((string)($input['address'] ?? '')); $port=(int)($input['port'] ?? 45900);
        self::endpoint($address,$port);
        $address=inet_ntop(inet_pton($address));
        $name=trim((string)($input['name'] ?? $address));
        if ($name==='' || strlen($name)>100) throw new \InvalidArgumentException('Enter a server name of up to 100 bytes.');
        $this->store->db->beginTransaction();
        try {
            $this->store->query('SELECT id FROM plugin_icct_chat_node WHERE id=1 FOR UPDATE');
            if ($this->store->query('SELECT node_id FROM plugin_icct_chat_peers WHERE (node_id=? OR (address=? AND port=?)) AND enabled=1',[$match[1],$address,$port])->fetch()) {
                throw new \InvalidArgumentException('This server is already connected.');
            }
            if ($this->store->query("SELECT request_id FROM plugin_icct_chat_requests WHERE ((node_id<>'' AND node_id=?) OR (address=? AND port=?)) AND expires_at>? AND status IN ('pending','accepting','confirming')",[$match[1],$address,$port,time()])->fetch()) {
                throw new \InvalidArgumentException('A request for this server is already pending.');
            }
            if ((int)$this->store->query("SELECT COUNT(*) FROM plugin_icct_chat_requests WHERE direction='out' AND created_at>?",[time()-3600])->fetchColumn()>=10) {
                throw new \InvalidArgumentException('Request limit reached. Try again later.');
            }
            [$private,$public]=self::keypair(); $id=Protocol::id();
            $this->store->query("INSERT INTO plugin_icct_chat_requests
                (request_id,direction,node_id,name,address,port,fingerprint,local_private,local_public,status,expires_at,created_at)
                VALUES(?,'out',?,?,?,?,?,?,?,'pending',?,?)",[$id,$match[1],$name,$address,$port,$match[2],$private,$public,time()+900,time()]);
            $this->store->db->commit(); return $id;
        } catch (\Throwable $e) { $this->store->db->rollBack(); throw $e; }
    }
    public function decide(string $id, bool $accept, array $endpoint = []): void
    {
        $this->store->db->beginTransaction();
        try {
            $r=$this->store->query('SELECT * FROM plugin_icct_chat_requests WHERE request_id=? FOR UPDATE',[$id])->fetch();
            if (!$r || $r['direction']!=='in' || $r['status']!=='pending' || (int)$r['expires_at']<=time()) {
                throw new \InvalidArgumentException('This incoming request is no longer pending.');
            }
            if ($accept) {
                $address=trim((string)($endpoint['address'] ?? $r['address'])); $port=(int)($endpoint['port'] ?? $r['port']);
                self::endpoint($address,$port);
                $this->store->query('UPDATE plugin_icct_chat_requests SET address=?,port=? WHERE request_id=?',[$address,$port,$id]);
                [$private,$public]=self::keypair();
                $secret=$this->derive($r,$private,$r['remote_ephemeral']);
                $this->store->query("UPDATE plugin_icct_chat_requests SET status='accepting',local_private=?,local_public=?,derived_key=?,next_attempt=0 WHERE request_id=?",
                    [$private,$public,$secret,$id]);
            } else $this->store->query("UPDATE plugin_icct_chat_requests SET status='rejected',next_attempt=0 WHERE request_id=?",[$id]);
            $this->store->db->commit();
        } catch (\Throwable $e) { $this->store->db->rollBack(); throw $e; }
    }
    private function derive(array $r, string $private, string $remote): string
    {
        $secret=openssl_pkey_derive(self::publicKey($remote),$private);
        if ($secret===false) throw new \InvalidArgumentException('Could not establish encryption.');
        $nodes=[$this->node['node_id'],$r['node_id']]; sort($nodes,SORT_STRING);
        return bin2hex(hash_hkdf('sha256',$secret,32,'ICCT chat pairing v1|'.implode('|',$nodes),$r['request_id']));
    }
    private function encode(array $r, string $type): string
    {
        $data=['type'=>$type,'id'=>$r['request_id'],'from'=>$this->node['node_id'],'to'=>$r['node_id'],
            'target'=>$r['fingerprint'],'pub'=>$this->identity['public_key'],'time'=>time(),'expires'=>(int)$r['expires_at']];
        if ($type==='request') { $data['name']=gethostname() ?: $this->node['name']; $data['eph']=$r['local_public']; }
        if ($type==='accept') { $data['eph']=$r['local_public']; $data['name']=gethostname() ?: $this->node['name']; }
        if ($type==='confirm' || $type==='ready') $data['proof']=hash_hmac('sha256',$type.'|'.$r['request_id'],hex2bin($r['derived_key']));
        $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $signed='ICP1'.pack('n',strlen($json)).$json;
        if (!openssl_sign($signed,$signature,$this->identity['private_key'],OPENSSL_ALGO_SHA256)) throw new \RuntimeException('Could not sign request.');
        $packet=$signed.$signature;
        if (strlen($packet)>Protocol::MAX_PACKET) throw new \RuntimeException('Pairing packet exceeds limit.');
        return $packet;
    }
    public function receive(string $packet, string $source): void
    {
        if (strlen($packet)>Protocol::MAX_PACKET || strlen($packet)<100 || substr($packet,0,4)!=='ICP1') throw new \InvalidArgumentException('Invalid pairing packet.');
        $length=unpack('n',substr($packet,4,2))[1];
        if ($length<2 || $length>strlen($packet)-70) throw new \InvalidArgumentException('Invalid pairing length.');
        $d=json_decode(substr($packet,6,$length),true,8,JSON_THROW_ON_ERROR);
        $addressRequest=($d['type'] ?? '')==='request' && ($d['to'] ?? null)==='' && ($d['target'] ?? null)==='';
        if (!is_array($d) || !Protocol::validId($d['id'] ?? null) || !Protocol::validId($d['from'] ?? null) ||
            ($d['from'] ?? '')===$this->node['node_id'] || (!$addressRequest && (($d['to'] ?? '')!==$this->node['node_id'] ||
            ($d['target'] ?? '')!==self::fingerprint($this->identity['public_key']))) || !is_int($d['time'] ?? null) ||
            abs(time()-$d['time'])>300 || !is_int($d['expires'] ?? null) || $d['expires']<=time() || $d['expires']>time()+1200 ||
            !is_string($d['pub'] ?? null) || openssl_verify(substr($packet,0,6+$length),substr($packet,6+$length),self::publicKey($d['pub']),OPENSSL_ALGO_SHA256)!==1) {
            throw new \InvalidArgumentException('Invalid or expired signed request.');
        }
        $this->store->db->beginTransaction();
        try {
            // Shares the node lock with browser requests; parallel acceptance and worker retries cannot race.
            $this->store->query('SELECT id FROM plugin_icct_chat_node WHERE id=1 FOR UPDATE');
            $r=$this->store->query('SELECT * FROM plugin_icct_chat_requests WHERE request_id=? FOR UPDATE',[$d['id']])->fetch();
            if (!$r && ($d['type'] ?? '')==='request') $this->incoming($d,$source);
            elseif ($r) {
                if ($r['direction']==='out' && $r['node_id']==='' && $r['status']==='pending') {
                    if (!in_array($d['type'],['accept','reject'],true) || $source!==self::endpoint($r['address'],(int)$r['port'])) {
                        throw new \InvalidArgumentException('Unexpected pairing reply.');
                    }
                    if ($this->store->query('SELECT node_id FROM plugin_icct_chat_peers WHERE node_id=? AND enabled=1',[$d['from']])->fetch()) {
                        throw new \InvalidArgumentException('This server is already connected.');
                    }
                    $r['node_id']=$d['from'];
                    $r['fingerprint']=self::fingerprint($d['pub']);
                    $r['name']=$d['name'] ?? $r['address'];
                    if (!is_string($r['name']) || $r['name']==='' || strlen($r['name'])>100) throw new \InvalidArgumentException('Invalid server name.');
                    $this->store->query('UPDATE plugin_icct_chat_requests SET node_id=?,fingerprint=?,name=? WHERE request_id=?',[$r['node_id'],$r['fingerprint'],$r['name'],$r['request_id']]);
                }
                $this->transition($r,$d);
            }
            $this->store->db->commit();
        } catch (\Throwable $e) { $this->store->db->rollBack(); throw $e; }
    }
    private function incoming(array $d, string $source): void
    {
        if (!is_string($d['name'] ?? null) || $d['name']==='' || strlen($d['name'])>100 || !is_string($d['eph'] ?? null)) throw new \InvalidArgumentException('Invalid requesting server.');
        self::publicKey($d['eph']);
        $parts=strrpos($source,':');
        if ($parts===false) throw new \InvalidArgumentException('Missing return address.');
        $address=trim(substr($source,0,$parts),'[]'); $port=(int)substr($source,$parts+1); self::endpoint($address,$port);
        if ($this->store->query('SELECT node_id FROM plugin_icct_chat_peers WHERE node_id=? AND enabled=1',[$d['from']])->fetch()) return;
        if ($this->store->query("SELECT request_id FROM plugin_icct_chat_requests WHERE node_id=? AND expires_at>? AND status IN ('pending','accepting','confirming')",[$d['from'],time()])->fetch()) return;
        if ((int)$this->store->query('SELECT COUNT(*) FROM plugin_icct_chat_requests WHERE created_at>?',[time()-3600])->fetchColumn()>=100) return;
        $this->store->query("INSERT INTO plugin_icct_chat_requests
            (request_id,direction,node_id,name,address,port,fingerprint,remote_public,local_private,remote_ephemeral,status,expires_at,created_at)
            VALUES(?,'in',?,?,?,?,?,?,'',?,'pending',?,?)",[$d['id'],$d['from'],$d['name'],$address,$port,
                self::fingerprint($d['pub']),$d['pub'],$d['eph'],$d['expires'],time()]);
    }
    private function transition(array $r, array $d): void
    {
        if ($r['node_id']!==$d['from'] || !hash_equals($r['fingerprint'],self::fingerprint($d['pub'])) ||
            (int)$r['expires_at']!==$d['expires'] || (int)$r['expires_at']<=time()) throw new \InvalidArgumentException('Request identity mismatch.');
        $type=$d['type'] ?? '';
        if ($r['direction']==='out' && $r['status']==='pending' && $type==='accept') {
            if (!is_string($d['eph'] ?? null)) throw new \InvalidArgumentException('Missing key agreement.');
            $key=$this->derive($r,$r['local_private'],$d['eph']);
            $this->store->query("UPDATE plugin_icct_chat_requests SET status='confirming',remote_public=?,remote_ephemeral=?,derived_key=?,next_attempt=0 WHERE request_id=?",
                [$d['pub'],$d['eph'],$key,$r['request_id']]);
        } elseif ($r['direction']==='out' && $r['status']==='pending' && $type==='reject') {
            $this->store->query("UPDATE plugin_icct_chat_requests SET status='rejected',local_private='' WHERE request_id=?",[$r['request_id']]);
        } elseif (($r['direction']==='in' && $type==='confirm' && in_array($r['status'],['accepting','accepted'],true)) ||
                  ($r['direction']==='out' && $type==='ready' && $r['status']==='confirming')) {
            $expected=hash_hmac('sha256',$type.'|'.$r['request_id'],hex2bin($r['derived_key']));
            if (!is_string($d['proof'] ?? null) || !hash_equals($expected,$d['proof'])) throw new \InvalidArgumentException('Key confirmation failed.');
            if ($r['status']!=='accepted') {
                $this->store->savePeer(['node_id'=>$r['node_id'],'name'=>$r['name'],'address'=>$r['address'],'port'=>$r['port'],'key'=>$r['derived_key']]);
                $this->store->query("UPDATE plugin_icct_chat_requests SET status='accepted',local_private='',next_attempt=0 WHERE request_id=?",[$r['request_id']]);
            } elseif ($r['direction']==='in') {
                // A lost ready packet is retried, but a previously accepted request never re-enables a disabled peer.
                $this->store->query('UPDATE plugin_icct_chat_requests SET next_attempt=0 WHERE request_id=?',[$r['request_id']]);
            }
        }
    }
    /** Only bounded, explicitly initiated/accepted requests produce network responses. */
    public function outgoing(): array
    {
        $this->store->query('DELETE FROM plugin_icct_chat_requests WHERE expires_at<?',[time()-604800]);
        $this->store->query("UPDATE plugin_icct_chat_requests SET status='expired',local_private='',derived_key=''
            WHERE expires_at<=? AND status IN ('pending','accepting','confirming')",[time()]);
        $rows=$this->store->query("SELECT * FROM plugin_icct_chat_requests WHERE expires_at>? AND next_attempt<=? AND
            ((direction='out' AND status IN ('pending','confirming')) OR (direction='in' AND status IN ('accepting','accepted','rejected')))
            ORDER BY next_attempt,created_at LIMIT 4",[time(),time()])->fetchAll();
        $packets=[];
        foreach ($rows as $r) {
            $type=$r['direction']==='out' ? ($r['status']==='pending'?'request':'confirm') :
                ($r['status']==='accepting'?'accept':($r['status']==='accepted'?'ready':'reject'));
            $packets[]=['address'=>self::endpoint($r['address'],(int)$r['port']),'packet'=>$this->encode($r,$type)];
            $delay=min(30,2 ** min(5,(int)$r['attempts']+1));
            $this->store->query('UPDATE plugin_icct_chat_requests SET attempts=attempts+1,next_attempt=? WHERE request_id=?',[time()+$delay,$r['request_id']]);
        }
        return $packets;
    }
}
