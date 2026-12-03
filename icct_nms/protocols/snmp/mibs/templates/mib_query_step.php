<?php
$records = $generationWork['plans'][3]['records'] ?? [];
$savedRows = $generationBundle['rows'] ?? [];
$savedQueries = [];
foreach ($savedRows as $row) {
    if (!empty($row['snmp_query_id']) && isset($row['settings']['graph_name'])) {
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
if ($queryEditUrl && ($_SESSION['icct_mib_query_unlink_notice']['token'] ?? null) === $generationReadyToken) {
    $queryNotice = $_SESSION['icct_mib_query_unlink_notice'];
    unset($_SESSION['icct_mib_query_unlink_notice']);
}
?>
<section aria-labelledby="mibDataQueriesHeading">
    <header class="mib-graph-heading">
        <h2 id="mibDataQueriesHeading">Data Queries</h2>
    </header>
    <?php if ($queryNotice): ?>
        <?php if (isset($queryNotice['error'])): ?>
            <p class="notice error" role="alert"><?= icct_nms_h($queryNotice['error']) ?></p>
        <?php else: ?>
            <p class="notice success" role="status">Graph unlinked from the device template.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($queryGraphs): ?>
        <div>
            <?php foreach ($queryGraphs as $name => $sources): ?>
                <details class="mib-saved-graph">
                    <summary><?= icct_nms_h(icct_mib_graph_display_name($name)) ?></summary>
                    <dl class="mib-saved-graph-content mib-device-counts">
                        <div>
                            <dt>Collection Method</dt>
                            <dd>Get SNMP Data (Indexed)</dd>
                        </div>
                        <div>
                            <dt>Status</dt>
                            <dd><?= isset($savedQueries[$name]) ? 'Saved' : 'Created on save' ?></dd>
                        </div>
                        <div>
                            <dt>Graph Template</dt>
                            <dd><?= icct_nms_h(icct_mib_graph_display_name($name)) ?></dd>
                            <?php if ($queryEditUrl): ?>
                                <dd><a href="<?= icct_nms_h($queryEditUrl . '&stage=3&edit_graph=' . rawurlencode($name)) ?>">Edit graph template</a></dd>
                            <?php endif; ?>
                        </div>
                        <div>
                            <dt>Data Source Templates</dt>
                            <?php foreach ($sources as $source): ?>
                                <dd>
                                    <?php if ($queryEditUrl && isset($source['symbol'])): ?>
                                        <a href="<?= icct_nms_h($queryEditUrl . '&stage=2&edit_source=' . rawurlencode($source['symbol'])) ?>"
                                            aria-label="Edit data source <?= icct_nms_h($source['data_name']) ?>"><?= icct_nms_h($source['data_name']) ?></a>
                                    <?php else: ?>
                                        <?= icct_nms_h($source['data_name']) ?>
                                    <?php endif; ?>
                                </dd>
                            <?php endforeach; ?>
                        </div>
                    </dl>
                    <?php if ($canUnlink && isset($savedQueries[$name]) && in_array($name, $linkedGraphs, true)): ?>
                        <form method="post" class="mib-saved-graph-content"
                            action="protocols/snmp/mibs/controllers/mib_repository.php">
                            <?php icct_nms_token(); ?>
                            <input type="hidden" name="bundle_id" value="<?= icct_nms_h($generationBundle['id']) ?>">
                            <input type="hidden" name="ready_token" value="<?= icct_nms_h($generationReadyToken) ?>">
                            <input type="hidden" name="graph_name" value="<?= icct_nms_h($name) ?>">
                            <button type="submit" name="action" value="unlink_query_graph" class="button"
                                aria-label="Delete device association for <?= icct_nms_h(icct_mib_graph_display_name($name)) ?>"
                                data-tooltip="Unlink this graph from the device template">Delete</button>
                        </form>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </div>
    <?php elseif ($records || (isset($viewBundle) && $savedRows)): ?>
        <p class="mib-readonly-empty">No data queries are required for these graph templates.</p>
    <?php else: ?>
        <p class="mib-readonly-empty">Prepare the graph templates to see which data queries are required.</p>
    <?php endif; ?>
</section>
