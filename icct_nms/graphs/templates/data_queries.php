<?php /** Step 5: native query associations and cache status. */
$queryAlarmTemplateIds = !empty($id) && function_exists('icct_nms_fault_rules')
    ? array_map('intval', array_column(array_filter(icct_nms_fault_rules($id),
        static fn($rule) => !empty($rule['enabled']) && ($rule['source'] ?? 'rrd') === 'rrd'), 'template_id'))
    : [];
$queryPreviewGraphIds = !empty($id) && function_exists('icct_nms_device_graphs')
    ? array_map('intval', array_column(icct_nms_device_graphs($id), 'local_graph_id')) : [];
?>
<section
    id="device-data-queries"
    class="graphs-page data-queries-page"
    hidden>
    <div class="data-query-add-control">
        <button
            type="button"
            class="add-data-query-button"
            aria-expanded="false"
            aria-controls="data-query-add-panel">+ Add Data Query</button>
        <div
            id="data-query-add-panel"
            hidden>
            <form
                method="post"
                class="data-query-add">
                <?php icct_nms_token(); ?>
                <input
                    type="hidden"
                    name="action"
                    value="add_data_query" />
                <label class="field">
                    <span
                        class="field-label"
                        data-field-help="Choose an installed Cacti data query to associate with this device.">Add Data Query</span>
                    <span class="select-wrap">
                        <select
                            name="snmp_query_id"
                            data-searchable-template="Data Query"
                            required
                            <?= $availableDataQueries ? '' : 'disabled' ?>>
                            <option value="">Select Data Query</option>
                            <?php foreach (
                                $availableDataQueries as $query
                            ): ?>
                                <option value="<?= (int) $query['id'] ?>"><?= icct_nms_h($query['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
                <label class="field">
                    <span
                        class="field-label"
                        data-field-help="Choose when Cacti should refresh the discovered indexes for this data query.">Re-Index Method</span>
                    <span class="select-wrap">
                        <select name="reindex_method">
                            <?php foreach (
                                $dataQueryMethods as $key => $label
                            ): ?>
                                <option
                                    value="<?= (int) $key ?>"
                                    <?= (int) $key === $defaultDataQueryMethod ? 'selected' : '' ?>><?= icct_nms_h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
                <button
                    class="button primary"
                    <?= $availableDataQueries ? '' : 'disabled' ?>>Add</button>
            </form>
        </div>
    </div>
    <div class="table-scroll">
        <table
            class="action-table data-query-table"
            aria-label="Associated Data Queries">
            <colgroup>
                <col style="width:34%">
                <col style="width:30%">
                <col style="width:25%">
                <col style="width:11%">
            </colgroup>
            <tbody>
                <?php
                foreach ($dataQueryAssociations as $index => $query): ?>
                    <tr>
                        <td>
                            <span class="query-number"><?= $index + 1 ?>)</span> <?= icct_nms_h($query['name']) ?>
                        </td>
                        <td>
                            <form
                                method="post"
                                class="query-method-form">
                                <?php icct_nms_token(); ?>
                                <input
                                    type="hidden"
                                    name="action"
                                    value="change_data_query" />
                                <input
                                    type="hidden"
                                    name="snmp_query_id"
                                    value="<?= (int) $query['id'] ?>" />
                                <fieldset
                                    class="query-methods"
                                    aria-label="Re-index method for <?= icct_nms_h($query['name']) ?>">
                                    <?php foreach (
                                        $dataQueryMethods as $key => $label
                                    ): ?>
                                        <label data-tooltip="<?= icct_nms_h($reindex_types_tips[$key] ?? $label) ?>">
                                            <input
                                                type="radio"
                                                data-query-method
                                                name="reindex_method"
                                                value="<?= (int) $key ?>"
                                                <?= (int) $key === (int) $query['reindex_method'] ? 'checked' : '' ?> />
                                            <span><?= icct_nms_h(
                                                [0 => 'None', 1 => 'Uptime', 2 => 'Index Count', 3 => 'Verify All'][$key] ?? $label,
                                            ) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </fieldset>
                            </form>
                        </td>
                        <td>
                            <span class="<?= (int) $query['item_count'] ? 'graph-status' : 'query-empty' ?>"><?= (int) $query['item_count'] ? 'Success' : 'No cached data' ?></span> [<?= (int) $query['item_count'] ?> Items,
                            <?= (int) $query['row_count'] ?> Rows]
                        </td>
                        <td>
                            <div class="query-actions">
                                <?php foreach (
                                    [
                                        'reload_data_query' => ['Reload Query', '↻'],
                                        'verbose_data_query' => ['Verbose Query', '↻'],
                                        'remove_data_query' => ['Remove Query', '×'],
                                    ] as $action => $button
                                ): ?>
                                    <form
                                        method="post"
                                        <?= $action === 'remove_data_query' ? 'data-remove-data-query' : '' ?>
                                        data-query-name="<?= icct_nms_h($query['name']) ?>">
                                        <?php icct_nms_token(); ?>
                                        <input
                                            type="hidden"
                                            name="action"
                                            value="<?= $action ?>" />
                                        <input
                                            type="hidden"
                                            name="snmp_query_id"
                                            value="<?= (int) $query['id'] ?>" />
                                        <button
                                            class="icon-button query-<?= $action ?>"
                                            aria-label="<?= $button[0] ?>: <?= icct_nms_h($query['name']) ?>"
                                            data-tooltip="<?= $button[0] ?>">
                                            <svg
                                                viewBox="0 0 24 24"
                                                aria-hidden="true">
                                                <?php if (
                                                    $action === 'remove_data_query'
                                                ): ?>
                                                    <path
                                                        d="M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7" />
                                                <?php else: ?>
                                                    <path
                                                        d="M20 7a8 8 0 0 0-14-2L3 8m0-5v5h5M4 17a8 8 0 0 0 14 2l3-3m0 5v-5h-5" />
                                                <?php endif; ?>
                                            </svg>
                                        </button>
                                    </form>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                    <?php if (!empty($id)):
                        $graphOptions = icct_nms_query_graph_options((int) $id, (int) $query['id']);
                        $instances = $graphOptions['indexes'];
                        $graphTypes = $graphOptions['types'];
                        $existingByType = array_count_values(array_column($graphOptions['existing'], 'snmp_query_graph_id'));
                        $previewGraphs = array_values(array_filter($graphOptions['existing'], static fn($graph) =>
                            in_array((int) $graph['graph_id'], $queryPreviewGraphIds, true)));
                    ?>
                    <tr><td colspan="4">
                        <details <?= (is_scalar($_GET['graph_query_id'] ?? null) ? (string) $_GET['graph_query_id'] : '') === (string) $query['id'] ? 'open' : '' ?>>
                            <summary>Generate graphs (<?= count($graphOptions['existing']) ?> existing)</summary>
                            <?php if (!$instances || !$graphTypes): ?>
                                <p><?= !$instances ? 'Reload the data query to discover instances.' : 'No graph types associated with this query in Cacti.' ?></p>
                            <?php else: ?>
                                <form method="post" class="query-graph-create">
                                    <?php icct_nms_token(); ?>
                                    <input type="hidden" name="action" value="generate_query_graphs">
                                    <input type="hidden" name="snmp_query_id" value="<?= (int) $query['id'] ?>">
                                    <fieldset class="field">
                                        <legend>Graph types to create</legend>
                                        <?php foreach ($graphTypes as $graphType): ?>
                                            <label>
                                                <input type="checkbox" name="query_graph_type_ids[]" value="<?= (int) $graphType['id'] ?>"
                                                    <?= in_array((int) $graphType['graph_template_id'], $queryAlarmTemplateIds, true) ? 'checked' : '' ?>>
                                                <?= icct_nms_h($graphType['name']) ?>
                                                (<?= (int) ($existingByType[$graphType['id']] ?? 0) ?> created)
                                            </label>
                                        <?php endforeach; ?>
                                    </fieldset>
                                    <fieldset class="field">
                                        <legend>Discovered instances</legend>
                                        <label><input type="checkbox" data-query-select-all <?= count($instances) <= 50 ? 'checked' : '' ?>> Select all instances</label>
                                        <div style="max-height:16rem;overflow:auto">
                                        <?php foreach ($instances as $instance): ?>
                                            <label style="display:block">
                                                <input type="checkbox" name="query_indexes[]" value="<?= icct_nms_h($instance['snmp_index']) ?>" <?= count($instances) <= 50 ? 'checked' : '' ?>>
                                                <?= icct_nms_h($instance['snmp_index']) ?><?= $instance['label'] !== '' ? ' — ' . icct_nms_h($instance['label']) : '' ?>
                                            </label>
                                        <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                    <p>Graph types with enabled saved alarms are preselected. Choose any additional types you need. Existing graph instances are skipped. Known Cisco metrics receive editable alarm presets if missing. Up to 100 graphs per request.</p>
                                    <button class="button primary">Generate selected graphs</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($previewGraphs): ?>
                                <div class="query-graph-preview">
                                    <label class="field">
                                        <span class="field-label">View generated graph</span>
                                        <select data-query-graph-preview>
                                            <option value="">Select a graph to display</option>
                                            <?php foreach ($previewGraphs as $previewGraph): ?>
                                                <option value="<?= icct_nms_h($config['url_path']) ?>graph_image.php?local_graph_id=<?= (int) $previewGraph['graph_id'] ?>&amp;rra_id=0">
                                                    <?= icct_nms_h($previewGraph['title_cache'] ?: ('Graph ' . $previewGraph['graph_id'])) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <button type="button" class="button" data-query-graph-refresh>Refresh graph</button>
                                    <img data-query-graph-image hidden alt="Cacti graph preview" style="max-width:100%;height:auto" loading="lazy">
                                    <p data-query-graph-image-error hidden>Graph not available yet. Check the Cacti data source and poller.</p>
                                </div>
                            <?php endif; ?>
                        </details>
                    </td></tr>
                    <?php endif; ?>
                <?php endforeach;
if (
    !$dataQueryAssociations
): ?>
                    <tr>
                        <td
                            colspan="4"
                            class="empty-state">No associated data queries.</td>
                    </tr>
                <?php endif;
?>
            </tbody>
        </table>
    </div>
</section>
