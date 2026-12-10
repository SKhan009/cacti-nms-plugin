<?php
require_once __DIR__ . '/../../users/services/shared.php';
require_once __DIR__ . '/../../users/services/repository.php';
function icct_profile_account(): array
{
    $id = (int) ($_SESSION['sess_user_id'] ?? 0);
    if (!$id || !is_realm_allowed(20)) {
        throw new RuntimeException('Profile permission is required.');
    }
    return db_fetch_row_prepared(
        'SELECT id,username,full_name,email_address FROM user_auth WHERE id=?',
        [$id],
    );
}
function icct_profile_fields(): array
{
    if (!is_view_allowed('graph_settings')) {
        return [];
    }
    $sections = icct_users_settings_fields();
    $views = [];
    foreach (
        [
            'show_tree' => [1, 'Tree View'],
            'show_list' => [2, 'List View'],
            'show_preview' => [3, 'Preview View'],
        ]
        as $right => $choice
    ) {
        if (is_view_allowed($right)) {
            $views[$choice[0]] = $choice[1];
        }
    }
    foreach ($sections as &$fields) {
        if (isset($fields['default_view_mode'])) {
            if ($views) {
                $fields['default_view_mode']['array'] = $views;
            } else {
                unset($fields['default_view_mode']);
            }
        }
        if ((string) read_config_option('client_timezone_support') === '0') {
            unset($fields['client_timezone_support']);
        }
    }
    unset($fields);
    return $sections;
}
function icct_profile_revision(array $account): string
{
    return hash('sha256', json_encode([$account, icct_users_settings((int) $account['id'])]));
}
function icct_profile_save(array $input): void
{
    $account = icct_profile_account();
    $id = (int) $account['id'];
    $fields = icct_profile_fields();
    $name = $input['full_name'] ?? '';
    $email = $input['email_address'] ?? '';
    if (
        !is_string($name) ||
        mb_strlen($name) > 120 ||
        !is_string($email) ||
        strlen($email) > 60 ||
        ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))
    ) {
        throw new InvalidArgumentException('Enter a valid full name and email address.');
    }
    $values = [];
    foreach ($fields as $section) {
        $values += icct_users_validate_fields($section, $input);
    }
    icct_users_execute('START TRANSACTION');
    try {
        db_fetch_row_prepared('SELECT id FROM user_auth WHERE id=? FOR UPDATE', [$id]);
        if (
            !is_string($input['revision'] ?? null) ||
            !hash_equals(icct_profile_revision(icct_profile_account()), $input['revision'])
        ) {
            throw new InvalidArgumentException(
                'Your profile changed in another session. Reload before saving.',
            );
        }
        icct_users_execute('UPDATE user_auth SET full_name=?,email_address=? WHERE id=?', [
            $name,
            $email,
            $id,
        ]);
        foreach ($values as $key => $value) {
            icct_users_execute('REPLACE INTO settings_user (user_id,name,value) VALUES (?,?,?)', [
                $id,
                $key,
                $value,
            ]);
        }
        icct_users_execute('COMMIT');
    } catch (Throwable $e) {
        db_execute('ROLLBACK');
        throw $e;
    }
    unset(
        $_SESSION['sess_user_language'],
        $_SESSION['sess_user_config_array'],
        $_SESSION['selected_theme'],
    );
}
