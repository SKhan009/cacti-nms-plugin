<?php
namespace IcctChat;
require_once __DIR__.'/Store.php';

/** Durable, bounded sliding-window transfer. Datagram size remains below the path MTU. */
final class Transfer
{
    private Store $store;
    private int $cleanup=0;
    public function __construct(Store $store) { $this->store=$store; }
    public function prepare(string $peer, array $message, array $data): bool
    {
        if ($this->store->query("SELECT message_id FROM plugin_icct_chat_transfers WHERE node_id=? AND message_id=? AND direction='out'",[$peer,$message['message_id']])->fetch()) return false;
        $payload=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if (strlen($payload)>Protocol::MAX_TRANSFER) throw new \InvalidArgumentException('Transfer exceeds server capacity.');
        $this->store->query("INSERT INTO plugin_icct_chat_transfers(node_id,message_id,direction,size,digest,parts,payload,created_at) VALUES(?,?,'out',?,?,?,?,?)",
            [$peer,$message['message_id'],strlen($payload),hash('sha256',$payload),(int)ceil(strlen($payload)/Protocol::CHUNK_SIZE),$payload,time()]);
        return true;
    }
    public function outgoing(string $peer): array
    {
        if ($this->cleanup<time()) {
            $this->cleanup=time()+60;
            $this->store->query("DELETE t FROM plugin_icct_chat_transfers t LEFT JOIN plugin_icct_chat_messages m ON t.message_id=m.message_id AND m.source_node=?
                WHERE (t.direction='in' AND t.created_at<?) OR (t.direction='out' AND (m.status<>'queued' OR m.seq IS NULL))",[$this->store->node()['node_id'],time()-86400]);
            $this->store->query("DELETE c FROM plugin_icct_chat_chunks c LEFT JOIN plugin_icct_chat_transfers t ON t.node_id=c.node_id AND t.message_id=c.message_id AND t.direction='in' WHERE t.message_id IS NULL");
        }
        $r=$this->store->query("SELECT node_id,message_id,size,digest,parts,progress,attempts FROM plugin_icct_chat_transfers
            WHERE node_id=? AND direction='out' AND next_attempt<=? ORDER BY next_attempt,created_at LIMIT 1",[$peer,microtime(true)])->fetch();
        if (!$r) return [];
        $first=(int)$r['progress'];
        $bytes=$this->store->query("SELECT SUBSTRING(payload,?,?) FROM plugin_icct_chat_transfers WHERE node_id=? AND message_id=? AND direction='out'",
            [$first*Protocol::CHUNK_SIZE+1,8*Protocol::CHUNK_SIZE,$peer,$r['message_id']])->fetchColumn();
        $packets=[];
        foreach(str_split($bytes,Protocol::CHUNK_SIZE) as $i=>$part) $packets[]=['type'=>'chunk','id'=>$r['message_id'],'size'=>(int)$r['size'],'hash'=>$r['digest'],
            'part'=>$first+$i,'data'=>base64_encode($part)];
        $delay=min(30,0.3*(2**min(7,(int)$r['attempts'])));
        $this->store->query("UPDATE plugin_icct_chat_transfers SET next_attempt=?,attempts=attempts+1 WHERE node_id=? AND message_id=? AND direction='out'",
            [microtime(true)+$delay,$peer,$r['message_id']]);
        return $packets;
    }
    public function acknowledge(string $peer, array $d): void
    {
        if (!Protocol::validId($d['id'] ?? null) || !is_int($d['next'] ?? null) || $d['next']<0) throw new \InvalidArgumentException('Invalid chunk acknowledgement.');
        $this->store->query("UPDATE plugin_icct_chat_transfers SET progress=LEAST(?,parts-1),next_attempt=0,attempts=0
            WHERE node_id=? AND message_id=? AND direction='out' AND progress<? AND parts>=?",[$d['next'],$peer,$d['id'],$d['next'],$d['next']]);
    }
    public function receive(string $peer, array $d): array
    {
        if (!Protocol::validId($d['id'] ?? null) || !is_int($d['size'] ?? null) || $d['size']<1 || $d['size']>Protocol::MAX_TRANSFER ||
            !is_int($d['part'] ?? null) || $d['part']<0 || $d['part']>=(int)ceil($d['size']/Protocol::CHUNK_SIZE) ||
            !is_string($d['hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$d['hash']) || !is_string($d['data'] ?? null)) throw new \InvalidArgumentException('Invalid transfer chunk.');
        $bytes=base64_decode($d['data'],true);$expected=min(Protocol::CHUNK_SIZE,$d['size']-$d['part']*Protocol::CHUNK_SIZE);
        if ($bytes===false || strlen($bytes)!==$expected) throw new \InvalidArgumentException('Invalid chunk length.');
        $existing=$this->store->query('SELECT read_at,transfer_digest FROM plugin_icct_chat_messages WHERE source_node=? AND message_id=?',[$peer,$d['id']])->fetch();
        if ($existing && $existing['transfer_digest']!=='') {
            if (!hash_equals($existing['transfer_digest'],$d['hash'])) throw new \InvalidArgumentException('Conflicting completed transfer.');
            return ['type'=>'ack','id'=>$d['id'],'ok'=>true,'read'=>(int)$existing['read_at']>0];
        }
        $db=$this->store->db;$db->beginTransaction();
        try {
            $this->store->query('SELECT id FROM plugin_icct_chat_node WHERE id=1 FOR UPDATE');
            $r=$this->store->query("SELECT * FROM plugin_icct_chat_transfers WHERE node_id=? AND message_id=? AND direction='in'",[$peer,$d['id']])->fetch();
            if (!$r) {
                $quota=$this->store->query("SELECT COUNT(*) AS total,COALESCE(SUM(size),0) AS bytes FROM plugin_icct_chat_transfers WHERE direction='in'")->fetch();
                if ((int)$quota['total']>=64 || (int)$quota['bytes']+$d['size']>128*1024*1024) throw new \InvalidArgumentException('Incoming transfer queue full.');
                $this->store->query("INSERT INTO plugin_icct_chat_transfers(node_id,message_id,direction,size,digest,parts,created_at) VALUES(?,?,'in',?,?,?,?)",
                    [$peer,$d['id'],$d['size'],$d['hash'],(int)ceil($d['size']/Protocol::CHUNK_SIZE),time()]);
                $r=['size'=>$d['size'],'digest'=>$d['hash'],'parts'=>(int)ceil($d['size']/Protocol::CHUNK_SIZE),'progress'=>0];
            }
            if ((int)$r['size']!==$d['size'] || $r['digest']!==$d['hash']) throw new \InvalidArgumentException('Conflicting transfer manifest.');
            $old=$this->store->query('SELECT content FROM plugin_icct_chat_chunks WHERE node_id=? AND message_id=? AND part=?',[$peer,$d['id'],$d['part']])->fetchColumn();
            if ($old!==false && $old!==$bytes) throw new \InvalidArgumentException('Conflicting duplicate chunk.');
            $this->store->query('INSERT IGNORE INTO plugin_icct_chat_chunks(node_id,message_id,part,content) VALUES(?,?,?,?)',[$peer,$d['id'],$d['part'],$bytes]);
            $next=(int)$r['progress'];
            $rows=$this->store->query('SELECT part FROM plugin_icct_chat_chunks WHERE node_id=? AND message_id=? AND part>=? ORDER BY part',[$peer,$d['id'],$next]);
            while($row=$rows->fetch()) { if ((int)$row['part']!==$next) break;$next++; }
            $this->store->query("UPDATE plugin_icct_chat_transfers SET progress=? WHERE node_id=? AND message_id=? AND direction='in'",[$next,$peer,$d['id']]);
            $db->commit();
        } catch (\Throwable $e) { $db->rollBack();throw $e; }
        if ($next<(int)$r['parts']) return ['type'=>'chunk_ack','id'=>$d['id'],'next'=>$next];
        $payload='';$rows=$this->store->query('SELECT content FROM plugin_icct_chat_chunks WHERE node_id=? AND message_id=? ORDER BY part',[$peer,$d['id']]);
        while($row=$rows->fetch())$payload.=$row['content'];
        if (!hash_equals($d['hash'],hash('sha256',$payload))) throw new \InvalidArgumentException('Transfer integrity check failed.');
        $message=json_decode($payload,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($message) || ($message['id'] ?? '')!==$d['id'] || ($message['type'] ?? '')!=='message') throw new \InvalidArgumentException('Invalid message envelope.');
        $ack=$this->store->receive($peer,$message);
        if ($ack['ok']) $this->store->query('UPDATE plugin_icct_chat_messages SET transfer_digest=? WHERE source_node=? AND message_id=?',[$d['hash'],$peer,$d['id']]);
        $this->store->query('DELETE FROM plugin_icct_chat_chunks WHERE node_id=? AND message_id=?',[$peer,$d['id']]);
        $this->store->query("DELETE FROM plugin_icct_chat_transfers WHERE node_id=? AND message_id=? AND direction='in'",[$peer,$d['id']]);
        return $ack;
    }
}
