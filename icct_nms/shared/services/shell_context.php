<?php
/**
 * Prepare the shared header's data outside its template.
 * Chat supplies its authenticated user and paired node through its own services.
 */
function icct_nms_shell_context(bool $chatPage, array $node = []): array
{
    global $config;
    require_once __DIR__ . '/server_status.php';
    $context = ['server_status' => icct_nms_server_status($config['base_path'])];
    if ($chatPage) {
        $context['collector'] = $node['name'];
    } else {
        $context['user'] = db_fetch_row_prepared(
            'SELECT username,full_name FROM user_auth WHERE id=?',
            [icct_backend_current_user_id()],
        );
        $context['collector'] = db_fetch_cell_prepared('SELECT name FROM poller WHERE id=?', [
            (int) $config['poller_id'],
        ]);
    }
    return $context;
}
