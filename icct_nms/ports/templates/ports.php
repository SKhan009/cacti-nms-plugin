<!-- Port rows retain stable identifiers for selection, monitoring and device navigation. -->
<section
    id="device-ports"
    class="device-ports"
    hidden>
    <p
        id="port-error"
        role="status"
        hidden></p>
    <?php
    $portObservations = $id ? icct_nms_config_ports_view($old, true)
        : ['ports' => [], 'fresh' => false, 'collected' => 0, 'source' => '', 'message' => ''];
    $portSettings = $id ? icct_nms_port_monitoring($id, $portObservations) : ['enabled' => true, 'ports' => []];
    ?>
    <form
        method="post"
        id="port-monitor-form">
        <?php icct_nms_token(); ?>
        <input
            type="hidden"
            name="action"
            value="ports">
        <input
            type="hidden"
            name="port_settings"
            value="<?= icct_nms_h(json_encode($portSettings, JSON_THROW_ON_ERROR)) ?>">
        <?php require __DIR__ . '/port_controls.php'; ?>
    </form>
    <script
        type="application/json"
        id="port-observations"><?= json_encode(
            $portObservations,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE,
        ) ?></script>
</section>
