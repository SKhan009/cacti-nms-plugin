<?php
namespace IcctChat;
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Pairing.php';
require_once __DIR__ . '/Transfer.php';

final class Worker
{
    private Store $store;
    private array $node;
    private array $sockets = [];
    private array $peers = [];
    private array $sent = [];
    private array $incoming = [];
    private int $refresh = 0;
    private Pairing $pairing;
    private Transfer $transfer;
    private int $pairingSent = 0;
    public function __construct(Store $store)
    {
        $this->store = $store;
        $this->node = $store->node();
        $this->pairing = new Pairing($store);
        $this->transfer = new Transfer($store);
        $ip = $this->node['bind_address'];
        $addresses = in_array($ip, ['0.0.0.0', '::'], true) ? ['0.0.0.0', '::'] : [$ip];
        foreach ($addresses as $address) {
            $ipv6 = strpos($address, ':') !== false;
            $endpoint = ($ipv6 ? "[$address]" : $address) . ':' . $this->node['port'];
            $context = stream_context_create(['socket'=>['ipv6_v6only'=>true]]);
            $socket = @stream_socket_server('udp://' . $endpoint, $errno, $error, STREAM_SERVER_BIND, $context);
            if (!$socket) {
                if ($address !== $ip) continue;
                throw new \RuntimeException('Could not bind chat listener on ' . $endpoint);
            }
            stream_set_blocking($socket, false);
            $this->sockets[(int)$ipv6] = $socket;
        }
    }
    public function close(): void {
        foreach ($this->sockets as $socket) fclose($socket);
        $this->sockets = [];
    }
    private function datagram(string $packet, string $endpoint): void {
        $socket = $this->sockets[(int)($endpoint[0]==='[')] ?? null;
        if ($socket) stream_socket_sendto($socket, $packet, 0, $endpoint);
    }
    private function send(array $peer, array $data): void
    {
        $packet = Protocol::encode($this->node['node_id'], $peer['node_id'], hex2bin($peer['shared_key']), $data);
        $ip = $peer['address'];
        $endpoint = (strpos($ip, ':') !== false ? "[$ip]" : $ip) . ':' . $peer['port'];
        // Always reply to the administratively configured endpoint, never an untrusted source address.
        $this->datagram($packet,$endpoint);
    }
    private function receivePackets($socket, int $now): void {
        for ($i=0; $i<64; $i++) {
            $packet = @stream_socket_recvfrom($socket, Protocol::MAX_PACKET + 1, 0, $source);
            if ($packet === false || $packet === '') break;
            try {
                if (substr($packet,0,4)==='ICP1') {
                    if (($this->incoming['pairing'][0] ?? 0)!==$now) $this->incoming['pairing']=[$now,0];
                    if (++$this->incoming['pairing'][1]<=5) $this->pairing->receive($packet,$source);
                    continue;
                }
                $id = Protocol::sender($packet);
                if (!isset($this->peers[$id])) continue;
                $peer = $this->peers[$id];
                $data = Protocol::decode($packet, $this->node['node_id'], hex2bin($peer['shared_key']));
                if (($this->incoming[$id][0] ?? 0) !== $now) $this->incoming[$id] = [$now,0];
                if (++$this->incoming[$id][1] > 200) continue;
                $this->handle($peer, $data);
                $this->store->query('UPDATE plugin_icct_chat_peers SET last_seen=? WHERE node_id=?', [$now,$id]);
            } catch (\InvalidArgumentException | \JsonException $e) {
                // Discard malformed, forged, replayed or misdirected packets without reflecting traffic.
            }
        }
    }
    public function tick(): void
    {
        $now = time();
        if ($now >= $this->refresh) {
            $this->peers = [];
            foreach ($this->store->peers(true) as $peer) if ($peer['enabled']) $this->peers[$peer['node_id']] = $peer;
            $this->store->query('UPDATE plugin_icct_chat_node SET heartbeat=? WHERE id=1', [$now]);
            $this->refresh = $now + 2;
        }
        foreach ($this->sockets as $socket) {
            $this->receivePackets($socket,$now);
        }
        if ($this->pairingSent<$now) {
            $this->pairingSent=$now;
            foreach ($this->pairing->outgoing() as $out) $this->datagram($out['packet'],$out['address']);
        }
        foreach ($this->peers as $id => $peer) {
            foreach ($this->transfer->outgoing($id) as $packet) $this->send($peer,$packet);
            if (($this->sent[$id] ?? 0) >= $now) continue;
            $this->sent[$id] = $now;
            $this->store->query("UPDATE plugin_icct_chat_messages SET status='failed',error='Delivery unconfirmed after 24 hours.'
                WHERE source_node=? AND target_node=? AND status='queued' AND retry_until<?", [$this->node['node_id'],$id,$now]);
            $message = $this->store->query("SELECT * FROM plugin_icct_chat_messages WHERE source_node=? AND target_node=?
                AND status='queued' AND next_attempt<=? ORDER BY next_attempt,seq LIMIT 1", [$this->node['node_id'],$id,$now])->fetch();
            if ($message) {
                $data=$this->store->outgoingData($message);
                if (isset($data['attachment']) || strlen(json_encode($data))>800) {
                    try { $this->transfer->prepare($id,$message,$data); }
                    catch (\InvalidArgumentException $e) {
                        $this->store->query("UPDATE plugin_icct_chat_messages SET status='failed',error='Message exceeds transfer capacity.' WHERE seq=?",[$message['seq']]);
                    }
                } else $this->send($peer,$data);
                $delay=min(300,2**min(9,(int)$message['attempts']+1))+random_int(0,2);
                $this->store->query('UPDATE plugin_icct_chat_messages SET attempts=attempts+1,next_attempt=? WHERE seq=?',[$now+$delay,$message['seq']]);
            }
            $receipts=$this->store->query('SELECT seq,message_id,target_user FROM plugin_icct_chat_messages WHERE source_node=? AND target_node=? AND receipt_pending=1 AND receipt_due<=? LIMIT 8',[$id,$this->node['node_id'],$now])->fetchAll();
            foreach($receipts as $receipt) {
                $this->send($peer,['type'=>'read','id'=>$receipt['message_id'],'reader'=>(int)$receipt['target_user']]);
                $this->store->query('UPDATE plugin_icct_chat_messages SET receipt_due=? WHERE seq=?',[$now+5,$receipt['seq']]);
            }
            // At most one message and one small directory request per peer per second.
            $peer = $this->store->query('SELECT * FROM plugin_icct_chat_peers WHERE node_id=?', [$id])->fetch();
            if ($now >= (int)$peer['directory_due']) {
                $generation = $peer['directory_id'] ?: Protocol::id();
                $this->store->query('UPDATE plugin_icct_chat_peers SET directory_id=?,directory_due=? WHERE node_id=?', [$generation,$now+10,$id]);
                $this->send($peer, ['type'=>'users','id'=>$generation,'after'=>(int)$peer['directory_cursor']]);
            }
        }
    }
    private function handle(array $peer, array $data): void
    {
        switch ($data['type'] ?? '') {
            case 'chunk':
                $this->send($peer,$this->transfer->receive($peer['node_id'],$data));break;
            case 'chunk_ack':
                $this->transfer->acknowledge($peer['node_id'],$data);break;
            case 'read':
                $this->send($peer,$this->store->readReceipt($peer['node_id'],$data));break;
            case 'read_ack':
                $this->store->readAcknowledgement($peer['node_id'],$data);break;
            case 'message':
                $this->send($peer, $this->store->receive($peer['node_id'], $data));
                break;
            case 'ack':
                $this->store->acknowledge($peer['node_id'], $data);
                break;
            case 'users':
                if (!Protocol::validId($data['id'] ?? null) || !is_int($data['after'] ?? null) || $data['after'] < 0 || $data['after'] > 16777215) {
                    throw new \InvalidArgumentException('Invalid directory request.');
                }
                $rows = $this->store->users($data['after'], 3);
                $users = array_map(static fn($u) => ['id'=>(int)$u['id'],'name'=>$u['username']], $rows);
                $this->send($peer, ['type'=>'directory','id'=>$data['id'],'after'=>$data['after'],'users'=>$users,'done'=>count($users)<3]);
                break;
            case 'directory':
                $this->directory($peer, $data);
                break;
            default:
                throw new \InvalidArgumentException('Unknown packet type.');
        }
    }
    private function directory(array $peer, array $data): void
    {
        $current = $this->store->query('SELECT * FROM plugin_icct_chat_peers WHERE node_id=?', [$peer['node_id']])->fetch();
        if (!Protocol::validId($data['id'] ?? null) || $data['id'] !== $current['directory_id'] ||
            !is_int($data['after'] ?? null) || $data['after'] !== (int)$current['directory_cursor'] ||
            !is_bool($data['done'] ?? null) || !is_array($data['users'] ?? null) || count($data['users']) > 3 ||
            (!$data['done'] && count($data['users']) !== 3)) throw new \InvalidArgumentException('Unexpected directory page.');
        $cursor = $data['after'];
        foreach ($data['users'] as $user) {
            if (!is_int($user['id'] ?? null) || $user['id'] <= $cursor || $user['id'] > 16777215 ||
                !Protocol::username($user['name'] ?? null)) {
                throw new \InvalidArgumentException('Invalid directory user.');
            }
            $cursor = $user['id'];
        }
        $this->store->db->beginTransaction();
        try {
            foreach ($data['users'] as $user) $this->store->query("INSERT INTO plugin_icct_chat_users(node_id,user_id,username,full_name,generation)
                VALUES(?,?,?,'',?) ON DUPLICATE KEY UPDATE username=VALUES(username),generation=VALUES(generation)",
                [$peer['node_id'],$user['id'],$user['name'],$data['id']]);
            if ($data['done']) {
                $this->store->query('DELETE FROM plugin_icct_chat_users WHERE node_id=? AND generation<>?', [$peer['node_id'],$data['id']]);
                $this->store->query("UPDATE plugin_icct_chat_peers SET directory_cursor=0,directory_id='',directory_due=?,directory_updated=? WHERE node_id=?",
                    [time()+60,time(),$peer['node_id']]);
            } else {
                $this->store->query('UPDATE plugin_icct_chat_peers SET directory_cursor=?,directory_due=? WHERE node_id=?', [$cursor,time()+1,$peer['node_id']]);
            }
            $this->store->db->commit();
        } catch (\Throwable $e) {
            $this->store->db->rollBack();
            throw $e;
        }
    }
}
