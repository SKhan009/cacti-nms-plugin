<?php
$records = $generationWork['plans'][3]['records'] ?? [];
$savedRows = $generationBundle['rows'] ?? [];
$savedQueries = [];
$savedQueryIds = [];
foreach ($savedRows as $row) {
    if (!empty($row['snmp_query_id']) && isset($row['settings']['graph_name'])) {
        $savedQueryIds[$row['settings']['graph_name']] = (int) $row['snmp_query_id'];
        $savedQueries[$row['settings']['graph_name']][] = $row['settings'] + ['data_name' => $row['name']];
    }
}
$queryGraphs = [];
if ($records) {
    foreach (icct_mib_graph_groups($records) as $group) {
        if ($group['records'][0]['resolved_method'] === 'indexed') {
            $queryGraphs[$group['name']] = $group['records'];
        }
    }
} elseif (isset($viewBundle)) {
    $queryGraphs = $savedQueries;
}
$queryEditUrl = !isset($viewBundle) && isset($generationReadyToken)
    ? 'protocols/snmp/mibs/controllers/mib_repository.php?generate=' .
        rawurlencode($generationBundle['id']) . '&review_prepared=1&ready=' . rawurlencode($generationReadyToken)
    : null;
$queryDraft = $viewReview ?? $readyDraft ?? [];
$linkedGraphs = $queryDraft['device_template']['graphs'] ?? [];
$canUnlink = $queryEditUrl && !empty($queryDraft['saved_edit']) && !empty($generationBundle['host_template_id']);
$queryNotice = null;
if ($queryEditUrl && ($_SESSION['icct_mib_query_notice']['token'] ?? null) === $generationReadyToken) {
    $queryNotice = $_SESSION['icct_mib_query_notice'];
    unset($_SESSION['icct_mib_query_notice']);
}
$linkedQueryIds = $queryDraft['device_template']['queries'] ?? [];
$nativeQueries = ($canUnlink || $linkedQueryIds) ? icct_mib_device_queries() : [];
$availableQueries = array_diff_key($nativeQueries, array_flip($linkedQueryIds));
$extraQueries = array_diff($linkedQueryIds, $savedQueryIds);
$defaultMethod = (int) read_config_option('reindex_method');
$methods = $GLOBALS['reindex_types'];
$rowNumber = 0;
$renderMethod = function () use ($methods, $defaultMethod) { ?>
    <span class="mib-query-methods" aria-label="Cacti default re-index method">
        <?php foreach ($methods as $value => $label): ?>
            <span<?= $value === $defaultMethod ? ' aria-current="true"' : '' ?>><?= icct_nms_h($label) ?></span>
        <?php endforeach; ?>
    </span>
<?php };
?>
<section aria-labelledby="mibDataQueriesHeading">
    <header class="mib-graph-heading">
        <h2 id="mibDataQueriesHeading">Data Queries</h2>
    </header>
    <?php if ($queryNotice): ?>
        <?php if (isset($queryNotice['error'])): ?>
            <p class="notice error" role="alert"><?= icct_nms_h($queryNotice['error']) ?></p>
        <?php else: ?>
            <p class="notice success" role="status"><?= icct_nms_h($queryNotice['success']) ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($canUnlink && $availableQueries): ?>
        <details class="mib-query-add data-query-add-control">
            <summary class="add-data-query-button">+ Add Data Query</summary>
            <form method="post" class="data-query-add" action="protocols/snmp/mibs/controllers/mib_repository.php">
                <?php icct_nms_token(); ?>
                <input type="hidden" name="bundle_id" value="<?= icct_nms_h($generationBundle['id']) ?>">
                <input type="hidden" name="ready_token" value="<?= icct_nms_h($generationReadyToken) ?>">
                <label class="field">
                    <span class="field-label">Data Query</span>
                    <span class="select-wrap">
                        <select name="query_id" required>
                            <option value="">Select Data Query</option>
                            <?php foreach ($availableQueries as $id => $label): ?>
                                <option value="<?= (int) $id ?>"><?= icct_nms_h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
                <button class="button primary" type="submit" name="action" value="add_device_query">Add</button>
            </form>
        </details>
    <?php endif; ?>
    <?php if ($queryGraphs || $extraQueries): ?>
        <div class="mib-query-list">
            <?php foreach ($queryGraphs as $name => $sources): ?>
                <div class="mib-query-entry">
                    <span title="<?= icct_nms_h(implode(', ', array_column($sources, 'data_name'))) ?>">
                        <?= ++$rowNumber ?>) &nbsp;<?= icct_nms_h(icct_mib_graph_display_name($name)) ?>
                    </span>
                    <?php $renderMethod(); ?>
                    <span><?= isset($savedQueries[$name]) ? (in_array($name, $linkedGraphs, true) ? 'Associated' : 'Saved') : 'Created on save' ?></span>
                    <?php if ($canUnlink && isset($savedQueries[$name]) && in_array($name, $linkedGraphs, true)): ?>
                        <form method="post" class="mib-query-unlink"
                            action="protocols/snmp/mibs/controllers/mib_repository.php">
                            <?php icct_nms_token(); ?>
                            <input type="hidden" name="bundle_id" value="<?= icct_nms_h($generationBundle['id']) ?>">
                            <input type="hidden" name="ready_token" value="<?= icct_nms_h($generationReadyToken) ?>">
                            <input type="hidden" name="graph_name" value="<?= icct_nms_h($name) ?>">
                            <button type="submit" name="action" value="unlink_query_graph" class="button mib-query-delete"
                                aria-label="Delete device association for <?= icct_nms_h(icct_mib_graph_display_name($name)) ?>"
                                data-tooltip="Unlink this graph from the device template">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php foreach ($extraQueries as $id): ?>
                <div class="mib-query-entry">
                    <span><?= ++$rowNumber ?>) &nbsp;<?= icct_nms_h($nativeQueries[$id] ?? 'Data Query ' . $id) ?></span>
                    <?php $renderMethod(); ?>
                    <span>Associated</span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif ($records || (isset($viewBundle) && $savedRows)): ?>
        <p class="mib-readonly-empty">No data queries are required for these graph templates.</p>
    <?php else: ?>
        <p class="mib-readonly-empty">Prepare the graph templates to see which data queries are required.</p>
    <?php endif; ?>
</section>
