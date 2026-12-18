<?php /** Native query fields, in Cacti XML order. */ ?>
<?php if (!$options['indexes']): ?>
    <p>No cached rows. Reload the query to discover available items.</p>
<?php else: ?>
<form method="post" class="query-builder">
    <?php icct_nms_token(); ?>
    <input type="hidden" name="action" value="create_query_graphs">
    <input type="hidden" name="snmp_query_id" value="<?= $queryId ?>">
    <div class="query-grid">
        <table aria-label="<?= icct_nms_h($xml['name'] ?? 'Discovered items') ?>">
            <thead><tr>
                <?php foreach ($columns ?: ['Index'] as $label): ?>
                    <th scope="col"><?= icct_nms_h($label) ?></th>
                <?php endforeach; ?>
                <th scope="col">Graph</th>
                <th scope="col"><input type="checkbox" data-query-all aria-label="Select all rows" disabled></th>
            </tr></thead>
            <tbody>
            <?php foreach ($options['indexes'] as $item):
                $index = $item['snmp_index']; ?>
                <tr data-existing="<?= implode(',', $existing[$index] ?? []) ?>"
                    data-incomplete="<?= implode(',', $incomplete[$index] ?? []) ?>">
                    <?php if (!$columns): ?><td><?= icct_nms_h($index) ?></td><?php endif; ?>
                    <?php foreach ($columns as $key => $label): ?>
                        <td<?php if ($key === 'ifOperStatus' || $key === 'ifAdminStatus'):
                            $state = icct_backend_ports_status_integer(
                                str_replace(' ', '', $values[$index][$key] ?? ''),
                                $key === 'ifAdminStatus' ? 'admin' : 'oper'
                            ); ?>
                            class="port-state <?= icct_nms_port_field_tone($state) ?>"
                        <?php endif; ?>
                        <?php if (isset($graphStates[$index][$key])): ?>
                            data-port-graph="<?= (int)$graphStates[$index][$key] ?>"
                            data-port-index="<?= (int)$index ?>" data-port-field="<?= icct_nms_h($key) ?>"
                        <?php endif; ?>><?= icct_nms_h($values[$index][$key] ?? '—') ?></td>
                    <?php endforeach; ?>
                    <td data-query-state>—</td>
                    <td><input type="checkbox" name="query_indexes[]" disabled
                        aria-label="<?= icct_nms_h('Select index ' . $index . ' ' . $item['label']) ?>"
                        value="<?= icct_nms_h($index) ?>"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (!$options['types']): ?>
        <p>No graph types are associated with this query in Cacti.</p>
    <?php elseif ($host['disabled'] !== ''): ?>
        <p>Enable and save this device before creating graphs.</p>
    <?php else: ?>
        <div class="query-toolbar">
            <?php if (count($options['types']) === 1):
                // Cacti's native New Graphs page submits the only associated
                // query graph type without requiring a redundant selection.
                $onlyType = array_values($options['types'])[0]; ?>
                <span role="status">0 selected</span>
                <input type="hidden" name="query_graph_type_ids[]" value="<?= (int)$onlyType['id'] ?>"
                    data-graph-type-label="<?= icct_nms_h($onlyType['name']) ?>">
                <span>Graph Type: <strong><?= icct_nms_h($onlyType['name']) ?></strong></span>
            <?php else: ?>
                <span role="status">Choose a graph type to check existing graphs.</span>
                <label class="field">Graph Type
                    <span class="select-wrap">
                        <select name="query_graph_type_ids[]" required>
                            <option value="">Select Graph Type</option>
                            <?php foreach ($options['types'] as $type): ?>
                                <option value="<?= (int) $type['id'] ?>"><?= icct_nms_h($type['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
            <?php endif; ?>
            <button type="submit" class="button primary" disabled>Create</button>
        </div>
    <?php endif; ?>
</form>
<?php endif; ?>
