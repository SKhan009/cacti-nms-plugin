<?php

require_once __DIR__ . '/graph_rule_service.php';
require_once __DIR__ . '/type_selections.php';
require_once __DIR__ . '/../../fcaps/services/fcaps_service.php';
require_once __DIR__ . '/../../fcaps/services/passive_fault_service.php';
require_once __DIR__ . '/../../protocols/netflow/services/netflow_service.php';
require_once __DIR__ . '/../../protocols/shared/services/protocol_choices.php';

/** Topology appearance uses local assets and the NMS network/rack/map visibility model. */
function icct_nms_type_shapes()
{
    return [
        'square' => 'Square',
        'rectangle' => 'Rectangle',
        'wide' => 'Wide rectangle',
        'tall' => 'Tall rectangle',
    ];
}
function icct_nms_type_shape($type)
{
    $shape = $type['shape'] ?? (($type['icon'] ?? '') === 'switch' ? 'wide' : 'rectangle');
    return is_string($shape) && isset(icct_nms_type_shapes()[$shape]) ? $shape : 'rectangle';
}
function icct_nms_device_shape($category, $name, $types)
{
    foreach ($types as $type) {
        if ((int) $type['category_id'] === (int) $category && $type['name'] === $name) {
            return icct_nms_type_shape($type);
        }
    }
    return 'rectangle';
}
/** Discover trusted, browser-supported images from the designated icon folder. */
function icct_nms_type_icon_catalogue()
{
    $labels = [
        'switch' => 'Switch',
        'router' => 'Router',
        'server' => 'Server',
        'workstation' => 'PC / desktop',
        'laptop' => 'Laptop',
        'phone' => 'Phone',
        'ipphone' => 'Desk phone',
        'ups' => 'UPS / battery',
        'sensor' => 'Sensor',
        'printer' => 'Printer',
        'camera' => 'Camera',
        'wireless' => 'Wireless AP',
        'firewall' => 'Firewall',
        'satellite' => 'Satellite / VSAT',
        'device' => 'Generic device',
    ];
    $folder = __DIR__ . '/../../shared/assets/images/icons';
    $files = is_dir($folder) ? scandir($folder) : [];
    $icons = [];
    foreach ($files ?: [] as $filename) {
        if ($filename[0] === '.' || !is_file($folder . '/' . $filename)) {
            continue;
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (
            !in_array(
                $extension,
                ['svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'ico', 'avif'],
                true,
            )
        ) {
            continue;
        }
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        // Preserve saved SVG keys; retain extensions for other images and collisions.
        $key = $extension === 'svg' && !isset($icons[$stem]) ? $stem : $filename;
        $icons[$key] = [
            'label' => $labels[$stem] ?? ucwords(str_replace(['-', '_'], ' ', $stem)),
            'asset' => 'shared/assets/images/icons/' . rawurlencode($filename),
        ];
    }
    uasort($icons, function ($a, $b) {
        return strnatcasecmp($a['label'], $b['label']);
    });
    return $icons;
}
function icct_nms_type_icons()
{
    return array_map(function ($icon) {
        return $icon['label'];
    }, icct_nms_type_icon_catalogue());
}
function icct_nms_type_icon_asset($key)
{
    $icons = icct_nms_type_icon_catalogue();
    return $icons[is_string($key) ? $key : '']['asset'] ?? ($icons['device']['asset'] ?? '');
}
/** Resolve a submitted device type against the current segment catalogue. */
function icct_nms_resolve_device_type($category, $name, &$selectedProfile = null)
{
    $name = icct_backend_classification_text($name, 150);
    if ($name === '') {
        return '';
    }
    foreach (icct_nms_device_types() as $profile) {
        if ((int) $profile['category_id'] === (int) $category && $profile['name'] === $name) {
            $selectedProfile = $profile;
            return $name;
        }
    }
    throw new InvalidArgumentException('Choose a saved device type for the selected segment.');
}
const ICCT_NMS_TYPE_CATALOGUE_MAX_BYTES = 16777215; // MEDIUMTEXT capacity.

function icct_nms_device_types()
{
    $json = db_fetch_cell_prepared('SELECT meta_value FROM plugin_icct_nms_meta WHERE meta_key=?', [
        'device_type_profiles',
    ]);
    $types = $json ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
    if (!is_array($types)) {
        throw new RuntimeException('Invalid device type catalogue.');
    }
    foreach (
        db_fetch_assoc(
            "SELECT DISTINCT category_id,device_type FROM plugin_icct_nms_device_classification WHERE device_type<>''",
        )
        as $row
    ) {
        foreach ($types as $type) {
            if (
                (int) $type['category_id'] === (int) $row['category_id'] &&
                $type['name'] === $row['device_type']
            ) {
                continue 2;
            }
        }
        $icon = 'device';
        foreach (icct_nms_type_icons() as $key => $label) {
            if ($key !== 'device' && stripos($row['device_type'], $key) !== false) {
                $icon = $key;
                break;
            }
        }
        $types[substr(sha1($row['category_id'] . '|' . $row['device_type']), 0, 16)] = [
            'name' => $row['device_type'],
            'category_id' => (int) $row['category_id'],
            'icon' => $icon,
            'physical_ports' => null,
            'image' => '',
            'display_modes' => ['network' => 'icon', 'rack' => 'icon', 'map' => 'icon'],
        ];
    }
    foreach ($types as &$type) {
        $type['shape'] = icct_nms_type_shape($type);
        // Promote previously enabled nested trap settings without enabling polling.
        if (!empty($type['protocol_settings']['snmp_notifications']['trap_enabled']) &&
            !in_array('snmp_notifications', $type['configured_protocols'] ?? $type['protocols'] ?? [], true)) {
            $type['protocols'] ??= !empty($type['snmp_id']) ? ['snmp'] : [];
            $type['configured_protocols'] ??= $type['protocols'];
            $type['configured_protocols'][] = 'snmp_notifications';
            $type['protocols'][] = 'snmp_notifications';
        }
        foreach (['protocols', 'configured_protocols'] as $field) {
            if (isset($type[$field])) {
                $type[$field] = array_values(array_diff($type[$field], ['cdp', 'lldp']));
            }
        }
        if (isset($type['protocol_settings'])) {
            unset($type['protocol_settings']['cdp'], $type['protocol_settings']['lldp']);
        }
    }
    unset($type);
    return $types;
}
/** Uploaded raster images or trusted illustrations shipped with the plugin. */
function icct_nms_type_image_asset($image)
{
    if (!is_string($image)) {
        return '';
    }
    if (preg_match('/^uploads\/[a-f0-9]{32}\.(png|jpg|webp)$/D', $image)) {
        return 'shared/assets/images/device-types/' . $image;
    }
    if (preg_match('/^defaults\/[a-z0-9][a-z0-9_-]*\.svg$/D', $image)) {
        $folder = __DIR__ . '/../../shared/assets/images/device-types/defaults';
        $path = __DIR__ . '/../../shared/assets/images/device-types/' . $image;
        if (is_dir($folder) && !is_link($folder) && is_file($path) && !is_link($path)) {
            return 'shared/assets/images/device-types/' . $image;
        }
    }
    return '';
}
function icct_nms_type_asset($type, $view = 'network')
{
    $image = icct_nms_type_image_asset($type['image'] ?? '');
    if ($view === 'image') {
        return $image;
    }
    $mode = $type['display_modes'][$view] ?? 'icon';
    if ($mode === 'none') {
        return '';
    }
    if ($mode === 'image' && $image !== '') {
        return $image;
    }
    $icon = isset(icct_nms_type_icons()[$type['icon'] ?? '']) ? $type['icon'] : 'device';
    return icct_nms_type_icon_asset($icon);
}

function icct_nms_type_catalogue_lock()
{
    return 'icct_device_types_' . substr(sha1((string) db_fetch_cell('SELECT DATABASE()')), 0, 20);
}

function icct_nms_type_image_upload($file)
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Upload a valid device image.');
    }
    if (filesize($file['tmp_name']) > 512000) {
        throw new InvalidArgumentException('Use an image up to 500 KB.');
    }
    $info = @getimagesize($file['tmp_name']);
    $extensions = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
    if (!$info || !isset($extensions[$info[2]]) || $info[0] * $info[1] > 16000000) {
        throw new InvalidArgumentException('Use PNG, JPEG or WebP, up to 16 megapixels.');
    }
    if (!function_exists('imagecreatefromstring')) {
        throw new RuntimeException('Device image uploads require the PHP GD extension.');
    }
    $source = @imagecreatefromstring(file_get_contents($file['tmp_name']));
    if (!$source) {
        throw new InvalidArgumentException('This image cannot be read. Choose another image.');
    }
    $ratio = min(1, 512 / max($info[0], $info[1]));
    $target = imagecreatetruecolor(
        max(1, (int) ($info[0] * $ratio)),
        max(1, (int) ($info[1] * $ratio)),
    );
    imagealphablending($target, false);
    imagesavealpha($target, true);
    imagecopyresampled(
        $target,
        $source,
        0,
        0,
        0,
        0,
        imagesx($target),
        imagesy($target),
        $info[0],
        $info[1],
    );
    $relative = 'uploads/' . bin2hex(random_bytes(16)) . '.png';
    $path = __DIR__ . '/../../shared/assets/images/device-types/' . $relative;
    try {
        if (!imagepng($target, $path)) {
            throw new RuntimeException(
                'Cannot store the device image. Check image folder permissions.',
            );
        }
        chmod($path, 0644);
    } finally {
        // PHP 8 releases GD objects when references leave scope.
    }
    return $relative;
}
/** Validate option fields against the installed Cacti form for this SNMP version. */
function icct_nms_snmp_option_values(int $version, array $fields): array
{
    global $fields_snmp_item_with_retry;
    $allowed = ['snmp_port', 'snmp_timeout', 'snmp_retries', 'max_oids'];
    if ($version > 1) $allowed[] = 'bulk_walk_size';
    $allowed = array_merge($allowed, $version === 3
        ? ['snmp_auth_protocol','snmp_username','snmp_password','snmp_priv_protocol','snmp_priv_passphrase','snmp_context','snmp_engine_id']
        : ['snmp_community']);
    $values = [];
    $ranges = icct_nms_native_ranges() + ['snmp_retries' => [0, 255]];
    foreach ($fields as $key => $raw) {
        if (!in_array($key, $allowed, true) || !isset($fields_snmp_item_with_retry[$key])) {
            throw new InvalidArgumentException('Invalid SNMP preset field.');
        }
        $value = icct_backend_core_field_value($key, $fields_snmp_item_with_retry[$key], $raw);
        if (isset($ranges[$key])) {
            $value = icct_backend_topology_integer($value, $ranges[$key][0], $ranges[$key][1], $key);
        }
        $values[$key] = $value;
    }
    return $values;
}

function icct_nms_update_type_snmp_options(int $preset, $changes): void
{
    icct_backend_require_management(23);
    if (!$preset || !is_array($changes)) throw new InvalidArgumentException('Choose a valid SNMP preset.');
    foreach ($changes as $id => $fields) {
        $version = db_fetch_cell_prepared('SELECT snmp_version FROM automation_snmp_items WHERE snmp_id=? AND id=? FOR UPDATE', [$preset, $id]);
        if (!$version || !is_array($fields)) throw new InvalidArgumentException('The SNMP preset changed. Reload its options.');
        $values = icct_nms_snmp_option_values((int) $version, $fields);
        if ($values) {
            $columns = implode('=?,', array_keys($values)) . '=?';
            icct_backend_category_execute("UPDATE automation_snmp_items SET $columns WHERE id=? AND snmp_id=?",
                array_merge(array_values($values), [$id, $preset]));
        }
    }
}

/** Append a polling option in the same transaction as its device type. */
function icct_nms_add_type_snmp_option(int $preset, array $draft): int
{
    icct_backend_require_management(23);
    $version = icct_backend_topology_integer($draft['version'] ?? '', 1, 3, 'SNMP Version');
    if (!is_array($draft['fields'] ?? null)) throw new InvalidArgumentException('Enter the SNMP option fields.');
    if ($version < 3 && ($draft['fields']['snmp_community'] ?? '') === '') {
        $draft['fields']['snmp_community'] = (string) read_config_option('snmp_community');
    }
    $values = icct_nms_snmp_option_values($version, $draft['fields']);
    if ($version < 3 && ($values['snmp_community'] ?? '') === '') throw new InvalidArgumentException('Enter an SNMP community.');
    if ($version === 3 && trim($values['snmp_username'] ?? '') === '') throw new InvalidArgumentException('Enter the SNMPv3 username.');
    if ($version === 3) {
        foreach (['snmp_auth_protocol'=>'snmp_password', 'snmp_priv_protocol'=>'snmp_priv_passphrase'] as $protocol=>$secret) {
            if (!empty($values[$protocol]) && $values[$protocol] !== '[None]' && empty($values[$secret])) {
                throw new InvalidArgumentException('Enter the passphrase for the selected SNMPv3 protocol.');
            }
        }
    }
    if ($preset) {
        if (!db_fetch_cell_prepared('SELECT id FROM automation_snmp WHERE id=? FOR UPDATE', [$preset])) {
            throw new InvalidArgumentException('The SNMP preset was removed. Choose another preset.');
        }
    } else {
        $name = icct_backend_config_text($draft['name'] ?? '', 100, 'SNMP preset name', true);
        $preset = (int) sql_save(['id'=>0, 'name'=>$name], 'automation_snmp');
        if (!$preset) throw new RuntimeException('Cacti could not create the SNMP preset.');
    }
    $sequence = get_sequence('', 'sequence', 'automation_snmp_items', 'snmp_id=' . $preset);
    $item = ['id'=>0, 'snmp_id'=>$preset, 'snmp_version'=>$version, 'sequence'=>$sequence] + $values + ['snmp_community'=>''];
    if (!sql_save($item, 'automation_snmp_items')) throw new RuntimeException('Cacti could not create the SNMP option.');
    return $preset;
}

function icct_nms_save_device_type($input, $file = null, $ownTransaction = true)
{
    $lock = icct_nms_type_catalogue_lock();
    if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?,5)', [$lock]) !== 1) {
        throw new RuntimeException('Device types are busy. Please retry.');
    }
    $image = '';
    $transaction = false;
    $reclassify = false;
    try {
        $types = icct_nms_device_types();
        $id = $input['type_id'] ?? '';
        if (!is_string($id) || ($id !== '' && !isset($types[$id]))) {
            throw new InvalidArgumentException('Choose a saved device type.');
        }
        $old = $types[$id] ?? null;
        $inUse =
            $old &&
            (int) db_fetch_cell_prepared(
                'SELECT COUNT(*) FROM plugin_icct_nms_device_classification c JOIN host h ON h.id=c.host_id WHERE c.category_id=? AND c.device_type=?',
                [$old['category_id'], $old['name']],
            );
        if (($input['action'] ?? '') === 'delete_type') {
            if (!$old) {
                throw new InvalidArgumentException('Choose a saved device type.');
            }
            if ($inUse) {
                throw new InvalidArgumentException(
                    'Reassign devices using this type before deleting it.',
                );
            }
            unset($types[$id]);
        } else {
            $name = icct_backend_classification_text($input['type_name'] ?? '', 150);
            $category = icct_backend_topology_integer(
                $input['category_id'] ?? ($old['category_id'] ?? 0),
                0,
                16777215,
                'Segment',
            );
            if ($name === '') {
                throw new InvalidArgumentException('Enter a device type name.');
            }
            if ($category && !icct_backend_category_exists($category)) {
                throw new InvalidArgumentException('Choose an existing segment.');
            }
            $reclassify =
                $inUse && ($name !== $old['name'] || $category !== (int) $old['category_id']);
            if ($reclassify) {
                foreach (
                    db_fetch_assoc_prepared(
                        'SELECT c.host_id FROM plugin_icct_nms_device_classification c JOIN host h ON h.id=c.host_id WHERE c.category_id=? AND c.device_type=?',
                        [$old['category_id'], $old['name']],
                    )
                    as $device
                ) {
                    icct_backend_require_device_access((int) $device['host_id']);
                }
            }
            foreach ($types as $key => $type) {
                if (
                    $key !== $id &&
                    (int) $type['category_id'] === $category &&
                    strcasecmp($type['name'], $name) === 0
                ) {
                    throw new InvalidArgumentException(
                        'This segment already has that device type.',
                    );
                }
            }
            $icon = $input['icon'] ?? '';
            if ($icon === '') {
                $icon = $old['icon'] ?? 'device';
            }
            if (!is_string($icon) || !isset(icct_nms_type_icons()[$icon])) {
                throw new InvalidArgumentException('Choose a topology icon.');
            }
            $shape = $input['shape'] ?? '';
            if ($shape === '') {
                $shape = icct_nms_type_shape($old ?? ['icon' => $icon]);
            }
            if (!is_string($shape) || !isset(icct_nms_type_shapes()[$shape])) {
                throw new InvalidArgumentException('Choose a valid device shape.');
            }
            $portInput = $input['physical_ports'] ?? '';
            $ports =
                $portInput === ''
                    ? null
                    : icct_backend_topology_integer($portInput, 0, 65535, 'Number of ports');
            $snmpId = (int) ($old['snmp_id'] ?? 0);
            if (array_key_exists('snmp_id', $input)) {
                icct_backend_require_management(23);
                $snmpId = icct_backend_topology_integer($input['snmp_id'], 0, 2147483647, 'SNMP Options');
                if ($snmpId && !db_fetch_cell_prepared('SELECT id FROM automation_snmp WHERE id=?', [$snmpId])) {
                    throw new InvalidArgumentException('Choose an existing Cacti SNMP option set.');
                }
            }
            $protocols = $old['configured_protocols'] ?? $old['protocols'] ?? ($snmpId ? ['snmp'] : []);
            $disabledProtocols = array_values(array_diff($protocols, $old['protocols'] ?? $protocols));
            if (isset($input['type_protocol_picker'])) {
                $protocols = $input['type_protocols'] ?? [];
                if (!is_array($protocols)) {
                    throw new InvalidArgumentException('Choose supported protocols.');
                }
                $choices = icct_nms_device_type_protocol_choices();
                foreach ($protocols as $protocol) {
                    if (!is_string($protocol) || !isset($choices[$protocol]) || $protocol === 'tacacs') {
                        throw new InvalidArgumentException('Choose supported protocols.');
                    }
                }
                $protocols = array_values(array_unique($protocols));
                $disabledProtocols = $input['type_disabled_protocols'] ?? [];
                if (!is_array($disabledProtocols)) throw new InvalidArgumentException('Invalid protocol state.');
                foreach ($disabledProtocols as $protocol) {
                    if (!is_string($protocol) || !in_array($protocol, $protocols, true)) {
                        throw new InvalidArgumentException('Choose a configured protocol before disabling it.');
                    }
                }
                $disabledProtocols = array_values(array_unique($disabledProtocols));
                if (!is_realm_allowed(23) && !empty($old['snmp_id'])) {
                    $protocols = array_unique(array_merge($protocols, ['snmp']));
                    $disabledProtocols = array_diff($disabledProtocols, ['snmp']);
                }
                if (!in_array('snmp', $protocols, true)) {
                    $snmpId = 0;
                }
            }
            $sections = array_diff($protocols, ['snmp']);
            if (in_array('snmp', $protocols, true)) {
                $sections[] = 'snmp_discovery';
            }
            $protocolSettings = array_intersect_key($old['protocol_settings'] ?? [], array_flip($sections));
            $submittedSettings = $input['type_settings'] ?? [];
            if (!is_array($submittedSettings)) {
                throw new InvalidArgumentException('Invalid device type protocol settings.');
            }
            foreach ($submittedSettings as $section => $settings) {
                if (!in_array($section, $sections, true) || !is_array($settings)) {
                    throw new InvalidArgumentException('Choose a supported protocol before saving settings.');
                }
                $protocolSettings[$section] = icct_nms_protocol_preset_validate(
                    $section, $settings, $protocolSettings[$section] ?? [],
                );
            }
            $rackId = icct_backend_topology_integer($input['rack_id'] ?? $old['rack_id'] ?? 0, 0, 2147483647, 'Rack Name');
            if ($rackId && !db_fetch_cell_prepared('SELECT id FROM plugin_icct_nms_racks WHERE id=?', [$rackId])) {
                throw new InvalidArgumentException('Select a saved rack.');
            }
            $url = icct_backend_config_text($input['cross_launch_url'] ?? $old['cross_launch_url'] ?? '', 2048, 'Cross Launch URL', false);
            if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) ||
                !in_array(strtolower(parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))) {
                throw new InvalidArgumentException('Cross Launch URL must use HTTP or HTTPS.');
            }
            $notes = $input['notes'] ?? $old['notes'] ?? '';
            if (!is_string($notes) || mb_strlen($notes) > 148) {
                throw new InvalidArgumentException('Notes/Description must be at most 148 characters.');
            }
            $image = icct_nms_type_image_upload($file);
            $savedImage = $image ?: (empty($input['remove_image']) ? $old['image'] ?? '' : '');
            $modes = [];
            foreach (['network', 'rack', 'map'] as $view) {
                $mode = $input['display_' . $view] ?? '';
                if ($mode === '') {
                    $mode = $old['display_modes'][$view] ?? 'icon';
                }
                if (!in_array($mode, ['none', 'icon', 'image'], true)) {
                    throw new InvalidArgumentException(
                        'Choose None, Icon or Image for each topology view.',
                    );
                }
                if ($mode === 'image' && !$savedImage) {
                    throw new InvalidArgumentException(
                        'Upload a device image before choosing Image visibility.',
                    );
                }
                $modes[$view] = $mode;
            }
            $id = $id ?: bin2hex(random_bytes(8));
            $types[$id] = [
                'name' => $name,
                'category_id' => $category,
                'icon' => $icon,
                'shape' => $shape,
                'physical_ports' => $ports,
                'rack_id' => $rackId,
                'snmp_id' => $snmpId,
                'snmp_ids' => icct_nms_type_selected_ids($old ?? [], 'snmp_ids', 'snmp_id'),
                'automation_rule_ids' => icct_nms_type_selected_ids($old ?? [], 'automation_rule_ids', 'automation_rule_id'),
                'graph_rule_ids' => icct_nms_type_selected_ids($old ?? [], 'graph_rule_ids', 'graph_rule_id'),
                'protocols' => array_values(array_diff($protocols, $disabledProtocols)),
                'configured_protocols' => array_values($protocols),
                'protocol_settings' => $protocolSettings,
                'graph_rule_id' => $old['graph_rule_id'] ?? 0,
                'automation_rule_id' => $old['automation_rule_id'] ?? 0,
                'cross_launch_url' => $url,
                'notes' => $notes,
                'image' => $savedImage,
                'display_modes' => $modes,
            ];
            $observations = $old['discovery_methods'] ?? null;
            if (isset($input['type_discovery_present'])) {
                icct_backend_require_management(23);
                $observations = $input['type_discovery_methods'] ?? [];
                if (!is_array($observations) || array_filter($observations, 'is_string') !== $observations ||
                    array_diff($observations, ['cdp','lldp','arp','fdb','routes'])) {
                    throw new InvalidArgumentException('Invalid discovery methods.');
                }
            }
            if ($observations !== null && in_array('snmp', $protocols, true)) {
                $types[$id]['discovery_methods'] = array_values(array_unique($observations));
            }
            $diagnostics = $old['diagnostics'] ?? null;
            if (isset($input['type_diagnostics_present'])) {
                $methods = $input['diagnostic_tools'] ?? [];
                if (!is_array($methods) || array_filter($methods, 'is_string') !== $methods ||
                    array_diff($methods, array_keys(icct_backend_diag_available_labels()))) {
                    throw new InvalidArgumentException('Unsupported diagnostic method.');
                }
                $diagnostics = icct_backend_diag_profile_validate(
                    ['diagnostic_profile_name' => 'Device type defaults'] + $input, true
                );
                unset($diagnostics['name']);
            }
            if ($diagnostics !== null) $types[$id]['diagnostics'] = $diagnostics;
            $alarms = $old['alarms'] ?? [];
            if (isset($input['type_alarms'])) {
                $alarmInput = $input['type_alarms'];
                if (!is_array($alarmInput)) throw new InvalidArgumentException('Invalid alarm rules.');
                foreach (['fault_rules', 'passive_rules', 'netflow_rules'] as $group) {
                    // A rule editor that is absent from the page leaves its saved rules intact.
                    if (!array_key_exists($group, $alarmInput)) continue;
                    if (!is_string($alarmInput[$group])) throw new InvalidArgumentException('Invalid alarm rules.');
                    $rules = json_decode($alarmInput[$group], true, 64, JSON_THROW_ON_ERROR);
                    if ($group === 'fault_rules') {
                        $catalogue = icct_nms_fault_catalogue();
                        $alarms[$group] = icct_nms_fault_validate($rules, $catalogue,
                            array_map('intval', array_column($catalogue, 'template_id')));
                    } elseif ($group === 'passive_rules') {
                        $alarms[$group] = icct_nms_passive_fault_validate($rules);
                    } else {
                        $alarms[$group] = icct_nms_netflow_validate_rules($rules);
                    }
                }
            }
            if ($alarms) $types[$id]['alarms'] = $alarms;
            $portSettings = isset($input['type_port_settings'])
                ? icct_nms_validate_type_ports($input['type_port_settings'], (int) $ports)
                : ($old['port_settings'] ?? null);
            if ($portSettings && (!$portSettings['enabled'] || $portSettings['ports'])) {
                $types[$id]['port_settings'] = $portSettings;
            }
            if (isset($old['seed_key'])) {
                $types[$id]['seed_key'] = $old['seed_key'];
            }
        }
        if ($ownTransaction) {
            icct_backend_category_execute('START TRANSACTION');
            $transaction = true;
        }
        if (isset($input['graph_rule']) && !isset($input['graph_rule_ids_present']) && ($input['action'] ?? '') === 'save_type') {
            $types[$id]['graph_rule_id'] = icct_nms_save_graph_rule($input['graph_rule']);
            $types[$id]['graph_rule_ids'] = array_values(array_filter([$types[$id]['graph_rule_id']]));
        }
        if (isset($input['rule_choice']) && !isset($input['automation_rule_ids_present']) && ($input['action'] ?? '') === 'save_type') {
            $types[$id]['automation_rule_id'] = icct_nms_save_type_rule($input);
            $types[$id]['automation_rule_ids'] = array_values(array_filter([$types[$id]['automation_rule_id']]));
        }
        if (isset($input['new_snmp']) && ($input['action'] ?? '') === 'save_type') {
            if (!in_array('snmp', $protocols, true) || !is_array($input['new_snmp'])) {
                throw new InvalidArgumentException('Select SNMP before adding a polling option.');
            }
            $types[$id]['snmp_id'] = icct_nms_add_type_snmp_option($snmpId, $input['new_snmp']);
        }
        if (($input['action'] ?? '') === 'save_type') {
            if (isset($input['automation_rule_ids_present']) && ($input['rule_choice'] ?? '') === 'new') {
                $input['automation_rule_ids'][] = icct_nms_save_type_rule($input);
            }
            if (isset($input['graph_rule_ids_present'], $input['graph_rule'])) {
                $draft = json_decode($input['graph_rule'], true, 32, JSON_THROW_ON_ERROR);
                if (($draft['choice'] ?? '') === 'new') $input['graph_rule_ids'][] = icct_nms_save_graph_rule($input['graph_rule']);
            }
            if (isset($input['snmp_ids_present'], $input['new_snmp'])) $input['snmp_ids'] = [$types[$id]['snmp_id']];
            if (!isset($input['snmp_ids_present']) && isset($input['snmp_id'])) $types[$id]['snmp_ids'] = array_values(array_filter([$types[$id]['snmp_id']]));
            $types[$id] = icct_nms_type_store_selections($types[$id], $input);
            icct_nms_type_save_selected_edits($types[$id], $input);
            $types[$id]['snmp_id'] = icct_nms_type_snmp_bundle($id, $types[$id]);
        }
        $json = json_encode($types, JSON_THROW_ON_ERROR);
        if (strlen($json) > ICCT_NMS_TYPE_CATALOGUE_MAX_BYTES) {
            throw new InvalidArgumentException('The device type catalogue is full.');
        }
        if (isset($input['core_options']) && ($input['action'] ?? '') === 'save_type') {
            icct_nms_update_type_snmp_options($snmpId, $input['core_options']);
        }
        if ($reclassify) {
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_device_classification c JOIN host h ON h.id=c.host_id SET ' .
                    'c.category_id=?,c.device_type=?,c.updated_by=?,c.updated_at=NOW() WHERE c.category_id=? AND ' .
                    'c.device_type=?',
                [
                    $category,
                    $name,
                    icct_backend_current_user_id(),
                    $old['category_id'],
                    $old['name'],
                ],
            );
        }
        icct_backend_category_execute(
            'INSERT INTO plugin_icct_nms_meta(meta_key,meta_value,updated_at) VALUES(?,?,NOW()) ON ' .
                'DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=NOW()',
            ['device_type_profiles', $json],
        );
        if (isset($types[$id]) && $old && (int) ($old['snmp_id'] ?? 0) !== (int) $types[$id]['snmp_id']) {
            icct_backend_category_execute(
                "UPDATE automation_networks n JOIN plugin_icct_nms_meta m
                 ON m.meta_key=CONCAT('discovery_network_',n.id)
                 SET n.snmp_id=? WHERE JSON_VALUE(m.meta_value,'$.onboard_type')=?",
                [(int) $types[$id]['snmp_id'], $id],
            );
        }
        if ($transaction) {
            icct_backend_category_execute('COMMIT');
            $transaction = false;
        }
        if (
            $old &&
            !empty($old['image']) &&
            ($types[$id]['image'] ?? '') !== $old['image'] &&
            preg_match('/^uploads\/[a-f0-9]{32}\.png$/D', $old['image'])
        ) {
            $used = false;
            foreach ($types as $remaining) {
                if (($remaining['image'] ?? '') === $old['image']) {
                    $used = true;
                }
            }
            if (!$used) {
                @unlink(__DIR__ . '/../../shared/assets/images/device-types/' . $old['image']);
            }
        }
        return ($input['action'] ?? '') === 'delete_type'
            ? 'Device type deleted.'
            : ($old
                ? 'Device type updated.'
                : 'Device type added.');
    } catch (Throwable $e) {
        if ($transaction) {
            icct_backend_category_execute('ROLLBACK');
        }
        if ($image) {
            @unlink(__DIR__ . '/../../shared/assets/images/device-types/' . $image);
        }
        throw $e;
    } finally {
        db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

/** Detect edits in the native Automation editor between opening and saving a preset. */
function icct_nms_rule_revision(array $rule): string
{
    $values = [];
    foreach (['id','host_template','availability_method','sysDescr','sysName','sysOid'] as $key) {
        $values[] = (string) $rule[$key];
    }
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
}

function icct_nms_save_type_rule(array $input): int
{
    icct_backend_require_management(23);
    $choice = $input['rule_choice'];
    if ($choice === '') return 0;
    $id = $choice === 'new' ? 0 : icct_backend_topology_integer($choice, 1, 2147483647, 'Device Rule');
    $old = $id ? db_fetch_row_prepared('SELECT * FROM automation_templates WHERE id=? FOR UPDATE', [$id]) : [];
    if ($id && (!$old || ($input['rule_revision'] ?? '') !== icct_nms_rule_revision($old))) {
        throw new InvalidArgumentException('The Cacti device rule changed. Reopen the preset to load the current rule.');
    }
    $fields = $input['device_rule'] ?? [];
    $template = icct_backend_topology_integer($fields['host_template'] ?? '', 1, 2147483647, 'Device Template');
    $availability = icct_backend_topology_integer($fields['availability_method'] ?? '', 0, 255, 'Availability Method');
    if (!db_fetch_cell_prepared('SELECT id FROM host_template WHERE id=?', [$template]) ||
        !isset($GLOBALS['availability_options'][$availability])) {
        throw new InvalidArgumentException('Select a valid Cacti device template and availability method.');
    }
    $save = ['id' => $id, 'host_template' => $template, 'availability_method' => $availability];
    foreach (['sysDescr' => 255, 'sysName' => 128, 'sysOid' => 60] as $key => $limit) {
        $value = $fields[$key] ?? null;
        if (!is_string($value) || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException("Invalid device rule match for $key.");
        }
        if ($key === 'sysDescr') {
            $value = $old && $value === htmlspecialchars_decode($old[$key] ?? '', ENT_QUOTES)
                ? $old[$key] : filter_var($value, FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            if (mb_strlen($value) > $limit) throw new InvalidArgumentException('System Description Match is too long after Cacti encoding.');
        }
        $save[$key] = $value;
    }
    if ($id && icct_nms_rule_revision($save) === icct_nms_rule_revision($old)) return $id;
    $saved = sql_save($save, 'automation_templates');
    if (!$saved) throw new RuntimeException('Cacti could not save the device rule.');
    return (int) $saved;
}
