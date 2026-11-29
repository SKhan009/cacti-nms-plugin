<?php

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
function icct_nms_resolve_device_type($category, $name)
{
    $name = icct_backend_classification_text($name, 150);
    if ($name === '') {
        return '';
    }
    foreach (icct_nms_device_types() as $profile) {
        if ((int) $profile['category_id'] === (int) $category && $profile['name'] === $name) {
            return $name;
        }
    }
    throw new InvalidArgumentException('Choose a saved device type for the selected segment.');
}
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
/** Save field-level changes to the displayed (first in sequence) core options. */
function icct_nms_update_type_snmp_options(int $preset, $changes): void
{
    global $fields_snmp_item_with_retry;
    icct_backend_require_management(23);
    if (!$preset || !is_array($changes)) throw new InvalidArgumentException('Choose a valid SNMP preset.');
    $items = db_fetch_assoc_prepared('SELECT id,snmp_version FROM automation_snmp_items
        WHERE snmp_id=? ORDER BY sequence,id FOR UPDATE', [$preset]);
    $versions = [];
    foreach ($items as $item) {
        $versions[(int) $item['snmp_version']] ??= (int) $item['id'];
    }
    foreach ($changes as $id => $fields) {
        $version = array_search($id, $versions, true);
        if (!$version || !is_array($fields)) throw new InvalidArgumentException('The SNMP preset changed. Reload its options.');
        $allowed = ['snmp_port', 'snmp_timeout', 'snmp_retries', 'max_oids'];
        if ($version > 1) $allowed[] = 'bulk_walk_size';
        $allowed = array_merge($allowed, $version === 3
            ? ['snmp_auth_protocol','snmp_username','snmp_password','snmp_priv_protocol','snmp_priv_passphrase','snmp_context','snmp_engine_id']
            : ['snmp_community']);
        $columns = [];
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
            $columns[] = "$key=?";
            $values[] = $value;
        }
        if ($columns) {
            $values[] = $id;
            $values[] = $preset;
            icct_backend_category_execute('UPDATE automation_snmp_items SET ' . implode(',', $columns) .
                ' WHERE id=? AND snmp_id=?', $values);
        }
    }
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
                'SELECT COUNT(*) FROM plugin_icct_nms_device_classification WHERE category_id=? AND device_type=?',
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
                        'SELECT host_id FROM plugin_icct_nms_device_classification WHERE category_id=? AND device_type=?',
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
            $protocols = $old['protocols'] ?? ($snmpId ? ['snmp'] : []);
            if (isset($input['type_protocol_picker'])) {
                $protocols = $input['type_protocols'] ?? [];
                if (!is_array($protocols)) {
                    throw new InvalidArgumentException('Choose supported protocols.');
                }
                $choices = icct_nms_protocol_choices();
                foreach ($protocols as $protocol) {
                    if (!is_string($protocol) || !isset($choices[$protocol]) || $protocol === 'tacacs') {
                        throw new InvalidArgumentException('Choose supported protocols.');
                    }
                }
                $protocols = array_values(array_unique($protocols));
                if (!is_realm_allowed(23) && !empty($old['snmp_id'])) {
                    $protocols = array_unique(array_merge($protocols, ['snmp']));
                }
                if (!in_array('snmp', $protocols, true)) {
                    $snmpId = 0;
                }
            }
            $sections = array_diff($protocols, ['snmp']);
            if (in_array('snmp', $protocols, true)) {
                $sections[] = 'snmp_notifications';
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
                $protocolSettings[$section] = icct_nms_protocol_preset_validate($section, $settings);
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
                'protocols' => array_values($protocols),
                'protocol_settings' => $protocolSettings,
                'cross_launch_url' => $url,
                'notes' => $notes,
                'image' => $savedImage,
                'display_modes' => $modes,
            ];
            if (isset($old['seed_key'])) {
                $types[$id]['seed_key'] = $old['seed_key'];
            }
        }
        $json = json_encode($types, JSON_THROW_ON_ERROR);
        if (strlen($json) > 60000) {
            throw new InvalidArgumentException('The device type catalogue is full.');
        }
        if ($ownTransaction) {
            icct_backend_category_execute('START TRANSACTION');
            $transaction = true;
        }
        if (isset($input['core_options']) && ($input['action'] ?? '') === 'save_type') {
            icct_nms_update_type_snmp_options($snmpId, $input['core_options']);
        }
        if ($reclassify) {
            icct_backend_category_execute(
                'UPDATE plugin_icct_nms_device_classification SET ' .
                    'category_id=?,device_type=?,updated_by=?,updated_at=NOW() WHERE category_id=? AND ' .
                    'device_type=?',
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
