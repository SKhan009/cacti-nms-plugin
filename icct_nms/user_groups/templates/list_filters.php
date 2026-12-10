<?php
/** Device Mgmt filter layout, with group-specific controls and a right-aligned search. */
?>
<form method="get" action="<?= icct_nms_h(
    icct_groups_url(),
) ?>" class="inventory-filters group-list-filters" data-group-list-filters>
    <input type="hidden" name="step" value="list">
    <?php icct_nms_select(
        'Group Status',
        'status',
        ['all' => 'All', 'on' => 'Enabled', 'off' => 'Disabled'],
        $table['status'],
    ); ?>
    <?php icct_nms_select('Rows', 'rows', icct_groups_row_choices(), $table['rowChoice']); ?>
    <?php $hasFilters =
        $table['search'] !== '' || $table['status'] !== 'all' || $table['rowChoice'] !== -1; ?>
    <a class="button group-clear-filters <?= $hasFilters ? '' : 'is-disabled' ?>"
        href="<?= icct_nms_h(icct_groups_url()) ?>" <?= $hasFilters
    ? ''
    : 'aria-disabled="true" tabindex="-1"' ?>>Clear All</a>
    <div class="field inventory-search group-list-search">
        <label class="sr-only" for="group-list-search">Search groups</label>
        <input id="group-list-search" type="search" name="search" value="<?= icct_nms_h(
            $table['search'],
        ) ?>"
            placeholder="Search With Group Name or Description">
        <button type="submit" class="group-search-button" aria-label="Search groups">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 6 6"/></svg>
        </button>
    </div>
</form>
