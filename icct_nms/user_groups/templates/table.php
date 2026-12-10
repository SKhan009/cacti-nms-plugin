<?php
/** Shared list/member/resource table. Filtering and pagination are server-side. */
?>
<?php $table = $view['table']; ?>
<?php if ($step === 'list'): ?>
    <?php require __DIR__ . '/list_filters.php'; ?>
<?php else: ?>
<form method="get" action="<?= icct_nms_h(
    icct_groups_url(),
) ?>" class="inventory-filters group-filters">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <input type="hidden" name="step" value="<?= icct_nms_h($step) ?>">
    <label class="field">
        <span class="field-label">Search</span>
        <input type="search" name="search" value="<?= icct_nms_h(
            $table['search'],
        ) ?>" placeholder="Search <?= icct_nms_h(strtolower($view['steps'][$step] ?? 'groups')) ?>">
    </label>
    <?php if ($view['filter_choices']): ?>
        <?php icct_nms_select(
            $step === 'graphs' ? 'Graph Template' : 'Template',
            'template',
            $view['filter_choices'],
            $table['template'],
        ); ?>
    <?php endif; ?>
    <input type="hidden" name="rows" value="<?= (int) $table['rowChoice'] ?>">
    <?php if ($step !== 'list'): ?>
        <input type="hidden" name="associated" value="false">
        <label class="group-checkbox">
            <input type="checkbox" name="associated" value="1" <?= $table['associated']
                ? 'checked'
                : '' ?>>
            <?= $step === 'members' ? 'Only show members' : 'Only show exceptions' ?>
        </label>
    <?php endif; ?>
    <button class="button primary" type="submit">Apply</button>
    <a class="button" href="<?= icct_nms_h(
        icct_groups_url(['id' => $id, 'step' => $step]),
    ) ?>">Clear</a>
</form>
<?php endif; ?>
<?php if ($view['object']): ?>
    <form method="post" action="<?= icct_nms_h(
        icct_groups_url(),
    ) ?>" class="group-policy" data-group-editor>
        <?php require __DIR__ . '/form_context.php'; ?>
        <?php icct_nms_select(
            $step === 'graphs' ? 'Default Graph Policy' : 'Default Policy',
            'policy',
            [1 => 'Allow', 2 => 'Deny'],
            $view['group'][$view['object']['policy']],
        ); ?>
        <button type="submit" name="operation" value="policy" class="button">Update Policy</button>
        <p class="group-policy-note"><?= icct_nms_h(
            $view['policy_note'] ?? 'Exceptions reverse the default policy.',
        ) ?></p>
    </form>
<?php endif; ?>
<form method="post" action="<?= icct_nms_h(icct_groups_url()) ?>" data-group-bulk>
    <?php require __DIR__ . '/form_context.php'; ?>
    <?php
    $actions =
        $step === 'list'
            ? ['enable' => 'Enable', 'disable' => 'Disable', 'copy' => 'Copy', 'delete' => 'Delete']
            : ($step === 'members'
                ? ['add' => 'Add to group', 'remove' => 'Remove from group']
                : [
                    'grant' => 'Grant access',
                    'revoke' => 'Revoke access',
                    'default' => 'Use default policy',
                ]);
    require __DIR__ . '/action_toolbar.php';
    ?>
    <div class="group-table-scroll">
        <table class="group-table <?= !in_array($step, ['list', 'members', 'graphs'], true)
            ? 'group-selection-table'
            : '' ?>" id="user-groups-table" data-step="<?= icct_nms_h($step) ?>">
            <thead>
                <tr>
                    <?php if (
                        !in_array($step, ['list', 'members', 'graphs'], true)
                    ): ?><th scope="col"><input type="checkbox" aria-label="Select all displayed rows" data-select-all="selected[]"></th><?php endif; ?>
                    <?php foreach ($view['columns'] as $key => $label): ?>
                        <?php $sortUrl = icct_groups_url(
                            array_replace($view['parameters'], [
                                'sort' => $key,
                                'direction' =>
                                    $table['sort'] === $key && $table['direction'] === 'asc'
                                        ? 'desc'
                                        : 'asc',
                                'page' => 1,
                            ]),
                        ); ?>
                        <th scope="col" <?= $table['sort'] === $key
                            ? 'aria-sort="' .
                                ($table['direction'] === 'asc' ? 'ascending' : 'descending') .
                                '"'
                            : '' ?>>
                            <a href="<?= icct_nms_h($sortUrl) ?>"><?= icct_nms_h($label) ?>
                                <?php if (
                                    $table['sort'] === $key
                                ): ?><span aria-hidden="true"><?= $table['direction'] === 'asc'
    ? '↑'
    : '↓' ?></span><?php endif; ?>
                            </a>
                        </th>
                    <?php endforeach; ?>
                    <?php if (
                        in_array($step, ['list', 'members', 'graphs'], true)
                    ): ?><th scope="col">Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($table['rows'] as $row): ?>
                    <tr>
                        <?php if (
                            !in_array($step, ['list', 'members', 'graphs'], true)
                        ): ?><td><input type="checkbox" name="selected[]" value="<?= (int) $row[
    'id'
] ?>" aria-label="Select <?= icct_nms_h($row['name']) ?>"></td><?php endif; ?>
                        <?php foreach ($view['columns'] as $key => $label): ?>
                            <td>
                                <?php if ($step === 'list' && $key === 'name'): ?>
                                    <a href="<?= icct_nms_h(
                                        icct_groups_url(['id' => $row['id'], 'step' => 'general']),
                                    ) ?>"><?= icct_nms_h($row['name']) ?></a>
                                <?php elseif ($step === 'members' && $key === 'associated'): ?>
                                    <?= $row['associated'] ? 'Group Member' : 'Non Member' ?>
                                <?php elseif ($step === 'members' && $key === 'enabled'): ?>
                                    <?= $row['enabled'] === 'on' ? 'Enabled' : 'Disabled' ?>
                                <?php elseif ($key === 'permission' && !empty($row['reason'])): ?>
                                    <span tabindex="0" data-tooltip="<?= icct_nms_h(
                                        $row['reason'],
                                    ) ?>"><?= icct_nms_h(icct_groups_cell($row, $key)) ?></span>
                                <?php else: ?>
                                    <?= icct_nms_h(icct_groups_cell($row, $key)) ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                        <?php if ($step === 'graphs'): ?>
                            <td><?php require __DIR__ . '/graph_actions.php'; ?></td>
                        <?php endif; ?>
                        <?php if ($step === 'members'): ?>
                            <td><?php require __DIR__ . '/member_actions.php'; ?></td>
                        <?php endif; ?>
                        <?php if ($step === 'list'): ?>
                            <td>
                                <div class="row-actions group-icon-actions">
                                    <a class="group-icon-button" href="<?= icct_nms_h(
                                        icct_groups_url(['id' => $row['id'], 'step' => 'general']),
                                    ) ?>"
                                        aria-label="Edit <?= icct_nms_h(
                                            $row['name'],
                                        ) ?>" data-tooltip="Edit group">
                                        <?php
                                        $icon = 'edit';
                                        require __DIR__ . '/action_icon.php';
                                        ?>
                                    </a>
                                    <button class="group-icon-button" type="submit" name="delete_group" value="<?= (int) $row[
                                        'id'
                                    ] ?>"
                                        aria-label="Delete <?= icct_nms_h(
                                            $row['name'],
                                        ) ?>" data-tooltip="Delete group" data-group-name="<?= icct_nms_h(
    $row['name'],
) ?>">
                                        <?php
                                        $icon = 'delete';
                                        require __DIR__ . '/action_icon.php';
                                        ?>
                                    </button>
                                    <?php require __DIR__ . '/row_menu.php'; ?>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$table['rows']): ?>
                    <tr><td colspan="<?= count($view['columns']) +
                        1 ?>">No matching records found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</form>
<?php require __DIR__ . '/pagination.php'; ?>
<?php if ($step !== 'list'): ?>
    <nav class="group-actions group-step-actions" aria-label="Configuration steps">
        <?php
        $keys = array_keys($view['steps']);
        $position = array_search($step, $keys, true);
        ?>
        <?php if ($position > 0): ?>
            <a class="button" href="<?= icct_nms_h(
                icct_groups_url(['id' => $id, 'step' => $keys[$position - 1]]),
            ) ?>">← Previous Step</a>
        <?php endif; ?>
        <?php if ($position < count($keys) - 1): ?>
            <a class="button group-next" href="<?= icct_nms_h(
                icct_groups_url(['id' => $id, 'step' => $keys[$position + 1]]),
            ) ?>">Next Step →</a>
        <?php endif; ?>
    </nav>
<?php endif; ?>
