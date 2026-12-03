<?php /** Prepared device settings retain wizard state until the final creation step. */
$deviceGraphs = isset($generationWork['plans'][3])
    ? icct_mib_graph_groups($generationWork['plans'][3]['records'])
    : [];
$deviceRecords = $generationWork['plans'][3]['records'] ?? [];
$deviceDefaults = icct_mib_device_core_defaults($generationBundle, $deviceRecords);
$deviceOptions = icct_mib_device_graph_options($generationBundle, $deviceRecords);
$deviceChosen = array_values(array_intersect($readyDraft['device_template']['graphs'] ?? $deviceDefaults['graphs'], array_keys($deviceOptions)));
$deviceName = $readyDraft['device_template']['name'] ?? $deviceDefaults['name'];
$deviceFields = icct_mib_device_core_fields();
$deviceClass = $readyDraft['device_template']['class'] ?? '' ?: $deviceDefaults['class'];
$deviceQueryChoices = icct_mib_device_queries();
$deviceSelectedQueries = $readyDraft['device_template']['queries'] ?? $deviceDefaults['queries'];
$deviceSources = [];
foreach ($deviceChosen as $key) {
    $deviceSources = array_merge($deviceSources, $deviceOptions[$key]['sources'] ?? []);
}
$deviceSourceCount = count(array_unique($deviceSources)); ?>
<input
    type="hidden"
    name="prepared_review"
    value="1">
<div
    class="mib-prepared-review mib-device-review"
    data-prepared-review
    data-graph-review
    data-device-review
    data-graphs-ready="<?= $deviceGraphs ? '1' : '0' ?>">
    <input
        type="hidden"
        name="device_graphs"
        value="<?= icct_nms_h(json_encode($deviceChosen)) ?>">
    <div
        class="mib-device-information"
        role="status">
        <svg
            viewBox="0 0 20 20"
            aria-hidden="true">
            <circle
                cx="10"
                cy="10"
                r="8" />
            <path d="M10 9v5M10 6v.5" />
        </svg>
        <span data-device-information>This optional device template groups the selected graph
            templates for devices that expose the required MIB objects.</span>
    </div>
    <div class="mib-device-details">
        <header class="mib-graph-heading">
            <h2 data-device-title><?= icct_nms_h($deviceName) ?></h2>
            <div class="mib-device-edit-actions">
                <button type="button" class="button mib-graph-edit" aria-label="Edit device template"
                    data-tooltip="Edit device template" data-device-edit>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16-1 5 5-1L20 8l-4-4L4 16zm10-10 4 4"/></svg>
                </button>
                <button type="button" class="button" data-device-cancel hidden>Cancel</button>
                <button type="submit" form="mibAddForm" name="action" value="add_generated"
                    class="button primary" data-device-save hidden>Save</button>
            </div>
        </header>
        <div class="mib-device-native-fields" hidden>
            <label class="field">
                <span
                    class="field-label"
                    data-field-help="<?= icct_nms_h($deviceFields['name']['help']) ?>">Device Template Name *</span>
                <input
                    name="device_name"
                    aria-label="Device Template Name"
                    value="<?= icct_nms_h($deviceName) ?>"
                    maxlength="<?= $deviceFields['name']['max_length'] ?>"
                    required>
            </label>
            <?php if (
                isset($deviceFields['class'])
            ): ?>
                <label class="field">
                    <span
                        class="field-label"
                        data-field-help="<?= icct_nms_h($deviceFields['class']['help']) ?>"><?= icct_nms_h($deviceFields['class']['label']) ?></span>
                    <select
                        name="device_class"
                        aria-label="Device Template Class">
                        <option value="">Select Class</option>
                        <?php foreach (
                            $deviceFields['class']['choices'] as $key => $label
                        ): ?>
                            <option
                                value="<?= icct_nms_h($key) ?>"
                                <?= (string) $key === $deviceClass ? 'selected' : '' ?>><?= icct_nms_h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
        </div>
        <dl class="mib-device-counts">
            <div>
                <dt>Device Class</dt>
                <dd>
                    <span data-device-class-label><?= icct_nms_h($deviceFields['class']['choices'][$deviceClass] ?? '—') ?></span>
                </dd>
            </div>
            <div>
                <dt>Data Source Templates</dt>
                <dd data-device-source-count><?= $deviceSourceCount ?></dd>
            </div>
            <div>
                <dt>Graph Templates</dt>
                <dd data-device-count><?= count($deviceChosen) ?></dd>
            </div>
            <div>
                <dt>Device Templates</dt>
                <dd data-device-template-count>1</dd>
            </div>
        </dl>
        <header class="mib-device-associated-heading">
            <h3>Associated Graph Templates</h3>
            <label class="mib-device-select-all" hidden>
                <input
                    type="checkbox"
                    data-device-all> Select all
            </label>
        </header>
        <label class="field mib-device-search" hidden>
            <span class="sr-only">Search graph templates</span>
            <input
                type="search"
                data-device-search
                placeholder="Search With Template Name">
        </label>
        <div
            data-device-graphs
            class="mib-device-associated-list">
            <?php
            $position = 0;
foreach (
    $deviceOptions as $option
): ?>
                <?php $graphDisplayName = icct_mib_graph_display_name($option['name']); ?>
                <label class="mib-device-graph-row">
                    <input
                        type="checkbox"
                        hidden
                        disabled
                        value="<?= icct_nms_h($option['key']) ?>"
                        data-device-graph
                        data-device-queries="<?= icct_nms_h(json_encode($option['queries'])) ?>"
                        data-device-pending-queries="<?= icct_nms_h(json_encode($option['pending_queries'])) ?>"
                        data-device-sources="<?= icct_nms_h(json_encode($option['sources'])) ?>"
                        data-device-search-name="<?= icct_nms_h($graphDisplayName) ?>"
                        <?= in_array($option['key'], $deviceChosen, true) ? 'checked' : '' ?>>
                    <span class="mib-device-graph-name"><?= ++$position ?>) &nbsp;<?= icct_nms_h($graphDisplayName) ?></span>
                    <span class="mib-device-origin"><?= icct_nms_h($option['source']) ?></span>
                </label>
            <?php endforeach;
?>
        </div>
        <p
            data-device-empty
            hidden>No matching graph templates.</p>
        <div data-device-query-fields hidden>
        <h3 class="mib-device-query-heading">
            Associated Data Queries
                <span
                    class="field-info section-help heading-help"
                    tabindex="0"
                    role="img"
                    aria-label="Graph selections and data queries are saved as native Cacti device-template associations."
                    data-tooltip="Graph selections and data queries are saved as native Cacti device-template associations.">ⓘ</span>
        </h3>
        <input
            type="hidden"
            name="device_queries"
            value="<?= icct_nms_h(json_encode($deviceSelectedQueries)) ?>">
        <div data-device-query-list></div>
        <span
            class="field-info section-help"
            data-device-query-empty
            tabindex="0"
            role="img"
            aria-label="Selected graphs use direct SNMP polling; no data query is required."
            data-tooltip="Selected graphs use direct SNMP polling; no data query is required.">ⓘ</span>
        <div class="mib-device-query-add">
            <label class="field">
                <span
                    class="field-label"
                    data-field-help="Associate an installed Cacti data query with this prepared device template.">Add Data Query</span>
                <select
                    data-device-query-choice
                    aria-label="Add Data Query">
                    <option value="">Select Data Query</option>
                    <?php foreach (
                        $deviceQueryChoices as $key => $label
                    ): ?>
                        <option value="<?= $key ?>"><?= icct_nms_h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button
                type="button"
                class="button"
                data-device-query-add>Add</button>
        </div>
        </div>
    </div>
</div>
