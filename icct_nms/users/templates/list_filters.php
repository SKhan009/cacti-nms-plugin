<?php
/** Device Mgmt filter layout, with group-specific controls and a right-aligned search. */
?>
<form method="get" action="<?= icct_nms_h(
    icct_users_url(),
) ?>" class="inventory-filters group-list-filters" data-group-list-filters>
    <input type="hidden" name="step" value="list">
    <?php icct_nms_select(
        'User Status',
        'status',
        ['all' => 'All', 'on' => 'Enabled', 'off' => 'Disabled'],
        $table['status'],
    ); ?>
    <?php icct_nms_select(
        'Group',
        'group_filter',
        [0 => 'All'] + $view['group_choices'],
        $view['parameters']['group_filter'] ?? 0,
    ); ?>
    <?php icct_nms_select(
        'Last Login',
        'login_filter',
        [
            'all' => 'All',
            'week' => '< 1 Week Ago',
            'month' => '< 1 Month Ago',
            'older_month' => '> 1 Month Ago',
            'older_two' => '> 2 Months Ago',
            'older_four' => '> 4 Months Ago',
            'never' => 'Never',
        ],
        $view['parameters']['login_filter'] ?? 'all',
    ); ?>
    <?php icct_nms_select(
        'Realm',
        'realm_filter',
        [-1 => 'All'] + get_auth_realms(),
        $view['parameters']['realm_filter'] ?? -1,
    ); ?>
    <input type="hidden" name="rows" value="<?= (int) $table['rowChoice'] ?>">
    <?php $hasFilters =
        $table['search'] !== '' || $table['status'] !== 'all' || count($view['parameters']) > 2; ?>
    <div class="users-search-actions">
    <div class="field inventory-search group-list-search">
        <label class="sr-only" for="group-list-search">Search users</label>
        <input id="group-list-search" type="search" name="search" value="<?= icct_nms_h(
            $table['search'],
        ) ?>"
            placeholder="Search user name or full name">
        <button type="submit" class="group-search-button" aria-label="Search users">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 6 6"/></svg>
        </button>
    </div>
    <a class="button group-clear-filters <?= $hasFilters ? '' : 'is-disabled' ?>"
        href="<?= icct_nms_h(icct_users_url()) ?>" <?= $hasFilters
    ? ''
    : 'aria-disabled="true" tabindex="-1"' ?>>Clear All</a>
    </div>
</form>
