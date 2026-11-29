<?php
$portSettings = $editingType['port_settings'] ?? ['enabled'=>true, 'ports'=>[]];
if (isset($typeValues['type_port_settings'])) {
    $retry = json_decode((string) $typeValues['type_port_settings'], true);
    if (is_array($retry['ports'] ?? null) && is_bool($retry['enabled'] ?? null)) $portSettings = $retry;
}
$interfaces = ['default'=>['key'=>'default', 'index'=>'—', 'name'=>'All other ports']];
if ($editingType) {
    $hosts = db_fetch_assoc_prepared("SELECT h.* FROM host h JOIN plugin_icct_nms_device_classification c
        ON c.host_id=h.id WHERE h.deleted='' AND c.category_id=? AND c.device_type=? ORDER BY h.id",
        [$editingType['category_id'], $editingType['name']]);
    foreach ($hosts as $host) {
        if (!is_device_allowed($host['id'])) continue;
        $observed = icct_nms_config_ports_view($host)['ports'];
        foreach (icct_nms_port_slots($observed, 0)['ports'] as $port) {
            $key = $port['index'] . ':' . $port['name'];
            $interfaces[$key] = ['key'=>$key] + array_intersect_key($port, array_flip(['index','name','panel_port','hardware']));
        }
    }
}
foreach ($portSettings['ports'] as $key=>$row) {
    if (str_starts_with((string) $key, 'slot:') || isset($interfaces[$key]) || !is_array($row) || !is_string($row['name'] ?? null)) continue;
    $index = (int) $key;
    $interfaces[$key] = ['key'=>$key,'index'=>$index,'name'=>$row['name'],'hardware'=>$index > 2147483647];
}
?>
<input type="hidden" id="type-port-settings" form="device-type-editor" name="type_port_settings"
    value="<?= icct_nms_h(json_encode($portSettings, JSON_THROW_ON_ERROR)) ?>">
<?php require __DIR__ . '/../../ports/templates/port_controls.php'; ?>
<script type="application/json" id="port-observations"><?= json_encode(['ports'=>array_values($interfaces),'fresh'=>true], JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
