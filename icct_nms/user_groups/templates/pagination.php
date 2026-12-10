<?php
/** GET pagination preserves filters and sorting without submitting permission changes. */
$first = $table['count'] ? ($table['page'] - 1) * $table['limit'] + 1 : 0;
$last = min($table['count'], $table['page'] * $table['limit']);
?>
<form method="get" action="<?= icct_nms_h(
    icct_groups_url(),
) ?>" class="inventory-pagination group-table-pagination" data-group-pagination>
    <?php foreach ($view['parameters'] as $key => $parameter): ?>
        <?php if (!in_array($key, ['rows', 'page'], true)): ?>
            <input type="hidden" name="<?= icct_nms_h($key) ?>" value="<?= icct_nms_h(
    $parameter,
) ?>">
        <?php endif; ?>
    <?php endforeach; ?>
    <label>Items per page:
        <select name="rows" aria-label="Items per page">
            <?php foreach (icct_groups_row_choices() as $size => $caption): ?>
                <option value="<?= (int) $size ?>" <?= (int) $size === $table['rowChoice']
    ? 'selected'
    : '' ?>><?= icct_nms_h($caption) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <span><?= $first ?>–<?= $last ?> of <?= $table['count'] ?> items</span>
    <div class="page-controls">
        <label><span class="sr-only">Page</span><select name="page" aria-label="Page">
            <?php for ($number = 1; $number <= $table['pages']; $number++): ?>
                <option value="<?= $number ?>" <?= $number === $table['page']
    ? 'selected'
    : '' ?>><?= $number ?></option>
            <?php endfor; ?>
        </select></label>
        <span>of <?= $table['pages'] ?> pages</span>
        <?php foreach ([-1 => 'Previous page', 1 => 'Next page'] as $offset => $caption): ?>
            <?php $target = $table['page'] + $offset; ?>
            <?php if ($target < 1 || $target > $table['pages']): ?>
                <button class="pagination-control" type="button" disabled aria-label="<?= $caption ?>"><?= $offset <
0
    ? '‹'
    : '›' ?></button>
            <?php else: ?>
                <a class="pagination-control" aria-label="<?= $caption ?>" href="<?= icct_nms_h(
    icct_groups_url(
        array_replace($view['parameters'], ['page' => $target, 'rows' => $table['rowChoice']]),
    ),
) ?>"><?= $offset < 0 ? '‹' : '›' ?></a>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <noscript><button type="submit" class="button">Apply page</button></noscript>
</form>
