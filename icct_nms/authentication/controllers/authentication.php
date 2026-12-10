<?php
require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
if (!is_realm_allowed(15)) {
    http_response_code(403);
    exit('Settings permission is required.');
}
header('Cache-Control: no-store');
try {
    icct_nms_backend();
    require_once dirname(__DIR__) . '/services/settings.php';
    require_once dirname(__DIR__, 2) . '/user_groups/services/view.php';
    $url = $config['url_path'] . 'plugins/icct_nms/authentication/controllers/authentication.php';
    $errorMessage = '';
    $saved = icct_auth_values();
    $revision = icct_auth_revision($saved);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (
            !is_string($_POST['__csrf_magic'] ?? null) ||
            !csrf_check_tokens($_POST['__csrf_magic'])
        ) {
            http_response_code(403);
            exit('Your session token expired. Reload the page before saving.');
        }
        try {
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
            $values = icct_auth_validate($_POST);
            db_execute('START TRANSACTION');
            try {
                db_fetch_assoc('SELECT name FROM settings ORDER BY name FOR UPDATE');
                if (
                    !is_string($_POST['revision'] ?? null) ||
                    !hash_equals(icct_auth_revision(icct_auth_values()), $_POST['revision'])
                ) {
                    throw new InvalidArgumentException(
                        'Authentication settings changed in another session. Reload before saving.',
                    );
                }
                icct_auth_write($values);
                if (!db_execute('COMMIT')) {
                    throw new RuntimeException('Authentication settings could not be committed.');
                }
            } catch (Throwable $error) {
                db_execute('ROLLBACK');
                throw $error;
            }
            $warnings = icct_auth_after_save($values);
            $_SESSION['icct_auth_notice'] =
                'Authentication settings saved successfully.' .
                ($warnings ? ' ' . implode(' ', $warnings) : '');
            header('Location: ' . ($returnTo ?: $url));
            exit();
        } catch (InvalidArgumentException $error) {
            $errorMessage = $error->getMessage();
        }
    }
    $sections = icct_auth_sections();
    foreach ($sections as &$section) {
        $section['fields'] = icct_groups_prepare_fields(['fields' => $section['fields']], $saved)[
            'fields'
        ];
        foreach ($section['fields'] as $name => &$field) {
            if ($errorMessage && $field['method'] !== 'textbox_password') {
                $field['value'] = is_scalar($_POST[$name] ?? null)
                    ? $_POST[$name]
                    : ($field['method'] === 'checkbox'
                        ? ''
                        : $field['value']);
            }
            if ($field['method'] === 'textbox_password') {
                $field['value'] = '';
                $field['description'] .=
                    ' Leave both password fields blank to keep the saved password.';
            }
        }
        unset($field);
    }
    unset($section);
    if ($errorMessage) {
        $revision = is_string($_POST['revision'] ?? null) ? $_POST['revision'] : '';
    }
    $notice = $_SESSION['icct_auth_notice'] ?? '';
    unset($_SESSION['icct_auth_notice']);
    $title = 'Authentication';
    require dirname(__DIR__, 2) . '/shared/templates/header.php';
    require dirname(__DIR__) . '/templates/settings.php';
    require dirname(__DIR__, 2) . '/shared/templates/footer.php';
} catch (Throwable $error) {
    icct_nms_failure($error);
}
