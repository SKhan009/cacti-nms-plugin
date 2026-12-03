<?php /** Saved diagnostic results never trigger a new run or change monitoring. */
require_once __DIR__ . '/../diagnostics/services/diagnostic_reading.php'; ?>
<section
    id="view-diagnostics"
    data-device-view-panel="diagnostics"
    hidden>
    <?php if (!is_realm_allowed(3)): ?>
        <h2>Diagnostic readings</h2>
        <p>Device management permission is required to read diagnostic records.</p>
    <?php else: ?>
        <h2 class="device-help-heading">Diagnostic readings <?php
        $headingHelpText = 'Your saved diagnostic runs for this device. Historical results describe the configuration at the time of the run.';
        require __DIR__ . '/../../shared/templates/heading_help.php';
        ?>
 </h2>
        <?php
        $owner = (int) ($_SESSION['sess_user_id'] ?? 0);
$canReadDiagnostics = true;
try {
    icct_backend_diag_authorize_job(['host_id' => $id, 'user_id' => $owner]);
} catch (RuntimeException $e) {
    $canReadDiagnostics = false;
}
if (!$canReadDiagnostics): ?>
            <p>Diagnostic permission is required to read saved results.</p>
        <?php else:
            $diagnosticHostId = (int) $id;
            $diagnosticAction = 'inventory/controllers/device.php';
            $baseParams = ['id' => (int) $id, 'view' => 1];
            require __DIR__ . '/diagnostic_records.php';
            ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
