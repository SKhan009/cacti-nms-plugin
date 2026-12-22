<?php /** Device type forms share the same field definitions as server-side validation. */
$segmentNames = array_column($segments, 'name', 'id');
$sort = ($_GET['sort'] ?? '') === 'desc' ? 'desc' : 'asc';
uasort($deviceTypes, static function ($a, $b) use ($sort) {
    $cmp = strnatcasecmp($a['name'], $b['name']) ?: $a['category_id'] <=> $b['category_id'];
    return $sort === 'desc' ? -$cmp : $cmp;
});
$perPage = in_array((int) ($_GET['per_page'] ?? 10), [10, 25, 50, 100], true)
    ? (int) ($_GET['per_page'] ?? 10)
    : 10;
$typeSearch = is_string($_GET['type_search'] ?? null) ? mb_substr(trim($_GET['type_search']), 0, 150) : '';
$matchingTypes = $typeSearch === '' ? $deviceTypes : array_filter(
    $deviceTypes,
    static fn($type) => mb_stripos($type['name'] . ' ' . ($segmentNames[$type['category_id']] ?? 'None'), $typeSearch) !== false,
);
$total = count($matchingTypes);
$pages = max(1, (int) ceil($total / $perPage));
$page = max(1, min($pages, (int) ($_GET['page'] ?? 1)));
$rows = array_slice($matchingTypes, ($page - 1) * $perPage, $perPage, true);
$listUrl = static fn ($params) => 'presets/controllers/presets.php?' . http_build_query($params + [
    'tab' => 'device-type', 'per_page' => $perPage, 'sort' => $sort, 'type_search' => $typeSearch,
]);
$pageUrl = static fn ($n) => $listUrl(['page' => $n]); ?>
<?php if ($management): ?>
    <?php
    $editorId = $typeValues['type_id'] ?? ($_GET['edit_type'] ?? '');
    $editorId = is_string($editorId) ? $editorId : '';
    $editingType = $deviceTypes[$editorId] ?? [];
    $openType = $typeEditing || $editorId === 'new' || $editingType;
    $selectedProtocols = $typeEditing ? ($typeValues['type_protocols'] ?? []) :
        ($editingType['configured_protocols'] ?? $editingType['protocols'] ?? (!empty($editingType['snmp_id']) ? ['snmp'] : []));
    $selectedProtocols = is_array($selectedProtocols) ? $selectedProtocols : [];
    $enabledProtocols = $typeEditing ? array_values(array_diff($selectedProtocols, (array) ($typeValues['type_disabled_protocols'] ?? []))) : ($editingType['protocols'] ?? $selectedProtocols);
    ?>
    <div class="device-type-editor" id="device-type-shell" <?= $openType ? '' : 'hidden' ?>>
    <form
        method="post"
        enctype="multipart/form-data"
        id="device-type-editor">
        <?php icct_nms_token(); ?>
        <input
            type="hidden"
            name="action"
            value="save_type">
        <input
            type="hidden"
            name="type_id"
            value="<?= icct_nms_h($typeValues['type_id'] ?? '') ?>">
        <div class="titlebar">
            <div>
                <h2 id="type-editor-title"><?= $editingType ? 'Edit Device Type' : 'Add Device Type' ?></h2>
                <p id="type-editor-name" class="type-editor-subtitle" <?= $editingType ? '' : 'hidden' ?>><?= icct_nms_h($editingType['name'] ?? '') ?></p>
            </div>
            <div class="title-actions">
                <button type="button" class="button" id="cancel-device-type">Cancel</button>
                <button type="submit" class="button primary" id="save-device-type">Save</button>
            </div>
        </div>
        <p id="type-save-error" class="preset-error" role="alert" tabindex="-1" hidden></p>
        <nav class="steps" aria-label="Device type configuration">
            <ol>
                <?php foreach (['Basic Information', 'Protocol Config', 'Device Rule', 'Graph Rule', 'Port Config', 'Alarms'] as $index => $stepName): ?>
                    <li class="<?= $index === 0 ? 'current' : '' ?>">
                        <button type="button" data-type-step="<?= $index ?>" aria-controls="type-panel-<?= $index ?>">
                            <span class="step-marker" aria-hidden="true"></span>
                            <span><?= icct_nms_h($stepName) ?><small><?= $index + 1 ?>/6</small></span>
                        </button>
                    </li>
                <?php endforeach; ?>
            </ol>
        </nav>
        <section data-type-panel id="type-panel-0">
        <h3>Basic Information</h3>
        <div class="form-grid">
            <label class="field">
                <span
                    class="field-label"
                    data-field-help="Name used to identify this device type in presets and Device Mgmt. Maximum 150 characters.">Device Type Name *</span>
                <input
                    name="type_name"
                    maxlength="150"
                    required
                    placeholder="Enter Device Type Name"
                    value="<?= icct_nms_h($typeValues['type_name'] ?? '') ?>">
            </label>
            <label class="field">
                <span
                    class="field-label"
                    data-field-help="Segment this device type belongs to. Choose None to leave it unassigned.">Segment</span>
                <span class="select-wrap">
                <select name="category_id" data-searchable-template="Segment">
                    <option value="0">None</option>
                    <?php foreach (
                        $segments as $segment
                    ): ?>
                        <option
                            value="<?= (int) $segment['id'] ?>"
                            <?= (int) ($typeValues['category_id'] ?? $editingType['category_id'] ?? 0) === (int) $segment['id'] ? 'selected' : '' ?>><?= icct_nms_h($segment['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                </span>
            </label>
            <div class="field icon-picker">
                <span
                    class="field-label"
                    id="icon-picker-label"
                    data-field-help="Icon used for devices of this type when the view display type is set to Icon.">Icon</span>
                <input
                    type="hidden"
                    name="icon"
                    value="<?= icct_nms_h($typeValues['icon'] ?? '') ?>">
                <button
                    type="button"
                    id="icon-picker-toggle"
                    class="select-wrap"
                    aria-labelledby="icon-picker-label icon-picker-value"
                    aria-haspopup="listbox"
                    aria-expanded="false"
                    aria-controls="icon-picker-grid">
                    <img
                        id="device-type-icon-preview"
                        alt=""
                        hidden>
                    <span id="icon-picker-value">Select Icon</span>
                </button>
                <div
                    id="icon-picker-grid"
                    role="listbox"
                    aria-labelledby="icon-picker-label"
                    hidden>
                    <?php foreach (
                        icct_nms_type_icons() as $icon => $label
                    ): ?>
                        <button
                            type="button"
                            role="option"
                            aria-label="<?= icct_nms_h($label) ?>"
                            aria-selected="<?= ($typeValues['icon'] ?? '') === $icon ? 'true' : 'false' ?>"
                            data-icon="<?= icct_nms_h($icon) ?>"
                            data-icon-label="<?= icct_nms_h($label) ?>"
                            data-icon-asset="<?= icct_nms_h(icct_nms_type_icon_asset($icon)) ?>"
                            title="<?= icct_nms_h($label) ?>">
                            <img
                                src="<?= icct_nms_h(icct_nms_type_icon_asset($icon)) ?>"
                                alt="">
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>
            <label class="field">
                <span
                    class="field-label"
                    data-field-help="Optional physical port count for devices of this type. Enter a whole number from 0 to 65535.">No. of Ports</span>
                <input
                    name="physical_ports"
                    type="number"
                    min="0"
                    max="65535"
                    placeholder="Optional (0–65535)"
                    value="<?= icct_nms_h($typeValues['physical_ports'] ?? '') ?>">
            </label>
        </div>
        <div class="form-grid">
            <?php
            $rackOptions = [0 => 'Unassigned'];
            foreach (($typeRacks ?? []) as $rack) {
                $rackOptions[$rack['id']] = $rack['name'];
            }
            icct_nms_select('Rack Name', 'rack_id', $rackOptions, $typeValues['rack_id'] ?? $editingType['rack_id'] ?? 0, 'data-searchable-template="Rack"');
            icct_nms_input('Cross Launch URL', 'cross_launch_url', $typeValues['cross_launch_url'] ?? '', 'url', 'maxlength="2048" placeholder="https://device-hostname"');
            ?>
        </div>
        <label class="field notes">
            <span class="field-label">Notes/Description</span>
            <textarea name="notes" maxlength="148"><?= icct_nms_h($typeValues['notes'] ?? '') ?></textarea>
        </label>
        <section
            class="type-visibility"
            aria-label="Topology visibility">
            <h3>Visibility</h3>
            <div class="form-grid">
                <?php foreach (
                    ['network' => 'Network Topology', 'rack' => 'Rack View'] as $view => $label
                ): ?>
                    <label class="field">
                        <span
                            class="field-label"
                            data-field-help="Choose how this device type appears in <?= icct_nms_h($label) ?>: None, its selected icon, or its uploaded image."><?= $label ?></span>
                        <span class="select-wrap">
                        <select name="display_<?= $view ?>">
                            <option value="">Select display type</option>
                            <?php foreach (
                                ['none' => 'None', 'icon' => 'Icon', 'image' => 'Image'] as $mode => $text
                            ): ?>
                                <option
                                    value="<?= $mode ?>"
                                    <?= ($typeValues['display_' . $view] ?? '') === $mode ? 'selected' : '' ?>><?= $text ?></option>
                            <?php endforeach; ?>
                        </select>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="type-shape-section">
            <h3 data-field-help="Shape used to represent devices of this type in the topology view.">Device Shape</h3>
            <fieldset class="type-shape-options">
                <legend class="sr-only">Device Shape</legend>
                <?php foreach (
                    icct_nms_type_shapes() as $shape => $label
                ): ?>
                    <label class="type-shape-choice">
                        <input
                            type="radio"
                            name="shape"
                            value="<?= $shape ?>"
                            <?= ($typeValues['shape'] ?? 'rectangle') === $shape ? 'checked' : '' ?>>
                        <span
                            class="device-shape-symbol shape-<?= $shape ?>"
                            aria-hidden="true"></span>
                        <span><?= $label ?></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
        </section>
        <section class="type-image-upload">
            <h3>Device Type Image <span
                    class="field-info section-help"
                    tabindex="0"
                    role="img"
                    aria-label="Maximum file size: 500 KB. Supported formats: .jpg, .png, .webp."
                    data-tooltip="Maximum file size: 500 KB. Supported formats: .jpg, .png, .webp.">ⓘ</span>
            </h3>
            <label class="button primary type-upload-button">Upload <span aria-hidden="true">+</span>
                <input
                    type="file"
                    name="device_image"
                    accept="image/png,image/jpeg,image/webp"
                    aria-label="Upload device type image">
            </label>
            <span id="type-upload-name"></span>
            <input type="hidden" name="remove_image" value="<?= empty($typeValues['remove_image']) ? '0' : '1' ?>">
            <div class="type-image-preview">
                <img id="type-upload-preview" alt="Device type image preview" hidden>
                <button type="button" id="type-remove-image" aria-label="Remove device type image" title="Remove device type image" hidden>×</button>
            </div>
        </section>
        </section>
        <input type="hidden" name="type_protocol_picker" value="1">
    </form>
        <section data-type-panel id="type-panel-1" data-selected="<?= icct_nms_h(json_encode($selectedProtocols)) ?>" data-enabled="<?= icct_nms_h(json_encode($enabledProtocols)) ?>" hidden>
            <?php if ($openType):
                $typeProtocolSettings = $editingType['protocol_settings'] ?? [];
                $retrySections = [];
                foreach ((array) ($typeValues['type_settings'] ?? []) as $section => $submitted) {
                    $parent = $section === 'snmp_discovery' ? 'snmp' : $section;
                    if (!isset(icct_nms_protocol_choices()[$parent]) || $parent === 'tacacs' ||
                        !in_array($parent, $selectedProtocols, true) || !is_array($submitted)) continue;
                    $fields = icct_nms_protocol_preset_fields($section);
                    if ($section === 'ntp') $submitted = icct_nms_ntp_form_values($submitted);
                    if ($section === 'ntp') $fields = array_merge($fields, icct_nms_ntp_optional_fields(), ['ntp_method', 'retention_days', 'ntp_preset_id']);
                    if ($section === 'syslog') $fields[] = 'console_refresh_seconds';
                    $draft = array_intersect_key(array_filter($submitted, 'is_scalar'), array_flip($fields));
                    if ($section === 'ntp' && isset($submitted['ntp_graph_selection'])) $draft['graphs'] = array_values(array_filter((array) ($submitted['graphs'] ?? []), 'is_string'));
                    if (isset($draft['ntp_method'])) $draft['method'] = $draft['ntp_method'];
                    $typeProtocolSettings[$section] = $draft + ($typeProtocolSettings[$section] ?? []);
                    $retrySections[] = $section;
                }
                $typeProtocolEditor = true;
                require __DIR__ . '/../../protocols/shared/templates/protocol_presets.php';
                ?>
                <button type="button" class="add-protocol" id="add-diagnostics" aria-haspopup="dialog"
                    aria-controls="diagnostics-picker" aria-expanded="false">+ Add Diagnostics</button>
                <dialog id="diagnostics-picker" class="protocol-picker" aria-labelledby="diagnostics-picker-title">
                    <h2 class="protocol-picker-title" id="diagnostics-picker-title" tabindex="-1" autofocus>Select diagnostics</h2>
                    <div class="diagnostics-options"></div>
                    <button type="button" class="button" data-apply-diagnostics>Add</button>
                </dialog>
                <details class="type-diagnostics" aria-label="Diagnostics">
                    <summary><span class="accordion-chevron" aria-hidden="true"></span><span>Diagnostics</span></summary>
                    <form id="type-diagnostics-fields" class="protocol-content">
                        <?php
                        $diag = $editingType['diagnostics'] ?? [];
                        if (isset($typeValues['type_diagnostics_present'])) {
                            $diag = array_filter($typeValues, 'is_scalar');
                            $diag['tools'] = array_filter((array) ($typeValues['diagnostic_tools'] ?? []), 'is_string');
                        }
                        require __DIR__ . '/../../protocols/shared/templates/diagnostic_fields.php';
                        ?>
                    </form>
                </details>
                <script type="application/json" id="type-protocol-retry"><?= json_encode($retrySections, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?></script>
                <?php
            endif; ?>
        </section>
        <section data-type-panel id="type-panel-2" hidden>
            <?php if ($openType) require __DIR__ . '/type_device_rule.php'; ?>
        </section>
        <section data-type-panel id="type-panel-3" hidden>
            <?php if ($openType) require __DIR__ . '/type_graph_rule.php'; ?>
        </section>
        <section data-type-panel id="type-panel-4" hidden>
            <?php if ($openType) require __DIR__ . '/type_ports.php'; ?>
        </section>
        <section data-type-panel id="type-panel-5" hidden>
            <?php if ($openType) require __DIR__ . '/type_alarm.php'; ?>
        </section>
        <div class="form-footer wizard-footer type-editor-actions">
            <button type="button" class="button previous" id="type-previous" disabled>Previous ←</button>
            <button type="button" class="button" id="type-next">Next →</button>
            <button type="submit" form="device-type-editor" class="button primary" id="type-done" hidden>Done</button>
        </div>
    </div>
<?php if ($openType && !$typeEditing): ?>
<script id="initial-device-type" type="application/json"><?= json_encode(['type_id' => $editorId === 'new' ? '' : $editorId] + $editingType, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?></script>
<?php endif; ?>
<?php endif; ?>
<div class="device-types-list" <?= !empty($openType) ? 'hidden' : '' ?>>
    <form method="get" class="type-list-search" role="search" aria-label="Device types">
        <input type="hidden" name="tab" value="device-type">
        <input type="hidden" name="sort" value="<?= $sort ?>">
        <input type="hidden" name="per_page" value="<?= $perPage ?>">
        <label class="field"><span class="field-label">Search device types</span>
            <input type="search" name="type_search" maxlength="150" value="<?= icct_nms_h($typeSearch) ?>" placeholder="Device type or segment">
        </label>
        <button type="submit" class="button">Search</button>
        <?php if ($typeSearch !== ''): ?><a class="button" href="<?= icct_nms_h($listUrl(['type_search' => ''])) ?>">Clear</a><?php endif; ?>
    </form>
    <table class="action-table device-types-table">
        <thead>
            <tr>
                <th>
                    <a
                        href="<?= icct_nms_h(
                            $listUrl(['sort' => $sort === 'asc' ? 'desc' : 'asc']),
                        ) ?>"
                        aria-label="Sort device types <?= $sort === 'asc' ? 'descending' : 'ascending' ?>">Device Type Name &amp; Segment <span aria-hidden="true"><?= $sort === 'asc' ? '↑' : '↓' ?></span>
                    </a>
                </th>
                <th>Icon</th>
                <th>Device Shape</th>
                <th>No. of Ports</th>
                <th>Device Type Image</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $id => $type): ?>
                <tr>
                    <td><?= icct_nms_h($type['name']) ?><small><?= icct_nms_h($segmentNames[$type['category_id']] ?? 'None') ?></small>
                    </td>
                    <td>
                        <img
                            class="type-icon"
                            src="<?= icct_nms_h(icct_nms_type_asset($type, 'catalogue-icon')) ?>"
                            alt="<?= icct_nms_h(icct_nms_type_icons()[$type['icon']] ?? 'Device') ?>">
                    </td>
                    <td>
                        <span class="type-shape-summary">
                            <span
                                class="device-shape-symbol shape-<?= icct_nms_type_shape($type) ?>"
                                aria-hidden="true"></span><?= icct_nms_type_shapes()[icct_nms_type_shape($type)] ?>

                        </span>
                    </td>
                    <td><?= $type['physical_ports'] === null ? 'Not set' : (int) $type['physical_ports'] ?></td>
                    <td>
                        <?php
                        $image = icct_nms_type_image_asset($type['image'] ?? '');
                        if ($image !== ''): ?>
                            <img
                                class="type-thumbnail"
                                src="<?= icct_nms_h($image) ?>"
                                alt="<?= icct_nms_h($type['name']) ?>">
                        <?php else: ?>
                            <span class="type-no-image">None</span>
                        <?php endif;
                ?>
                    </td>
                    <td>
                        <?php if ($management): ?>
                            <div class="type-actions">
                                <button
                                    type="button"
                                    class="icon-button primary"
                                    data-edit-type="<?= icct_nms_h(json_encode(['type_id' => $id] + $type, JSON_THROW_ON_ERROR)) ?>"
                                    aria-label="Edit <?= icct_nms_h($type['name']) ?>">
                                    <svg
                                        class="icct-edit-icon"
                                        viewBox="0 0 24 24"
                                        aria-hidden="true">
                                        <path d="m16 3 5 5L8 21l-5 1 1-5ZM14 5l5 5" />
                                    </svg>
                                </button>
                                <form
                                    method="post"
                                    data-delete-type
                                    data-type-name="<?= icct_nms_h($type['name']) ?>">
                                    <?php icct_nms_token(); ?>
                                    <input
                                        type="hidden"
                                        name="action"
                                        value="delete_type">
                                    <input
                                        type="hidden"
                                        name="type_id"
                                        value="<?= icct_nms_h($id) ?>">
                                    <button
                                        class="icon-button primary"
                                        aria-label="Delete <?= icct_nms_h($type['name']) ?>">
                                        <svg
                                            viewBox="0 0 24 24"
                                            aria-hidden="true">
                                            <path d="M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7" />
                                        </svg>
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (
                !$rows
            ): ?>
                <tr>
                    <td colspan="6"><?= $typeSearch === '' ? 'No device types yet. Add a device type to get started.' : 'No device types match your search.' ?></td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    <form
        method="get"
        class="inventory-pagination"
        id="device-type-pagination">
            <input type="hidden" name="type_search" value="<?= icct_nms_h($typeSearch) ?>">
            <input
                type="hidden"
                name="tab"
                value="device-type">
            <input
                type="hidden"
                name="sort"
                value="<?= $sort ?>">
            <label>Items per page: <select
                    name="per_page"
                    aria-label="Items per page">
                    <?php foreach (
                        [10, 25, 50, 100] as $size
                    ): ?>
                        <option <?= $perPage === $size ? 'selected' : '' ?>><?= $size ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <noscript><button type="submit">Apply</button></noscript>
        <span><?= $total ? ($page - 1) * $perPage + 1 . '–' . min($total, $page * $perPage) : '0' ?> of <?= $total ?> items</span>
        <div class="page-controls">
            <label><span class="sr-only">Page</span><select name="page" aria-label="Page">
                <?php for ($n = 1; $n <= $pages; $n++): ?>
                    <option value="<?= $n ?>" <?= $n === $page ? 'selected' : '' ?>><?= $n ?></option>
                <?php endfor; ?>
            </select></label>
            <span>of <?= $pages ?> pages</span>
        <a
            href="<?= icct_nms_h($pageUrl(max(1, $page - 1))) ?>"
            aria-label="Previous page"
            <?= $page === 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>

            class="pagination-control">
            <svg
                class="pagination-arrow"
                viewBox="0 0 24 24"
                aria-hidden="true"
                focusable="false">
                <path d="M15 5 7 12 15 19Z" />
            </svg>
        </a>
        <a
            href="<?= icct_nms_h($pageUrl(min($pages, $page + 1))) ?>"
            aria-label="Next page"
            <?= $page === $pages ? 'aria-disabled="true" tabindex="-1"' : '' ?>

            class="pagination-control">
            <svg
                class="pagination-arrow"
                viewBox="0 0 24 24"
                aria-hidden="true"
                focusable="false">
                <path d="M9 5 17 12 9 19Z" />
            </svg>
        </a>
        </div>
    </form>
</div>
