<?php
function icct_nms_discovery_modes(): array
{
    return ['snmp'=>'SNMP only','ssh'=>'SSH only','both'=>'SNMP + SSH'];
}

/** Normalize both editors before queueing. Never copy SSH secrets into automation jobs. */
function icct_nms_discovery_plan(array $input, bool $single): array
{
    $mode = $input['discovery_mode'] ?? null;
    if (!is_string($mode) || !isset(icct_nms_discovery_modes()[$mode])) {
        throw new InvalidArgumentException('Choose a discovery protocol.');
    }
    $methods = [];
    $port = null;
    if ($mode !== 'ssh') {
        $snmp = $input['snmp_id'] ?? null;
        if (!is_scalar($snmp) || !ctype_digit((string)$snmp) || (int)$snmp < 1) {
            throw new InvalidArgumentException('Select a saved SNMP credential set.');
        }
        $extras = $single ? ['cdp','lldp','arp','fdb','routes'] : ['icmp','cdp','lldp','ports','arp','fdb','routes'];
        $selected = $input['scan_methods'] ?? [];
        if (!is_array($selected) || array_filter($selected, static fn($v)=>!is_string($v))) {
            throw new InvalidArgumentException('Invalid discovery options.');
        }
        $methods = array_merge(['snmp'], $single ? $extras : array_intersect($extras,$selected));
    }
    if ($mode !== 'snmp') {
        $value = $input['ssh_port'] ?? '';
        if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value < 1 || (int)$value > 65535) {
            throw new InvalidArgumentException('Enter the SSH port configured on the device.');
        }
        $port = (int)$value;
        $methods[] = 'ssh';
    }
    return ['discovery_mode'=>$mode,'ssh_port'=>$port,'methods'=>array_values($methods),
        'snmp_id'=>$mode === 'ssh' ? 0 : (int)$snmp];
}

function icct_nms_discovery_address_key(string $address): string
{
    $binary = @inet_pton(trim($address));
    if ($binary === false) return strtolower(rtrim(trim($address), '.'));
    if (strlen($binary) === 16 && substr($binary,0,12) === str_repeat(chr(0),10)."\xff\xff") {
        $binary = substr($binary,12);
    }
    return inet_ntop($binary);
}

function icct_nms_discovery_ssh_state(?array $host, int $port, bool $open, array $settings, string $address, float $deadline): string
{
    if ($host) {
        try {
            $device = icct_backend_ssh_device((int)$host['id']);
            if ((int)$device['port'] === $port && icct_backend_ssh_current_sample((int)$host['id'])) {
                return 'verified';
            }
        } catch (Throwable $error) {
            // A disabled or stale assignment cannot verify the endpoint.
        }
    }
    if (!$open) return 'unconfirmed';
    // Reuse the plugin's observe-only SSH transport. No login, key enrollment or credential access.
    $root = __DIR__.'/../../../protocols/ssh';
    if (PHP_SAPI !== 'cli' || !is_readable($root.'/vendor/autoload.php') ||
        !function_exists('pcntl_alarm') || !filter_var($address, FILTER_VALIDATE_IP)) return 'candidate';
    $seconds = min((int)ceil($settings['timeout_ms']/1000), (int)floor($deadline - microtime(true)));
    if ($seconds < 1) return 'candidate';
    try {
        require_once $root.'/vendor/autoload.php';
        require_once $root.'/runtime.php';
        $configuration = icct_backend_ssh_config();
        if ((int)$configuration['poller_id'] !== (int)$settings['poller_id']) return 'candidate';
        // A transport warning belongs to this observation, not the entire collector.
        set_error_handler(static function ($severity, $message) {
            if (!(error_reporting() & $severity)) return false;
            throw new RuntimeException('SSH transport unavailable.');
        });
        try {
            $observed = icct_backend_ssh_connect([
                'hostname'=>$address, 'port'=>$port, 'poller_id'=>$settings['poller_id'],
                'connect_timeout'=>$seconds, 'retries'=>0,
            ], true);
        } finally {
            restore_error_handler();
        }
        if (!$observed) return 'candidate';
        if (!empty($device['host_key']) && (int)$device['port'] === $port &&
            !hash_equals($device['host_key'], $observed)) return 'key_changed';
        return 'detected';
    } catch (Throwable $error) {
        return 'candidate';
    }
}

function icct_nms_discovery_ssh_label(string $state): string
{
    return match ($state) {
        'verified'=>'SSH verified by current monitoring',
        'detected'=>'SSH handshake completed · authentication pending',
        'key_changed'=>'SSH host key mismatch · review required',
        'candidate'=>'TCP reachable · SSH handshake unconfirmed',
        default=>'SSH unconfirmed',
    };
}
