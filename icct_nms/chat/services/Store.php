<?php
namespace IcctChat;
require_once __DIR__ . '/Protocol.php';

final class Store
{
    public \PDO $db;
    public function __construct(\PDO $db) { $this->db = $db; }
    public function query(string $sql, array $values = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
    public function install(string $name): void
    {
        foreach (explode(';', file_get_contents(__DIR__ . '/../database/schema.sql')) as $sql) {
            if (trim($sql) !== '') $this->db->exec($sql);
        }
        // Idempotent upgrade of existing local chat databases.
        foreach (['read_at'=>'BIGINT UNSIGNED','receipt_pending'=>'TINYINT','receipt_due'=>'BIGINT UNSIGNED','retry_until'=>'BIGINT UNSIGNED','last_retry'=>'BIGINT UNSIGNED'] as $column=>$type) {
            if (!$this->query("SHOW COLUMNS FROM plugin_icct_chat_messages LIKE '$column'")->fetch()) $this->db->exec("ALTER TABLE plugin_icct_chat_messages ADD $column $type NOT NULL DEFAULT 0");
        }
        if (!$this->query("SHOW COLUMNS FROM plugin_icct_chat_messages LIKE 'transfer_digest'")->fetch()) $this->db->exec("ALTER TABLE plugin_icct_chat_messages ADD transfer_digest CHAR(64) NOT NULL DEFAULT ''");
        $bodyColumn=$this->query("SHOW COLUMNS FROM plugin_icct_chat_messages LIKE 'body'")->fetch();
        if ($bodyColumn['Type']!=='longtext') $this->db->exec('ALTER TABLE plugin_icct_chat_messages MODIFY body LONGTEXT NOT NULL');
        $this->query('UPDATE plugin_icct_chat_messages SET retry_until=created_at+86400 WHERE retry_until=0');
        $this->query('INSERT IGNORE INTO plugin_icct_chat_node(id,node_id,name) VALUES(1,?,?)', [Protocol::id(), $name]);
        require_once __DIR__ . '/Pairing.php';
        Pairing::initialize($this);
    }
    public function node(): array
    {
        $node = $this->query('SELECT * FROM plugin_icct_chat_node WHERE id=1')->fetch();
        if (!$node) throw new \RuntimeException('Chat has not been installed on this server.');
        return $node;
    }
    public function users(int $after = 0, int $limit = 10000): array
    {
        $limit = max(1, min(10000, $limit));
        return $this->query("SELECT id,username,COALESCE(full_name,'') AS full_name FROM user_auth u
            WHERE enabled='on' AND id>? AND username<>'guest' AND NOT EXISTS
            (SELECT 1 FROM settings s WHERE s.name='guest_user' AND
                (CONVERT(s.value USING utf8mb4) COLLATE utf8mb4_unicode_ci=CONVERT(u.username USING utf8mb4) COLLATE utf8mb4_unicode_ci OR
                 CONVERT(s.value USING utf8mb4) COLLATE utf8mb4_unicode_ci=CAST(u.id AS CHAR)))
            AND EXISTS (SELECT 1 FROM plugin_realms pr WHERE pr.plugin='icct_nms' AND pr.file='chat.php' AND
                (EXISTS (SELECT 1 FROM user_auth_realm ur WHERE ur.user_id=u.id AND ur.realm_id=pr.id+100) OR
                 EXISTS (SELECT 1 FROM user_auth_group_members gm JOIN user_auth_group g ON g.id=gm.group_id
                    JOIN user_auth_group_realm gr ON gr.group_id=g.id
                    WHERE gm.user_id=u.id AND g.enabled='on' AND gr.realm_id=pr.id+100)))
            ORDER BY id LIMIT $limit", [$after])->fetchAll();
    }
    public function user(int $id): array
    {
        $users = $this->users(max(0, $id - 1), 1);
        if (!$users || (int)$users[0]['id'] !== $id) throw new \InvalidArgumentException('Recipient or account is unavailable.');
        return $users[0];
    }
    public function peers(bool $secrets = false): array
    {
        $columns = $secrets ? '*' : 'node_id,name,address,port,enabled,last_seen,directory_updated';
        return $this->query("SELECT $columns FROM plugin_icct_chat_peers ORDER BY name,node_id")->fetchAll();
    }
    public function savePeer(array $input): void
    {
        $id = $input['node_id'] ?? '';
        $name = trim($input['name'] ?? '');
        $ip = $input['address'] ?? '';
        $port = filter_var($input['port'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
        $key = $input['key'] ?? '';
        if (!Protocol::validId($id) || $id === $this->node()['node_id'] || $name === '' || strlen($name) > 100 ||
            !filter_var($ip, FILTER_VALIDATE_IP) || !$port || !preg_match('/^[a-fA-F0-9]{64}$/D', $key)) {
            throw new \InvalidArgumentException('Use a different server ID, a name, an IP address, port 1024–65535 and a 64-character hexadecimal key.');
        }
        if ($this->query('SELECT COUNT(*) FROM plugin_icct_chat_peers WHERE node_id<>? AND shared_key=?', [$id,strtolower($key)])->fetchColumn()) {
            throw new \InvalidArgumentException('Generate a different pairing key for each server connection.');
        }
        $this->query('INSERT INTO plugin_icct_chat_peers(node_id,name,address,port,shared_key) VALUES(?,?,?,?,?)
            ON DUPLICATE KEY UPDATE name=VALUES(name),address=VALUES(address),port=VALUES(port),shared_key=VALUES(shared_key),
            enabled=1,directory_due=0,directory_cursor=0,directory_id=\'\',last_seen=0', [$id,$name,$ip,$port,strtolower($key)]);
    }
    public function enqueue(int $sender, string $node, int $recipient, string $body, string $id, ?array $attachment = null): string
    {
        $attachment=$this->validateAttachment($attachment);
        if (!$attachment || $body!=='') Protocol::text($body);
        $this->validateEnvelope($body,$attachment);
        if (!Protocol::validId($id) || !Protocol::validId($node)) throw new \InvalidArgumentException('Invalid message or server ID.');
        $source = $this->user($sender);
        $local = $this->node()['node_id'];
        if ($node === $local) {
            $target = $this->user($recipient);
        } else {
            $target = $this->query('SELECT u.username FROM plugin_icct_chat_users u JOIN plugin_icct_chat_peers p USING(node_id)
                WHERE u.node_id=? AND u.user_id=? AND p.enabled=1', [$node,$recipient])->fetch();
            if (!$target) throw new \InvalidArgumentException('Choose an available user on a paired server.');
        }
        $this->db->beginTransaction();
        try {
            // Serialize admission, including simultaneous browser tabs; limit retained queued work.
            $this->query('SELECT id FROM plugin_icct_chat_node WHERE id=1 FOR UPDATE');
            $existing = $this->query('SELECT * FROM plugin_icct_chat_messages WHERE source_node=? AND message_id=?', [$local,$id])->fetch();
            if ($existing) {
                if ((int)$existing['source_user'] !== $sender || $existing['target_node'] !== $node ||
                    (int)$existing['target_user'] !== $recipient || $existing['body'] !== $body || !$this->sameAttachment((int)$existing['seq'],$attachment)) {
                    throw new \InvalidArgumentException('Message ID already used.');
                }
                $this->db->commit();
                return $id;
            }
            $count = $this->query('SELECT COUNT(*) FROM plugin_icct_chat_messages WHERE source_node=? AND source_user=? AND created_at>?', [$local,$sender,time()-60])->fetchColumn();
            $queued = $this->query("SELECT COUNT(*) FROM plugin_icct_chat_messages WHERE status='queued'")->fetchColumn();
            if ($count >= 30 || $queued >= 10000) throw new \InvalidArgumentException('Chat queue is busy. Wait a minute before sending again.');
            $this->query('INSERT INTO plugin_icct_chat_messages
                (message_id,source_node,source_user,source_name,target_node,target_user,target_name,body,status,created_at,received_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)', [$id,$local,$sender,$source['username'],$node,$recipient,$target['username'],$body,
                    $node === $local ? 'delivered' : 'queued',time(),time()]);
            $seq=(int)$this->db->lastInsertId();$this->saveAttachment($seq,$attachment);
            $this->query('UPDATE plugin_icct_chat_messages SET retry_until=? WHERE seq=?',[time()+86400,$seq]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return $id;
    }
    public function messages(int $user, string $peer, int $other, int $before = 0): array
    {
        $local = $this->node()['node_id'];
        return array_reverse($this->query('SELECT seq,message_id,source_node,source_user,source_name,target_node,target_user,
            target_name,body,status,created_at,received_at,error,read_at,attempts,next_attempt,
            (SELECT FLOOR(t.progress*100/t.parts) FROM plugin_icct_chat_transfers t WHERE t.direction=\'out\' AND t.message_id=plugin_icct_chat_messages.message_id AND t.node_id=target_node) AS transfer_progress,
            (SELECT filename FROM plugin_icct_chat_attachments a WHERE a.message_seq=seq) AS attachment_name,
            (SELECT size FROM plugin_icct_chat_attachments a WHERE a.message_seq=seq) AS attachment_size FROM plugin_icct_chat_messages WHERE
            ((source_node=? AND source_user=? AND target_node=? AND target_user=?) OR
             (target_node=? AND target_user=? AND source_node=? AND source_user=?)) AND (?=0 OR seq<?)
            ORDER BY seq DESC LIMIT 100', [$local,$user,$peer,$other,$local,$user,$peer,$other,$before,$before])->fetchAll());
    }
    public function conversations(int $user): array
    {
        $local = $this->node()['node_id'];
        return $this->query('SELECT m.source_node,m.source_user,m.source_name,m.target_node,m.target_user,m.target_name,
            m.seq AS last_seq,LEFT(m.body,240) AS body,m.created_at,m.status,
            (SELECT filename FROM plugin_icct_chat_attachments a WHERE a.message_seq=m.seq) AS attachment_name FROM plugin_icct_chat_messages m JOIN
            (SELECT MAX(seq) AS last_seq FROM plugin_icct_chat_messages
             WHERE (source_node=? AND source_user=?) OR (target_node=? AND target_user=?)
             GROUP BY source_node,source_user,source_name,target_node,target_user,target_name
             ORDER BY last_seq DESC LIMIT 100) recent ON recent.last_seq=m.seq ORDER BY m.seq DESC',
            [$local,$user,$local,$user])->fetchAll();
    }
    public function unreadConversations(int $user): array
    {
        return $this->query('SELECT source_node AS node,source_user AS user,COUNT(*) AS count
            FROM plugin_icct_chat_messages WHERE target_node=? AND target_user=? AND read_at=0
            GROUP BY source_node,source_user', [$this->node()['node_id'],$user])->fetchAll();
    }
    private function validateAttachment(?array $file): ?array
    {
        if ($file===null) return null;
        if (!is_string($file['name'] ?? null) || !is_string($file['data'] ?? null) || !preg_match('//u',$file['name']) ||
            $file['name']==='' || strlen($file['name'])>240 || preg_match('/[\x00-\x1f\x7f\/\\\\]/',$file['name']) || strlen($file['data'])>Protocol::MAX_FILE) {
            throw new \InvalidArgumentException('Invalid attachment or file exceeds 8 MiB.');
        }
        return ['name'=>$file['name'],'data'=>$file['data']];
    }
    private function validateEnvelope(string $body, ?array $file): void
    {
        if (strlen($body)+($file?strlen($file['data'])*4/3:0)>Protocol::MAX_TRANSFER-4096) {
            throw new \InvalidArgumentException('Message exceeds this server’s transfer capacity. Send the content as a smaller file.');
        }
    }
    private function sameAttachment(int $seq, ?array $file): bool
    {
        $row=$this->query('SELECT filename,sha256 FROM plugin_icct_chat_attachments WHERE message_seq=?',[$seq])->fetch();
        return $file ? $row && $row['filename']===$file['name'] && hash_equals($row['sha256'],hash('sha256',$file['data'])) : !$row;
    }
    private function saveAttachment(int $seq, ?array $file): void
    {
        if ($file) $this->query('INSERT INTO plugin_icct_chat_attachments(message_seq,filename,size,sha256,content) VALUES(?,?,?,?,?)',
            [$seq,$file['name'],strlen($file['data']),hash('sha256',$file['data']),$file['data']]);
    }
    public function download(int $user, int $seq): array
    {
        $this->user($user);$local=$this->node()['node_id'];
        $row=$this->query('SELECT a.* FROM plugin_icct_chat_attachments a JOIN plugin_icct_chat_messages m ON m.seq=a.message_seq
            WHERE m.seq=? AND ((m.source_node=? AND m.source_user=?) OR (m.target_node=? AND m.target_user=?))',[$seq,$local,$user,$local,$user])->fetch();
        if (!$row) throw new \InvalidArgumentException('Attachment unavailable.');
        return $row;
    }
    public function outgoingData(array $message): array
    {
        $data=['type'=>'message','id'=>$message['message_id'],'from'=>(int)$message['source_user'],'name'=>$message['source_name'],
            'to'=>(int)$message['target_user'],'body'=>$message['body']];
        $file=$this->query('SELECT filename,content FROM plugin_icct_chat_attachments WHERE message_seq=?',[$message['seq']])->fetch();
        if ($file) $data['attachment']=['name'=>$file['filename'],'data'=>base64_encode($file['content'])];
        return $data;
    }
    /** Returns an acknowledgement only after message and attachment commit together. */
    public function receive(string $peer, array $data): array
    {
        $id=$data['id'] ?? null;
        if (!Protocol::validId($id) || !is_int($data['from'] ?? null) || !is_int($data['to'] ?? null) ||
            $data['from']<1 || $data['to']<1 || $data['from']>16777215 || $data['to']>16777215 || !Protocol::username($data['name'] ?? null)) {
            throw new \InvalidArgumentException('Invalid message.');
        }
        $file=null;
        if (isset($data['attachment'])) {
            if (!is_array($data['attachment']) || !is_string($data['attachment']['data'] ?? null)) throw new \InvalidArgumentException('Invalid attachment.');
            $decoded=base64_decode($data['attachment']['data'],true);
            if ($decoded===false) throw new \InvalidArgumentException('Invalid attachment encoding.');
            $file=$this->validateAttachment(['name'=>$data['attachment']['name'] ?? null,'data'=>$decoded]);
        }
        $body=$data['body'] ?? null;
        if (!$file || $body!=='') Protocol::text($body);
        $this->validateEnvelope($body,$file);
        $ack=['type'=>'ack','id'=>$id,'ok'=>true,'read'=>false];
        $existing=$this->query('SELECT seq,source_user,target_user,body,read_at FROM plugin_icct_chat_messages WHERE source_node=? AND message_id=?',[$peer,$id])->fetch();
        if ($existing) {
            if ((int)$existing['source_user']!==$data['from'] || (int)$existing['target_user']!==$data['to'] || $existing['body']!==$body || !$this->sameAttachment((int)$existing['seq'],$file)) throw new \InvalidArgumentException('Conflicting duplicate.');
            $ack['read']=(int)$existing['read_at']>0;return $ack;
        }
        try { $target=$this->user($data['to']); } catch (\InvalidArgumentException $e) { return ['type'=>'ack','id'=>$id,'ok'=>false]; }
        $this->db->beginTransaction();
        try {
            $this->query('INSERT INTO plugin_icct_chat_messages(message_id,source_node,source_user,source_name,target_node,target_user,target_name,body,status,created_at,received_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$peer,$data['from'],$data['name'],$this->node()['node_id'],$data['to'],$target['username'],$body,'delivered',time(),time()]);
            $this->saveAttachment((int)$this->db->lastInsertId(),$file);$this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack();throw $e; }
        return $ack;
    }
    public function acknowledge(string $peer, array $data): void
    {
        if (!Protocol::validId($data['id'] ?? null) || !is_bool($data['ok'] ?? null) || (isset($data['read']) && !is_bool($data['read']))) throw new \InvalidArgumentException('Invalid acknowledgement.');
        $read=!empty($data['read']) && $data['ok'];
        $this->query("UPDATE plugin_icct_chat_messages SET status=?,error=?,read_at=IF(read_at=0,?,read_at) WHERE source_node=? AND target_node=? AND message_id=? AND (status IN ('queued','failed') OR ?)",
            [$data['ok']?'delivered':'failed',$data['ok']?'':'Recipient is no longer available.',$read?time():0,$this->node()['node_id'],$peer,$data['id'],$data['ok']?1:0]);
        $this->query("DELETE FROM plugin_icct_chat_transfers WHERE node_id=? AND message_id=? AND direction='out'",[$peer,$data['id']]);
    }
    public function retry(int $user, string $id): void
    {
        $this->user($user);
        $this->query("UPDATE plugin_icct_chat_messages SET status='queued',attempts=0,next_attempt=0,error='',retry_until=?,last_retry=?
            WHERE source_node=? AND source_user=? AND message_id=? AND status IN ('queued','failed') AND last_retry<?",
            [time()+86400,time(),$this->node()['node_id'],$user,$id,time()-5]);
        if (!$this->query('SELECT ROW_COUNT()')->fetchColumn()) throw new \InvalidArgumentException('Cannot retry this message yet.');
        $this->query("UPDATE plugin_icct_chat_transfers SET next_attempt=0,attempts=0 WHERE message_id=? AND direction='out'",[$id]);
    }
    public function markRead(int $user, string $peer, int $other, array $sequences): void
    {
        $this->user($user);
        if (count($sequences)>100 || !Protocol::validId($peer)) throw new \InvalidArgumentException('Invalid read receipt.');
        $ids=array_values(array_filter(array_map('intval',$sequences),static fn($id)=>$id>0));if (!$ids) return;
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $this->query("UPDATE plugin_icct_chat_messages SET read_at=?,receipt_pending=IF(source_node=target_node,0,1),receipt_due=0
            WHERE target_node=? AND target_user=? AND source_node=? AND source_user=? AND read_at=0 AND seq IN ($marks)",
            array_merge([time(),$this->node()['node_id'],$user,$peer,$other],$ids));
    }
    public function readReceipt(string $peer, array $data): array
    {
        if (!Protocol::validId($data['id'] ?? null) || !is_int($data['reader'] ?? null)) throw new \InvalidArgumentException('Invalid read receipt.');
        $this->query("UPDATE plugin_icct_chat_messages SET read_at=IF(read_at=0,?,read_at),status='delivered',error=''
            WHERE source_node=? AND target_node=? AND target_user=? AND message_id=?",[time(),$this->node()['node_id'],$peer,$data['reader'],$data['id']]);
        return ['type'=>'read_ack','id'=>$data['id'],'reader'=>$data['reader']];
    }
    public function readAcknowledgement(string $peer, array $data): void
    {
        if (!Protocol::validId($data['id'] ?? null) || !is_int($data['reader'] ?? null)) throw new \InvalidArgumentException('Invalid receipt acknowledgement.');
        $this->query('UPDATE plugin_icct_chat_messages SET receipt_pending=0 WHERE source_node=? AND target_node=? AND target_user=? AND message_id=?',
            [$peer,$this->node()['node_id'],$data['reader'],$data['id']]);
    }
}
