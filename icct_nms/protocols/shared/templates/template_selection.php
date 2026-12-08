<?php
require_once __DIR__.'/../services/template_selection.php';
require_once __DIR__.'/../../'.$templateProtocol.'/services/'.$templateProtocol.'_template_selection.php';
$templateCatalogue='icct_nms_'.$templateProtocol.'_template_catalogue';
$templateValidate='icct_nms_'.$templateProtocol.'_validate_selection';
$templateHash='icct_nms_'.$templateProtocol.'_template_hash';
$catalogue=$templateCatalogue();
$selection=$templateSettings['template_links'] ?? icct_nms_protocol_default_template_selection($templateProtocol);
$selection['devices']=$selection['devices'] ?? [$templateHash('device')];
$field=$templateProtocol.'_template_links';
if (($failedProtocol ?? '')===$templateProtocol && isset($_POST[$field])) {
    try { $selection=$templateValidate($_POST[$field]); } catch (Throwable $error) {}
}
$protocolLabel=$templateProtocol==='ntp'?'NTP':'NetFlow';
?>
<div class="netflow-template-editor" data-netflow-template-editor data-protocol-label="<?= $protocolLabel ?>">
    <input type="hidden" data-template-value name="<?= $field ?>" value="<?= icct_nms_h(json_encode($selection,JSON_THROW_ON_ERROR)) ?>">
    <script type="application/json" data-template-catalogue><?= json_encode($catalogue,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
    <?php $groups=['data'=>'Data Templates','graphs'=>'Graph Templates','queries'=>'Data Queries'];
    $groups=['devices'=>'Device Template']+$groups;
    foreach ($groups as $kind=>$label): ?>
    <div class="field netflow-template-group" data-template-group="<?= $kind ?>" <?= $kind==='devices' ? 'data-single="true"' : '' ?>>
        <label class="netflow-label-help" for="<?= $templateProtocol ?>-add-<?= $kind ?>"><?= $label ?>
            <span class="field-info" role="img" tabindex="0" aria-label="About <?= $label ?>" data-tooltip="Choose installed Cacti items for new devices. Graphs include their required data templates. Indexed queries need discovered rows; other templates may need device-specific inputs in Cacti. Existing devices are unchanged.">ⓘ</span>
        </label>
        <div class="syslog-keyword-box">
            <div class="syslog-keyword-chips" data-template-chips>
            <?php foreach ($selection[$kind] as $hash): if (!isset($catalogue[$kind][$hash])) continue; $item=$catalogue[$kind][$hash]; ?>
                <span class="syslog-keyword-chip"><a href="<?= icct_nms_h($item['url']) ?>"><?= icct_nms_h($item['name']) ?></a></span>
            <?php endforeach; ?>
            </div>
            <span class="select-wrap"><select id="<?= $templateProtocol ?>-add-<?= $kind ?>" aria-label="<?= $protocolLabel ?> Add <?= $label ?>" data-template-add><option value="">Add…</option></select></span>
        </div>
    </div>
    <?php endforeach; ?>
</div>
