<?php
$records = $generationWork['plans'][3]['records'] ?? [];
$savedRows = $generationBundle['rows'] ?? [];
$savedQueries = [];
foreach ($savedRows as $row) {
    if (!empty($row['snmp_query_id']) && isset($row['settings']['graph_name'])) {
        $savedQueries[$row['settings']['graph_name']] = true;
    }
}
$queryGraphs = [];
if ($records) {
    foreach (icct_mib_graph_groups($records) as $group) {
        if ($group['records'][0]['resolved_method'] === 'indexed') {
            $queryGraphs[$group['name']] = isset($savedQueries[$group['name']]);
        }
    }
} elseif (isset($viewBundle)) {
    $queryGraphs = $savedQueries;
}
?>
<section aria-labelledby="mibDataQueriesHeading">
    <header class="mib-graph-heading">
        <h2 id="mibDataQueriesHeading">Data Queries</h2>
    </header>
    <?php if ($queryGraphs): ?>
        <div>
            <?php foreach ($queryGraphs as $name => $saved): ?>
                <details class="mib-saved-graph">
                    <summary><?= icct_nms_h(icct_mib_graph_display_name($name)) ?></summary>
                    <dl class="mib-saved-graph-content mib-device-counts">
                        <div>
                            <dt>Collection Method</dt>
                            <dd>Get SNMP Data (Indexed)</dd>
                        </div>
                        <div>
                            <dt>Status</dt>
                            <dd><?= $saved ? 'Saved' : 'Created on save' ?></dd>
                        </div>
                    </dl>
                </details>
            <?php endforeach; ?>
        </div>
    <?php elseif ($records || (isset($viewBundle) && $savedRows)): ?>
        <p class="mib-readonly-empty">No data queries are required for these graph templates.</p>
    <?php else: ?>
        <p class="mib-readonly-empty">Prepare the graph templates to see which data queries are required.</p>
    <?php endif; ?>
</section>
