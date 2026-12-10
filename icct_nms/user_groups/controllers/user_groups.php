<?php
/**
 * User Groups entry point: authenticate, validate the request, then render plugin templates.
 * Realm 1 is Cacti's User Administration permission; monitoring access is insufficient.
 */
require dirname(__DIR__, 2) . '/../../include/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
if (!is_realm_allowed(1)) {
    http_response_code(403);
    exit('User Administration permission is required.');
}
header('Cache-Control: no-store');
try {
    icct_nms_backend();
    require_once dirname(__DIR__, 2) . '/shared/services/forms.php';
    foreach (['metadata', 'repository', 'mutations', 'view'] as $service) {
        require_once dirname(__DIR__) . '/services/' . $service . '.php';
    }
    $input = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
    $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
    if ($id === false || $id < 0) {
        throw new InvalidArgumentException('Invalid user group.');
    }
    $step = $input['step'] ?? 'list';
    if (!is_string($step) || ($step !== 'list' && !isset(icct_groups_steps()[$step]))) {
        throw new InvalidArgumentException('Unknown user group step.');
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
                foreach (['enable', 'disable', 'copy'] as $rowAction) {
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
            if (isset(icct_groups_objects()[$step])) {
                foreach (['grant', 'revoke', 'default'] as $permissionAction) {
                    if (isset($submission['permission_' . $permissionAction])) {
                        $submission['selected'] = [$submission['permission_' . $permissionAction]];
                        $submission['operation'] = $permissionAction;
                        break;
                    }
                }
            }
            $id = icct_groups_mutate($id, $step, $submission);
            $next = $step;
            if (isset($_POST['next'])) {
                $keys = array_keys(icct_groups_steps());
                $next = $keys[min(count($keys) - 1, array_search($step, $keys, true) + 1)];
            }
            $_SESSION['icct_groups_notice'] = 'User group changes saved.';
            header(
                'Location: ' .
                    $config['url_path'] .
                    'plugins/icct_nms/' .
                    icct_groups_url(['id' => $id, 'step' => $next]),
            );
            exit();
        } catch (InvalidArgumentException $error) {
            $errorMessage = $error->getMessage();
        }
    }
    $view = icct_groups_view($id, $step, $input);
    // Keep submitted field values after validation errors, without replacing the revision token.
    if ($errorMessage && $view['fields']) {
        foreach ($view['fields'] as &$fields) {
            foreach ($fields as $name => &$field) {
                if (is_scalar($input[$name] ?? null)) {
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
    $notice = $_SESSION['icct_groups_notice'] ?? '';
    unset($_SESSION['icct_groups_notice']);
    $title = 'User Groups';
    require dirname(__DIR__, 2) . '/shared/templates/header.php';
    require dirname(__DIR__) . '/templates/groups.php';
    require dirname(__DIR__, 2) . '/shared/templates/footer.php';
} catch (Throwable $error) {
    icct_nms_failure($error);
}
