<?php
/**
 * Run on a disposable/test Cacti VM: php integration.php /path/to/cacti
 * All test writes are rolled back. No existing user membership is changed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}
$cactiRoot = $argv[1] ?? '';
if (!is_file($cactiRoot . '/include/cli_check.php')) {
    fwrite(STDERR, "Provide the Cacti root directory.\n");
    exit(1);
}
chdir($cactiRoot);
require 'include/cli_check.php';
require_once __DIR__ . '/../../shared/services/bootstrap.php';
icct_nms_backend();
foreach (['metadata', 'repository', 'mutations', 'view'] as $service) {
    require_once __DIR__ . '/../services/' . $service . '.php';
}
function group_test(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS ' . $message . PHP_EOL;
}
// Core cache-reset helpers expect a session identity even during CLI tests.
$_SESSION['sess_user_id'] = 0;
$failure = null;
db_execute('START TRANSACTION');
try {
    $name = 'ICCTqa' . bin2hex(random_bytes(4));
    $values = [
        'name' => $name,
        'description' => 'Temporary rollback-only group',
        'show_tree' => 1,
        'show_list' => 1,
        'show_preview' => 1,
        'login_opts' => 1,
    ];
    $id = icct_groups_save_general(0, $values);
    group_test(
        $id > 0 && icct_groups_get($id)['enabled'] === '',
        'Create disabled group without members',
    );
    $revision = icct_groups_revision($id);
    icct_groups_save_step($id, 'general', $values + ['graph_settings' => 'on']);
    group_test($revision !== icct_groups_revision($id), 'Revision detects persisted changes');
    try {
        icct_groups_save_general(0, $values);
        throw new RuntimeException('Duplicate name unexpectedly accepted');
    } catch (InvalidArgumentException $expected) {
        group_test(true, 'Duplicate group name rejected');
    }
    try {
        icct_groups_save_general(
            0,
            array_replace($values, ['name' => str_repeat('a', icct_groups_name_limit() + 1)]),
        );
        throw new RuntimeException('Oversized name unexpectedly accepted');
    } catch (InvalidArgumentException $expected) {
        group_test(true, 'Installed schema name limit enforced');
    }
    $testUser = (int) sql_save(
        [
            'id' => 0,
            'username' => $name,
            'realm' => 0,
            'enabled' => '',
            'full_name' => 'Rollback-only test user',
        ],
        'user_auth',
    );
    group_test($testUser > 0, 'Create disabled test user');
    icct_groups_save_step($id, 'members', ['operation' => 'add', 'selected' => [$testUser]]);
    group_test(
        icct_groups_ids('user_auth_group_members', $id, 'user_id') === [$testUser],
        'Add selected member',
    );
    icct_groups_save_step($id, 'members', ['operation' => 'remove', 'selected' => [$testUser]]);
    group_test(
        icct_groups_ids('user_auth_group_members', $id, 'user_id') === [],
        'Remove selected member',
    );
    $realmCatalog = [];
    foreach (icct_groups_realms() as $realms) {
        $realmCatalog += $realms;
    }
    $realm = (int) array_key_first($realmCatalog);
    icct_groups_save_step($id, 'realms', ['realms' => [$realm]]);
    group_test(
        icct_groups_ids('user_auth_group_realm', $id, 'realm_id') === [$realm],
        'Realm permissions round trip',
    );
    // Unknown stored extension rows must survive a save of visible permissions.
    icct_groups_execute('INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (?, ?)', [
        $id,
        99999,
    ]);
    icct_groups_save_step($id, 'realms', ['realms' => []]);
    group_test(
        in_array(99999, icct_groups_ids('user_auth_group_realm', $id, 'realm_id'), true),
        'Unrendered extension realm preserved',
    );
    foreach (icct_groups_objects() as $step => $definition) {
        $item = (int) db_fetch_cell('SELECT id FROM ' . $definition['table'] . ' LIMIT 1');
        if (!$item) {
            continue;
        }
        foreach ([1, 2] as $policy) {
            icct_groups_save_step($id, $step, ['operation' => 'policy', 'policy' => $policy]);
            foreach (['grant', 'revoke', 'default'] as $operation) {
                icct_groups_save_step($id, $step, [
                    'operation' => $operation,
                    'selected' => [$item],
                ]);
                $actual = (bool) db_fetch_cell_prepared(
                    'SELECT item_id FROM user_auth_group_perms WHERE group_id = ? AND type = ? AND item_id = ?',
                    [$id, $definition['type'], $item],
                );
                $expected =
                    ($policy === 1 && $operation === 'revoke') ||
                    ($policy === 2 && $operation === 'grant');
                group_test(
                    $actual === $expected,
                    "$step policy $policy $operation uses correct exception semantics",
                );
            }
        }
    }
    $testSettings = [];
    foreach (icct_groups_settings_fields() as $fields) {
        foreach ($fields as $key => $field) {
            $value = $field['default'] ?? '';
            if ($field['method'] !== 'checkbox' || $value === 'on') {
                $testSettings[$key] = $value;
            }
        }
    }
    icct_groups_save_step($id, 'settings', $testSettings);
    group_test(
        count(icct_groups_settings($id)) >= count($testSettings),
        'All visible settings validated and persisted',
    );
    $copy = icct_groups_copy($id, $name . ' c');
    group_test(
        icct_groups_settings($copy) === icct_groups_settings($id),
        'Copy includes all saved user settings',
    );
    group_test(
        icct_groups_ids('user_auth_group_realm', $copy, 'realm_id') ===
            icct_groups_ids('user_auth_group_realm', $id, 'realm_id'),
        'Copy includes realm permissions',
    );
    group_test(
        icct_groups_ids('user_auth_group_members', $copy, 'user_id') === [],
        'Copy does not add members',
    );
    foreach (array_merge(['list'], array_keys(icct_groups_steps())) as $step) {
        $view = icct_groups_view($id, $step, [
            'sort' => 'name; DROP TABLE user_auth',
            'rows' => 10,
        ]);
        group_test($view['table']['sort'] === 'name', "$step renders with safe sort fallback");
    }
    $memberView = icct_groups_view($copy, 'members', []);
    group_test(
        $memberView['table']['associated'] && $memberView['table']['count'] === 0,
        'Members defaults to group members like Cacti',
    );
    $allUsers = icct_groups_view($copy, 'members', ['associated' => 'false']);
    group_test(
        !$allUsers['table']['associated'] && $allUsers['table']['count'] > 0,
        'Explicit false shows users available to add',
    );
    group_test(
        array_values($allUsers['columns']) === [
            'Login Name',
            'Full Name',
            'ID',
            'Membership',
            'Enabled',
            'Realm',
        ],
        'Members column order matches Cacti',
    );
    $graphView = icct_groups_view($id, 'graphs', []);
    group_test(
        array_values($graphView['columns']) === ['Graph Title', 'ID', 'Effective Policy'],
        'Graph columns match Cacti',
    );
    group_test(
        $graphView['table']['associated'] &&
            $graphView['table']['count'] ===
                (int) db_fetch_cell(
                    'SELECT COUNT(*) FROM graph_templates_graph WHERE local_graph_id > 0',
                ),
        'Graph default filter matches core graph list',
    );
    $graphGroup = icct_groups_get($id);
    $graphPolicies = $graphGroup['enabled'] === 'on' ? [$graphGroup + ['type' => 'group']] : [];
    $graphWhere = $graphPolicies
        ? get_policy_where(
            read_config_option('graph_auth_method'),
            $graphPolicies,
            ' WHERE gtg.local_graph_id > 0',
        )
        : ' WHERE 1 = 0';
    $expectedGraphs = (int) db_fetch_cell(
        'SELECT COUNT(DISTINCT gl.id) FROM graph_templates_graph gtg INNER JOIN graph_local gl ON gl.id = gtg.local_graph_id LEFT JOIN host h ON h.id = gl.host_id ' .
            $graphWhere,
    );
    group_test(
        icct_groups_view($id, 'graphs', ['associated' => 'false'])['table']['count'] ===
            $expectedGraphs,
        'Unchecked graph filter matches core effective policy',
    );
    $graphPage = icct_groups_view($id, 'graphs', ['rows' => 10, 'page' => 2]);
    group_test(
        count($graphPage['table']['rows']) <= 10 &&
            $graphPage['table']['page'] === min(2, $graphPage['table']['pages']),
        'Graph pagination respects page size and bounds',
    );
    try {
        icct_groups_selection(['1 OR 1=1']);
        throw new RuntimeException('Invalid ID unexpectedly accepted');
    } catch (InvalidArgumentException $expected) {
        group_test(true, 'Malformed identifiers rejected');
    }
    icct_groups_bulk(['selected' => [$copy], 'operation' => 'delete']);
    group_test(
        !db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE id = ?', [$copy]),
        'Delete removes the selected group',
    );
    group_test(!icct_groups_settings($copy), 'Delete removes group settings');
} catch (Throwable $error) {
    $failure = $error;
} finally {
    db_execute('ROLLBACK');
}
if ($failure) {
    fwrite(STDERR, $failure->getMessage() . PHP_EOL);
    exit(1);
}
echo "PASS all test writes rolled back\n";
