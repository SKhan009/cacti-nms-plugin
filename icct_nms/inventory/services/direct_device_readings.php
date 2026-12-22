<?php
/** On-demand SNMP reads. No graph, cache, preset reading or guessed measurement is used. */

function icct_nms_direct_scope(string $scope): string
{
    return match ($scope) {
        'all' => '0.0',
        'standard' => '1.3.6.1.2.1',
        'enterprise' => '1.3.6.1.4.1',
        'sensors' => '1.3.6.1.2.1.99',
        default => throw new InvalidArgumentException('Choose a valid OID scope.'),
    };
}

/** Standard MIB definitions only; these describe returned instances, never select or fabricate them. */
function icct_nms_direct_standard_definitions(): array
{
    $groups = [
        '1.3.6.1.2.1.1' => ['SNMPv2-MIB', 'System', 'sysDescr sysObjectID sysUpTime sysContact sysName sysLocation sysServices'],
        '1.3.6.1.2.1.2.2.1' => ['IF-MIB', 'Interface', 'ifIndex ifDescr ifType ifMtu ifSpeed ifPhysAddress ifAdminStatus ifOperStatus ifLastChange ifInOctets ifInUcastPkts ifInNUcastPkts ifInDiscards ifInErrors ifInUnknownProtos ifOutOctets ifOutUcastPkts ifOutNUcastPkts ifOutDiscards ifOutErrors ifOutQLen ifSpecific'],
        '1.3.6.1.2.1.31.1.1.1' => ['IF-MIB', 'Interface', 'ifName ifInMulticastPkts ifInBroadcastPkts ifOutMulticastPkts ifOutBroadcastPkts ifHCInOctets ifHCInUcastPkts ifHCInMulticastPkts ifHCInBroadcastPkts ifHCOutOctets ifHCOutUcastPkts ifHCOutMulticastPkts ifHCOutBroadcastPkts ifLinkUpDownTrapEnable ifHighSpeed ifPromiscuousMode ifConnectorPresent ifAlias ifCounterDiscontinuityTime'],
        '1.3.6.1.2.1.47.1.1.1.1' => ['ENTITY-MIB', 'Hardware', 'entPhysicalDescr entPhysicalVendorType entPhysicalContainedIn entPhysicalClass entPhysicalParentRelPos entPhysicalName entPhysicalHardwareRev entPhysicalFirmwareRev entPhysicalSoftwareRev entPhysicalSerialNum entPhysicalMfgName entPhysicalModelName entPhysicalAlias entPhysicalAssetID entPhysicalIsFRU'],
        '1.3.6.1.2.1.99.1.1.1' => ['ENTITY-SENSOR-MIB', 'Hardware sensors', 'entPhySensorType entPhySensorScale entPhySensorPrecision entPhySensorValue entPhySensorOperStatus entPhySensorUnitsDisplay entPhySensorValueTimeStamp entPhySensorValueUpdateRate'],
        '1.3.6.1.2.1.25.2.3.1' => ['HOST-RESOURCES-MIB', 'Storage / memory', 'hrStorageIndex hrStorageType hrStorageDescr hrStorageAllocationUnits hrStorageSize hrStorageUsed hrStorageAllocationFailures'],
    ];
    // ENTITY-MIB's first column is entPhysicalIndex; the sensor and IF groups start at 1.
    $out = [];
    foreach ($groups as $root => [$module,$category,$names]) {
        $start = $module === 'ENTITY-MIB' ? 2 : 1;
        foreach (explode(' ', $names) as $i=>$name) {
            $out[$root.'.'.($i+$start)] = ['symbol'=>$module.'::'.$name,'category'=>$category,'units'=>''];
        }
    }
    $out['1.3.6.1.2.1.47.1.1.1.1.1'] = ['symbol'=>'ENTITY-MIB::entPhysicalIndex','category'=>'Hardware','units'=>''];
    $out['1.3.6.1.2.1.2.1'] = ['symbol'=>'IF-MIB::ifNumber','category'=>'Interface','units'=>''];
    $out['1.3.6.1.2.1.25.3.3.1.2'] = ['symbol'=>'HOST-RESOURCES-MIB::hrProcessorLoad','category'=>'CPU','units'=>'%'];
    $out['1.3.6.1.2.1.47.1.1.1.1.5']['syntax'] = 'INTEGER { other(1), unknown(2), chassis(3), backplane(4), container(5), powerSupply(6), fan(7), sensor(8), module(9), port(10), stack(11), cpu(12), energyObject(13), battery(14) }';
    $out['1.3.6.1.2.1.99.1.1.1.5']['syntax'] = 'INTEGER { ok(1), unavailable(2), nonoperational(3) }';
    $out['1.3.6.1.2.1.99.1.1.1.1']['syntax'] = 'INTEGER { other(1), unknown(2), voltsAC(3), voltsDC(4), amperes(5), watts(6), hertz(7), celsius(8), percentRH(9), rpm(10), cmm(11), truthvalue(12) }';
    $out['1.3.6.1.2.1.2.2.1.7']['syntax'] = 'INTEGER { up(1), down(2), testing(3) }';
    $out['1.3.6.1.2.1.2.2.1.8']['syntax'] = 'INTEGER { up(1), down(2), testing(3), unknown(4), dormant(5), notPresent(6), lowerLayerDown(7) }';
    return $out;
}

function icct_nms_direct_category(string $symbol, string $oid): string
{
    $name = strtolower($symbol);
    foreach (['Temperature'=>'temperature|thermal|celsius|temp(?:erature)?(?:value|status|sensor|reading|threshold)',
        'Fan'=>'fan|rpm', 'Power supply'=>'powersupply|power.?supply|psu|voltage|current(?:draw|sensor)|watts',
        'Battery'=>'battery', 'CPU'=>'processor|cpu', 'Memory'=>'memory|mem(?:used|free|total|util)',
        'Storage'=>'storage|disk', 'Radio'=>'radio|signalstrength|rssi|snr'] as $category=>$pattern) {
        if (preg_match('/'.$pattern.'/i', $name)) return $category;
    }
    foreach (['1.3.6.1.2.1.1'=>'System','1.3.6.1.2.1.2'=>'Interface','1.3.6.1.2.1.31'=>'Interface',
        '1.3.6.1.2.1.3'=>'IP / routing','1.3.6.1.2.1.99'=>'Hardware sensors','1.3.6.1.2.1.47'=>'Hardware','1.3.6.1.2.1.25'=>'Host resources',
        '1.3.6.1.2.1.33'=>'UPS','1.3.6.1.2.1.4'=>'IP / routing','1.3.6.1.2.1.5'=>'ICMP',
        '1.3.6.1.2.1.6'=>'TCP','1.3.6.1.2.1.7'=>'UDP','1.3.6.1.2.1.17'=>'Bridge / VLAN','1.3.6.1.2.1.11'=>'SNMP',
        '1.0.8802.1.1.2'=>'LLDP','1.3.6.1.4.1'=>'Enterprise'] as $prefix=>$category) {
        if (str_starts_with($oid,$prefix.'.')) return $category;
    }
    return 'Other';
}

/** Resolve actual MIB objects from the offline files already installed with ICCT NMS. */
function icct_nms_direct_bundled_definitions(): array
{
    require_once __DIR__.'/../../protocols/snmp/mibs/services/mib_offline_parser.php';
    $texts = [];
    $warnings = [];
    $path = __DIR__.'/../../shared/assets/mibs';
    foreach (glob($path.'/*.txt') ?: [] as $file) {
        $content = file_get_contents($file);
        if ($content === false || !preg_match('/\b([A-Za-z][A-Za-z0-9-]*)\s+DEFINITIONS\s*::=\s*BEGIN\b/', $content, $match)) continue;
        $texts[$match[1]] = $content;
    }
    if (!$texts) return [[], ['Bundled MIB files are unavailable.']];
    try {
        // RFC1213 provides the legacy address translation and other MIB-II objects.
        // Prefer newer IETF modules when they describe the same OID.
        $modules = array_keys($texts);
        $modules = array_values(array_diff($modules, ['RFC1213-MIB']));
        if (isset($texts['RFC1213-MIB'])) array_unshift($modules, 'RFC1213-MIB');
        [$objects, $unresolved] = (new IcctMibOfflineParser($texts))->readableObjects($modules);
        if ($unresolved) $warnings[] = 'Some MIB dependencies are missing; unmatched OIDs retain their actual numeric readings.';
        return [$objects, $warnings];
    } catch (Throwable $error) {
        return [[], ['Bundled MIB metadata could not be parsed.']];
    }
}

function icct_nms_direct_merge_definition(array &$definitions, array $object): void
{
    if (($object['kind'] ?? '') !== 'OBJECT-TYPE' || !in_array($object['access'] ?? '', ['read-only','read-write','read-create'], true)) return;
    $base = ltrim((string)($object['base_oid'] ?? ''), '.');
    if (!preg_match('/^[0-2](?:\.[0-9]+)+$/D',$base) || !str_contains($object['symbol'] ?? '', '::')) return;
    $symbol = $object['symbol'];
    $existing = $definitions[$base] ?? [];
    $category = icct_nms_direct_category($symbol,$base.'.0');
    // Preserve specific standard categories and metadata if the loaded module
    // supplies no equivalent. Do not use an unrelated symbol's metadata.
    $same = ($existing['symbol'] ?? '') === $symbol;
    if ($same && !empty($existing['category'])) $category = $existing['category'];
    $definitions[$base] = ['symbol'=>$symbol, 'category'=>$category,
        'units'=>trim((string)($object['units'] ?? '')) ?: ($same ? ($existing['units'] ?? '') : ''),
        'syntax'=>trim((string)($object['syntax'] ?? '')) ?: ($same ? ($existing['syntax'] ?? '') : '')];
}

/** Repository definitions are read offline, independently of created graph templates. */
function icct_nms_direct_definitions(): array
{
    require_once __DIR__.'/../../protocols/snmp/mibs/services/mib_repository_service.php';
    $definitions = icct_nms_direct_standard_definitions();
    [$objects,$warnings] = icct_nms_direct_bundled_definitions();
    foreach ($objects as $object) icct_nms_direct_merge_definition($definitions,$object);
    try {
        foreach (icct_mib_list() as $bundle) {
            try {
                foreach (icct_mib_objects($bundle) as $object) {
                    icct_nms_direct_merge_definition($definitions,$object);
                }
            } catch (Throwable $error) {
                $warnings[] = 'A stored MIB could not be read.';
            }
        }
    } catch (Throwable $error) {
        $warnings[] = 'MIB repository metadata is unavailable.';
    }
    return [$definitions,array_values(array_unique($warnings))];
}

/** Supplemental unit metadata for documented MIB objects whose definitions omit UNITS.
 * These are protocol definitions, not assumed device readings or alarm thresholds.
 */
function icct_nms_direct_units(string $symbol, string $type, string $units, string $enum): string
{
    if ($units !== '') return $units;
    [$module,$name] = array_pad(explode('::',$symbol,2),2,'');
    if ($type === 'TimeTicks') return '1/100 s';
    if ($enum !== '') return 'Enumeration';
    if ($type === 'IP address' || $type === 'OID' || $type === 'Octet string' || $type === 'Null') return 'Not applicable';
    if (in_array($module,['IF-MIB','RFC1213-MIB'],true)) {
        if (in_array($name,['ifMtu'],true)) return 'bytes';
        if ($name === 'ifSpeed') return 'bit/s';
        if ($name === 'ifHighSpeed') return 'Mbit/s';
        if (preg_match('/^if(?:HC)?(?:In|Out)Octets$/D',$name)) return 'bytes';
        if (preg_match('/^if(?:HC)?(?:In|Out)(?:[A-Za-z]*Pkts|Discards|Errors|UnknownProtos|QLen)$/D',$name)) return 'packets';
        if ($name === 'ifNumber') return 'interfaces';
        if (in_array($name,['ifIndex','atIfIndex'],true)) return 'Index';
    }
    if (in_array($module,['IP-MIB','RFC1213-MIB'],true)) {
        if ($name === 'ipDefaultTTL') return 'hops';
        if (in_array($name,['ipReasmReqds','ipFragCreates'],true)) return 'fragments';
        if (in_array($name,['ipReasmOKs','ipReasmFails','ipFragOKs','ipFragFails','ipInReceives','ipInHdrErrors','ipInAddrErrors','ipForwDatagrams','ipInUnknownProtos','ipInDiscards','ipInDelivers','ipOutRequests','ipOutDiscards','ipOutNoRoutes','ipRoutingDiscards'],true)) {
            return $name === 'ipRoutingDiscards' ? 'routes' : 'datagrams';
        }
        if ($name === 'ipReasmTimeout') return 's';
    }
    if (in_array($module,['TCP-MIB','RFC1213-MIB'],true) && $name === 'tcpCurrEstab') return 'connections';
    if (in_array($module,['HOST-RESOURCES-MIB'],true)) {
        if ($name === 'hrProcessorLoad') return '%';
        if ($name === 'hrStorageAllocationUnits') return 'bytes / unit';
        if (in_array($name,['hrStorageSize','hrStorageUsed'],true)) return 'allocation units';
        if ($name === 'hrStorageAllocationFailures') return 'failures';
    }
    
    return 'Not declared';
}

/** Monitoring importance is guidance, not a computed alarm or device health. */
function icct_nms_direct_priority(string $symbol, string $category, string $type): string
{
    if ($symbol === '') return 'mib';
    [$module,$name] = explode('::',$symbol,2);
    if (preg_match('/(?:Descr(?:iption)?|Name|Alias|Index|Address|ObjectID|SerialNum|ModelName|VendorType|Location|Contact|Version|Rev|UnitsDisplay|Precision|Scale|ValueTimeStamp|ValueUpdateRate|ContainedIn|ParentRelPos)$/iD',$name)) return 'info';
    if (in_array($name,['sysUpTime','ifAdminStatus','ifOperStatus','ifInErrors','ifOutErrors','ifInDiscards','ifOutDiscards','hrProcessorLoad','entPhySensorValue','entPhySensorOperStatus','entSensorValue','entSensorStatus'],true)) return 'high';
    if (in_array($category,['Temperature','Fan','Power supply','Battery','CPU','Memory','Storage / memory','Storage','UPS'],true) &&
        preg_match('/(?:util|load|usage|used|free|value|status|state|rpm|speed|voltage|temperature|capacity|remaining|health|failure|error)/i',$name) &&
        !preg_match('/(?:threshold|limit|type|scale|precision)/i',$name)) return 'high';
    if (in_array($type,['Counter32','Counter64','Gauge32','TimeTicks','Unsigned32'],true) || preg_match('/(?:Status|State|Speed|Load|TTL)$/iD',$name)) return 'monitor';
    return 'info';
}

function icct_nms_direct_row(string $oid, array $wire, array $definitions, int $time): array
{
    $base = $oid;
    $definition = null;
    while (($pos = strrpos($base,'.')) !== false) {
        if (isset($definitions[$base]) && $base !== $oid) { $definition = $definitions[$base]; break; }
        $base = substr($base,0,$pos);
    }
    $symbol = $definition['symbol'] ?? '';
    $name = $symbol ? substr($symbol,strpos($symbol,'::')+2) : '';
    $value = $wire['value'];
    if ($wire['type'] === 4 && (!preg_match('//u',$value) || preg_match('/[\x00-\x1f\x7f]/',$value))) {
        $value = 'Hex: '.strtoupper(implode(' ',str_split(bin2hex($value),2)));
    }
    $enumLabel = '';
    if ($wire['type'] === 2 && str_contains($definition['syntax'] ?? '', '{') && preg_match('/^-?\d+$/D',$wire['value'])) {
        preg_match_all('/([A-Za-z][A-Za-z0-9-]*)\s*\(\s*(-?\d+)\s*\)/',$definition['syntax'],$matches,PREG_SET_ORDER);
        foreach ($matches as $match) if ($match[2] === $wire['value']) { $enumLabel=$match[1]; break; }
    }
    $type = [2=>'Integer',4=>'Octet string',5=>'Null',6=>'OID',64=>'IP address',65=>'Counter32',66=>'Gauge32',67=>'TimeTicks',68=>'Opaque',70=>'Counter64',71=>'Unsigned32'][$wire['type']] ?? 'ASN.1 '.$wire['type'];
    $category = $definition['category'] ?? icct_nms_direct_category('',$oid);
    return ['oid'=>$oid,'name'=>$name,'index'=>$definition ? substr($oid,strlen($base)+1) : '',
        'value'=>$value,'enum_label'=>$enumLabel,'type'=>$type,
        'category'=>$category,'priority'=>icct_nms_direct_priority($symbol,$category,$type),
        'oid_type'=>str_starts_with($oid,'1.3.6.1.4.1.') ? 'Enterprise' : 'Standard / other',
        'mib'=>$symbol ? strstr($symbol,'::',true) : '', 'units'=>icct_nms_direct_units($symbol,$type,$definition['units'] ?? '',$enumLabel), 'read_at'=>$time];
}

/** Collect a bounded continuation, preserving only actual valid GETNEXT responses. */
function icct_nms_direct_walk_page($session, string $scope, string $cursor, array $definitions, int $limit=200, float $seconds=8): array
{
    $root = icct_nms_direct_scope($scope);
    $cursor = $cursor === '' ? $root : $cursor;
    if (strlen($cursor)>512 || !preg_match('/^[0-2](?:\.(?:0|[1-9][0-9]{0,9}))+$/D',$cursor) ||
        ($scope !== 'all' && $cursor !== $root && !str_starts_with($cursor,$root.'.'))) {
        throw new InvalidArgumentException('Invalid OID continuation.');
    }
    $rows = [];
    $deadline = microtime(true)+$seconds;
    $complete = false;
    $error = '';
    while (count($rows)<$limit && microtime(true)<$deadline) {
        $response = @$session->getnext(['.'.$cursor]);
        if ($response === false || $session->getErrno()) {
            if (icct_backend_nd_snmp_end_of_subtree($session)) $complete = true;
            else $error = 'SNMP read failed or timed out. Check the saved SNMP profile and device access.';
            break;
        }
        if (!is_array($response) || count($response)!==1) { $error='Unexpected SNMP response.'; break; }
        $raw = current($response);
        // End-of-MIB may repeat the requested OID: detect the actual SNMP marker first.
        if (is_object($raw) && isset($raw->type) && (int)$raw->type===130) { $complete=true; break; }
        $oid = ltrim((string)array_key_first($response),'.');
        if (!preg_match('/^[0-2](?:\.(?:0|[1-9][0-9]{0,9}))+$/D',$oid) || icct_backend_nd_oid_compare($oid,$cursor)<=0) {
            $error='Device returned a non-increasing or invalid OID.'; break;
        }
        if ($scope !== 'all' && !str_starts_with($oid,$root.'.')) { $complete=true; break; }
        try { $wire=icct_backend_nd_snmp_value($raw,$oid); }
        catch (RuntimeException $e) { $error='Device returned an unreadable OID.'; break; }
        $rows[] = icct_nms_direct_row($oid,$wire,$definitions,time());
        $cursor=$oid;
    }
    return ['rows'=>$rows,'next'=>$complete ? null : $cursor,'complete'=>$complete,'error'=>$error];
}

function icct_nms_direct_read_device(array $host, string $scope, string $cursor): array
{
    require_once __DIR__.'/../../protocols/snmp/services/backend/discovery_snmp.php';
    if (!icct_backend_protocol_enabled((int)$host['id'],'snmp')) throw new RuntimeException('Enable SNMP in Protocol Config first.');
    // Respect the configured collector, credentials and transport, but bound this interactive request.
    $host['snmp_timeout'] = min(2000,(int)$host['snmp_timeout']);
    $host['icct_backend_snmp_retries'] = 0;
    $lock = 'icct_direct_read_'.(int)$host['id'];
    if ((int)db_fetch_cell_prepared('SELECT GET_LOCK(?,0)',[$lock])!==1) throw new RuntimeException('A device read is already running. Try again shortly.');
    try {
        [$definitions,$warnings]=icct_nms_direct_definitions();
        $session=icct_backend_nd_discovery_session($host);
        try {
            $session->oid_output_format = SNMP_OID_OUTPUT_NUMERIC;
            return icct_nms_direct_walk_page($session,$scope,$cursor,$definitions)+['warnings'=>$warnings];
        }
        finally { $session->close(); }
    } finally { db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)',[$lock]); }
}
