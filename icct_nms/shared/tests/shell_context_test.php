<?php
// Standalone regression: the Chat shell must not require the Inventory backend.
require_once dirname(__DIR__) . '/services/shell_context.php';
$config = ['base_path' => sys_get_temp_dir(), 'poller_id' => 1];
$_SESSION = ['sess_user_id' => 7];
function db_fetch_row_prepared($sql, $params) {
    if ($params !== [7]) throw new RuntimeException('Unexpected session user');
    return ['realm' => 0, 'password_change' => 'on', 'username' => 'test', 'full_name' => 'Test'];
}
function db_fetch_cell_prepared($sql, $params) { return 'Main Poller'; }
$chat = icct_nms_shell_context(true, ['name' => 'Chat node']);
$inventory = icct_nms_shell_context(false);
if ($chat['collector'] !== 'Chat node' || !$chat['can_change_password'] ||
    $inventory['collector'] !== 'Main Poller' || $inventory['user']['username'] !== 'test') {
    throw new RuntimeException('Shell context regression');
}
echo "Shell context passed\n";
