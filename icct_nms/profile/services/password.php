<?php
/** Presentation hook only: Cacti executes its password controller before invoking us. */
function icct_nms_password_screen($mode)
{
    global $config, $user, $errorMessage;
    if ($mode !== OPER_MODE_NATIVE) {
        return $mode;
    }
    require_once __DIR__ . '/../../shared/services/bootstrap.php';
    icct_nms_backend();
    $passwordAccount = $user;
    $passwordError = html_entity_decode(strip_tags($errorMessage ?? ''), ENT_QUOTES, 'UTF-8');
    foreach (['csrf_timeout', 'csrf_ptimeout'] as $messageKey) {
        if (isset($_SESSION['sess_messages'][$messageKey])) {
            $passwordError =
                'Your security token expired or was invalid. No password was changed. Please enter your passwords again and save.';
            unset($_SESSION['sess_messages'][$messageKey]);
        }
    }
    $forced =
        ($passwordAccount['must_change_password'] ?? '') === 'on' ||
        !empty($_SESSION['sess_change_password']) ||
        get_request_var('action') === 'force';
    $requirements = [];
    $minimum = (int) read_config_option('secpass_minlen');
    if ($minimum > 0) {
        $requirements[] = "$minimum+ characters";
    }
    foreach (
        [
            'secpass_reqmixcase' => 'upper & lowercase',
            'secpass_reqnum' => 'number',
            'secpass_reqspec' => 'special character',
        ]
        as $option => $description
    ) {
        if (read_config_option($option) === 'on') {
            $requirements[] = $description;
        }
    }
    $history = (int) read_config_option('secpass_history');
    if ($history > 0) {
        $requirements[] = 'no reuse of last ' . ($history + 1) . ' passwords';
    }
    $title = 'Change Password';
    header('Cache-Control: no-store');
    require __DIR__ . '/../../shared/templates/header.php';
    require __DIR__ . '/../templates/password.php';
    require __DIR__ . '/../../shared/templates/footer.php';
    return OPER_MODE_RESKIN;
}
