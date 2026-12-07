#!/usr/bin/env php
<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/database.php';
require_once __DIR__ . '/../services/Worker.php';

$options = getopt('', ['base:', 'install', 'run', 'info', 'bind:', 'port:', 'name:', 'peer-stdin']);
try {
    $base = $options['base'] ?? dirname(__DIR__, 4);
    $store = new \IcctChat\Store(\IcctChat\localDatabase($base));
    if (isset($options['install'])) {
        $store->install($options['name'] ?? gethostname());
        if (isset($options['bind']) || isset($options['port'])) {
            $node = $store->node();
            $ip = $options['bind'] ?? $node['bind_address'];
            $port = (int)($options['port'] ?? $node['port']);
            if (!filter_var($ip, FILTER_VALIDATE_IP) || $port < 1024 || $port > 65535) throw new RuntimeException('Invalid listener address or port.');
            $store->query('UPDATE plugin_icct_chat_node SET bind_address=?,port=? WHERE id=1', [$ip,$port]);
        }
    }
    if (isset($options['peer-stdin'])) {
        $input = stream_get_contents(STDIN, 4096);
        $store->savePeer(json_decode($input, true, 8, JSON_THROW_ON_ERROR));
        fwrite(STDOUT, "Peer saved. Restart is not required.\n");
    }
    if (isset($options['install']) || isset($options['info'])) {
        echo json_encode($store->node(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }
    if (isset($options['run'])) {
        $lock = 'icct_chat_' . hash('sha256', $store->query('SELECT DATABASE()')->fetchColumn());
        if (!(int)$store->query('SELECT GET_LOCK(?,0)', [substr($lock,0,64)])->fetchColumn()) throw new RuntimeException('Chat worker is already running.');
        $worker = new \IcctChat\Worker($store);
        while (true) {
            $enabled = (int)$store->query("SELECT status FROM plugin_config WHERE directory='icct_nms'")->fetchColumn() === 1;
            if ($enabled) $worker->tick();
            usleep(100000);
        }
    } elseif (!$options) {
        echo "Usage: php chat.php --install [--base=/var/www/html/cacti] [--name=Server] [--bind=0.0.0.0] [--port=45900]\n";
        echo "       php chat.php --run | --info | --peer-stdin\n";
    }
} catch (Throwable $error) {
    // Never log connection credentials, message bodies or pairing keys.
    $details = $error instanceof PDOException ? '; SQLSTATE ' . ($error->errorInfo[0] ?? '') . ', driver code ' . ($error->errorInfo[1] ?? '') : '';
    fwrite(STDERR, 'Chat operation failed (' . get_class($error) . $details . "). Check installation, database and listener settings.\n");
    exit(1);
}
