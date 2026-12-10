<?php
/**
 * Users entry point: authenticate, validate the request, then render plugin templates.
 * Realm 1 is Cacti's User Administration permission; monitoring access is insufficient.
 */
require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
if (!is_realm_allowed(1)) {
    http_response_code(403);
    exit('User Administration permission is required.');
}
header('Cache-Control: no-store');
try {
    icct_nms_backend();
    require_once dirname(__DIR__, 2) . '/shared/services/forms.php';
    require_once dirname(__DIR__) . '/services/shared.php';
    foreach (['metadata', 'repository', 'mutations', 'view'] as $service) {
        require_once dirname(__DIR__) . '/services/' . $service . '.php';
    }
    $input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
    $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
    if ($id === false || $id < 0) {
        throw new InvalidArgumentException('Invalid user.');
    }
    $step = $input['step'] ?? 'list';
    if (!is_string($step) || ($step !== 'list' && !isset(icct_users_steps()[$step]))) {
        throw new InvalidArgumentException('Unknown user step.');
    }
    if (!$id && !in_array($step, ['list', 'general'], true)) {
        $step = 'general';
    }
    $errorMessage = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (
            !is_string($_POST['__csrf_magic'] ?? null) ||
            !csrf_check_tokens($_POST['__csrf_magic'])
        ) {
            http_response_code(403);
            exit('Your session token expired. Reload the page before saving.');
        }
        try {
            // Row deletion deliberately targets only that row, ignoring bulk selections.
            $submission = $_POST;
            if ($step === 'list' && isset($submission['delete_group'])) {
                $submission['selected'] = [$submission['delete_group']];
                $submission['operation'] = 'delete';
            }
            // Row menu actions ignore unrelated bulk selections.
            if ($step === 'list') {
                foreach (['enable', 'disable', 'unlock', 'copy', 'batch_copy'] as $rowAction) {
                    if (isset($submission['row_' . $rowAction])) {
                        $submission['selected'] = [$submission['row_' . $rowAction]];
                        $submission['operation'] = $rowAction;
                        break;
                    }
                }
            }
            if ($step === 'members') {
                foreach (['add', 'remove'] as $memberAction) {
                    if (isset($submission['member_' . $memberAction])) {
                        $submission['selected'] = [$submission['member_' . $memberAction]];
                        $submission['operation'] = $memberAction;
                        break;
                    }
                }
            }
            // Permission icons target one resource and retain the existing validation/CSRF path.
            if (isset(icct_users_objects()[$step])) {
                foreach (['grant', 'revoke', 'default'] as $permissionAction) {
                    if (isset($submission['permission_' . $permissionAction])) {
                        $submission['selected'] = [$submission['permission_' . $permissionAction]];
                        $submission['operation'] = $permissionAction;
                        break;
                    }
                }
            }
            // Only local Cacti destinations are accepted after a successful save.
            $returnTo = $submission['return_to'] ?? '';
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
            $id = icct_users_mutate($id, $step, $submission);
            $next = $step;
            if (isset($_POST['next'])) {
                $keys = array_keys(icct_users_steps());
                $next = $keys[min(count($keys) - 1, array_search($step, $keys, true) + 1)];
            }
            $messages = [
                'delete' => 'User deleted successfully.',
                'copy' =>
                    'User copied successfully. Set a password before using a copied local account.',
                'batch_copy' => 'User permissions and settings copied successfully.',
                'enable' => 'User enabled successfully.',
                'disable' => 'User disabled successfully.',
                'unlock' => 'User unlocked successfully.',
                'add' => 'Member added to the group successfully.',
                'remove' => 'Member removed from the group successfully.',
                'grant' => 'Access granted successfully.',
                'revoke' => 'Access revoked successfully.',
                'default' => 'Default permissions restored successfully.',
                'policy' => 'Default policy updated successfully.',
            ];
            $_SESSION['icct_users_notice'] =
                $messages[$submission['operation'] ?? ''] ?? 'User changes saved successfully.';
            if ($returnTo !== '') {
                header('Location: ' . $returnTo);
                exit();
            }
            header(
                'Location: ' .
                    $config['url_path'] .
                    'plugins/icct_nms/' .
                    icct_users_url(['id' => $id, 'step' => $next]),
            );
            exit();
        } catch (InvalidArgumentException $error) {
            $errorMessage = $error->getMessage();
        }
    }
    $view = icct_users_view($id, $step, $input);
    // Keep submitted field values after validation errors, without replacing the revision token.
    if ($errorMessage && $view['fields']) {
        foreach ($view['fields'] as &$fields) {
            foreach ($fields as $name => &$field) {
                if (($field['method'] ?? '') === 'textbox_password') {
                    $field['value'] = '';
                } elseif (is_scalar($input[$name] ?? null)) {
                    $field['value'] = $input[$name];
                } elseif ($field['method'] === 'checkbox') {
                    $field['value'] = '';
                }
            }
            unset($field);
        }
        unset($fields);
        $view['revision'] = is_string($input['revision'] ?? null) ? $input['revision'] : '';
    }
    if ($errorMessage && $step === 'realms') {
        $view['selected_realms'] = array_map(
            'intval',
            array_filter((array) ($input['realms'] ?? []), 'is_scalar'),
        );
    }
    if (
        $errorMessage &&
        $view['object'] &&
        in_array((string) ($input['policy'] ?? ''), ['1', '2'], true)
    ) {
        $view['group'][$view['object']['policy']] = (int) $input['policy'];
    }
    $notice = $_SESSION['icct_users_notice'] ?? '';
    unset($_SESSION['icct_users_notice']);
    $title = 'Users';
    require dirname(__DIR__, 2) . '/shared/templates/header.php';
    require dirname(__DIR__) . '/templates/groups.php';
    require dirname(__DIR__, 2) . '/shared/templates/footer.php';
} catch (Throwable $error) {
    icct_nms_failure($error);
}
