<?php
require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
if (!is_realm_allowed(20)) {
    http_response_code(403);
    exit('Profile permission is required.');
}
header('Cache-Control: no-store');
try {
    icct_nms_backend();
    require_once dirname(__DIR__) . '/services/profile.php';
    require_once dirname(__DIR__, 2) . '/shared/services/forms.php';
    $url = $config['url_path'] . 'plugins/icct_nms/profile/controllers/profile.php';
    $errorMessage = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (
            !is_string($_POST['__csrf_magic'] ?? null) ||
            !csrf_check_tokens($_POST['__csrf_magic'])
        ) {
            http_response_code(403);
            exit('Your session token expired. Reload before saving.');
        }
        try {
            $operation = $_POST['operation'] ?? 'save';
            $account = icct_profile_account();
            if ($operation === 'clear_settings') {
                if (!is_view_allowed('graph_settings')) {
                    throw new InvalidArgumentException('Custom user settings are not permitted.');
                }
                icct_users_execute('DELETE FROM settings_user WHERE user_id=?', [
                    (int) $account['id'],
                ]);
                unset(
                    $_SESSION['sess_user_config_array'],
                    $_SESSION['selected_theme'],
                    $_SESSION['sess_user_language'],
                );
                $message = 'User settings reset to defaults.';
            } elseif ($operation === 'logout_everywhere') {
                // Native Cacti clears remembered login tokens through this profile action.
                icct_users_execute('DELETE FROM user_auth_cache WHERE user_id=?', [
                    (int) $account['id'],
                ]);
                $message = 'Remembered login tokens cleared.';
            } elseif ($operation === 'save') {
                $returnTo = $_POST['return_to'] ?? '';
                if (
                    !is_string($returnTo) ||
                    ($returnTo !== '' &&
                        (!str_starts_with($returnTo, $config['url_path']) ||
                            str_starts_with($returnTo, '//') ||
                            preg_match('/[\\\\\x00-\x20]/', $returnTo) ||
                            parse_url($returnTo, PHP_URL_HOST) !== null))
                ) {
                    throw new InvalidArgumentException('Invalid return destination.');
                }
                icct_profile_save($_POST);
                $message = 'Profile saved successfully.';
            } else {
                throw new InvalidArgumentException('Unknown profile action.');
            }
            $_SESSION['icct_profile_notice'] = $message;
            header('Location: ' . ($returnTo ?? '' ?: $url));
            exit();
        } catch (InvalidArgumentException $e) {
            $errorMessage = $e->getMessage();
        }
    }
    $account = icct_profile_account();
    $revision = icct_profile_revision($account);
    $values = icct_users_settings((int) $account['id']);
    $definitions = icct_profile_fields();
    if ($errorMessage) {
        $account['full_name'] = is_string($_POST['full_name'] ?? null)
            ? $_POST['full_name']
            : $account['full_name'];
        $account['email_address'] = is_string($_POST['email_address'] ?? null)
            ? $_POST['email_address']
            : $account['email_address'];
        foreach ($definitions as $fields) {
            foreach ($fields as $key => $field) {
                $values[$key] = is_scalar($_POST[$key] ?? null)
                    ? $_POST[$key]
                    : (($field['method'] ?? '') === 'checkbox'
                        ? ''
                        : $values[$key] ?? ($field['default'] ?? ''));
            };
        }
        $revision = is_string($_POST['revision'] ?? null) ? $_POST['revision'] : '';
    }
    $sections = icct_users_prepare_fields($definitions, $values);
    $notice = $_SESSION['icct_profile_notice'] ?? '';
    unset($_SESSION['icct_profile_notice']);
    $title = 'Profile';
    require dirname(__DIR__, 2) . '/shared/templates/header.php';
    require dirname(__DIR__) . '/templates/profile.php';
    require dirname(__DIR__, 2) . '/shared/templates/footer.php';
} catch (Throwable $e) {
    icct_nms_failure($e);
}
