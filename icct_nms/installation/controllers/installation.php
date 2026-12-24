<?php

require dirname(__DIR__, 2) . '/shared/services/auth.php';
require_once dirname(__DIR__, 2) . '/shared/services/bootstrap.php';
require_once dirname(__DIR__) . '/services/checks.php';
require_once dirname(__DIR__) . '/services/package_jobs.php';
require_once dirname(__DIR__) . '/services/activation.php';

$isApi = ($_GET['view'] ?? '') === 'package-job';
try {
    if (!is_realm_allowed(26)) {
        http_response_code(403);
        exit('Cacti Installation/Upgrades permission is required.');
    }
    icct_nms_backend();
    if (($_GET['view'] ?? '') === 'activation-result') {
        header('Cache-Control: no-store');
        $activationId = $_GET['job'] ?? '';
        if (!is_string($activationId) || ($activationId !== 'submission-failed' &&
            !preg_match('/^[a-f0-9]{32}$/D', $activationId))) {
            http_response_code(400);
            exit('Invalid offline installation job.');
        }
        require dirname(__DIR__) . '/templates/activation_result.php';
        exit();
    }
    if ($isApi) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            icct_nms_post();
            $id = icct_nms_package_submit(
                $config['base_path'],
                $_POST['action'] ?? '',
                $_POST['target'] ?? '',
                $_POST['preview'] ?? '',
            );
            http_response_code(202);
            echo json_encode(['id' => $id], JSON_THROW_ON_ERROR);
        } else {
            echo json_encode(icct_nms_package_status($config['base_path']), JSON_THROW_ON_ERROR);
        }
        exit();
    }
    if (($_GET['guide'] ?? '') === 'ssh') {
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        readfile(dirname(__DIR__, 2) . '/protocols/ssh/README.md');
        exit();
    }

    $installationPage = true;
    $title = 'Installation';
    $packagesTab = ($_GET['tab'] ?? '') === 'packages';
    if ($packagesTab) {
        $manifest = icct_nms_installation_manifest();
        $packages = icct_nms_installation_package_catalog($manifest);
        $status = icct_nms_package_status($config['base_path']);
    } else {
        $checks = icct_nms_installation_checks();
        $runner = icct_nms_package_status($config['base_path']);
        $blocker = icct_nms_activation_blocker($runner, dirname(__DIR__, 2));
        $installed = (string) ($runner['runner_version'] ?? 'unknown');
        $bundled = json_decode((string) @file_get_contents(dirname(__DIR__) . '/runner-release.json'), true);
        $version = (string) ($bundled['version'] ?? 'unknown');
        $updates = !empty($runner['available']) && !empty($runner['runner_updates']);
        array_unshift($checks, [
            'feature' => 'Installation',
            'item' => 'Offline runner updates',
            'status' => $updates && $version !== 'unknown' && $installed === $version ? 'Ready' : 'Needs setup',
            'detail' => 'Installed worker ' . $installed . '. Bundled worker ' . $version . '. ' .
                ($updates ? 'Enable checks for a newer protected worker before installation.'
                    : 'Automatic updates require an active, update-capable system runner provisioned by the host administrator.'),
        ]);
        $waiting = icct_nms_activation_pending() !== '';
        array_unshift($checks, [
            'feature' => 'Installation',
            'item' => 'Automatic offline system setup',
            'status' => $waiting ? 'Pending' : ($blocker === '' ? 'Ready' : 'Needs setup'),
            'detail' => $waiting ? 'Enable will retry for up to 24 hours through the poller or an installation administrator console visit. ' . $blocker : ($blocker === ''
                ? 'The trusted offline runner is ready for an Enable request. Individual dependency and service results are measured below.'
                : 'The Cacti application can remain enabled. Automatic system setup is unavailable: ' . $blocker),
        ]);
    }
    require dirname(__DIR__, 2) . '/shared/templates/header.php';
    require dirname(__DIR__) . '/templates/installation.php';
    require dirname(__DIR__, 2) . '/shared/templates/footer.php';
} catch (Throwable $error) {
    if ($isApi) {
        http_response_code(400);
        echo json_encode(['error' => $error->getMessage()]);
        exit();
    }
    icct_nms_failure($error);
}
