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
    <h2 id="mibDataQueriesHeading">Data Queries</h2>
    <?php if ($queryGraphs): ?>
        <div class="mib-device-associated-list">
            <?php foreach ($queryGraphs as $name => $saved): ?>
                <div class="mib-device-query-row">
                    <span><?= icct_nms_h(icct_mib_graph_display_name($name)) ?></span>
                    <span><?= $saved ? 'Saved' : 'Created on save' ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif ($records || (isset($viewBundle) && $savedRows)): ?>
        <p>No data queries are required for these graph templates.</p>
    <?php else: ?>
        <p>Graph templates must be prepared before data queries can be determined.</p>
    <?php endif; ?>
</section>
