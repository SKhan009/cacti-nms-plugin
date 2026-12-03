<link rel="stylesheet" href="inventory/diagnostics/css/general-diagnosis.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/general-diagnosis.css'), 0, 12) ?>">
<div class="general-diagnosis">
    <div class="titlebar"><h1>General Diagnosis</h1></div>
    <nav class="device-view-tabs" aria-label="General Diagnosis">
        <a class="<?= $diagnosisTab === 'diagnosis' ? 'current' : '' ?>" <?= $diagnosisTab === 'diagnosis' ? 'aria-current="page"' : '' ?> href="inventory/diagnostics/controllers/general_diagnosis.php">Diagnosis</a>
        <a class="<?= $diagnosisTab === 'records' ? 'current' : '' ?>" <?= $diagnosisTab === 'records' ? 'aria-current="page"' : '' ?> href="inventory/diagnostics/controllers/general_diagnosis.php?tab=records#view-diagnostics">Records</a>
    </nav>
    <div class="general-diagnosis-content">
    <?php if ($diagnosisTab === 'records'): ?>
        <section id="view-diagnostics" class="general-diagnosis-records">
            <h2>Diagnostic readings</h2>
            <?php
            $owner = (int) $_SESSION['sess_user_id'];
            $diagnosticHostId = 0;
            $diagnosticAction = 'inventory/diagnostics/controllers/general_diagnosis.php';
            $baseParams = ['tab' => 'records'];
            $display = static fn($value) => icct_nms_h(trim((string) $value) !== '' ? $value : '—');
            require dirname(__DIR__, 2) . '/templates/diagnostic_records.php';
            ?>
        </section>
    <?php else: ?>
    <p>Enter an IP address and select diagnostic methods to run from <?= icct_nms_h($collectorName ?: 'this collector') ?>.</p>
    <form id="general-diagnosis-form" method="post" action="inventory/diagnostics/controllers/general_diagnosis.php">
        <?php icct_nms_token(); ?>
        <input type="hidden" name="action" value="queue">
        <fieldset>
            <legend class="sr-only">Diagnostic target and methods</legend>
            <?php icct_nms_input('IP address (IPv4 or IPv6)', 'address', '', 'text',
                'required maxlength="45" autocomplete="off" spellcheck="false" placeholder="192.0.2.10 or 2001:db8::10" aria-describedby="diagnosis-address-help"'); ?>
            <p id="diagnosis-address-help" class="general-diagnosis-help">Test an address without adding a device. ARP checks the collector’s cached IPv4 neighbour entry for this address.</p>
            <label class="field diagnosis-protocol-picker">
                <span class="field-label">Add Protocol</span>
                <select id="diagnosis-add-protocol" aria-label="Add Protocol">
                    <option value="">Select a protocol…</option>
                </select>
            </label>
            <div data-diagnosis-protocols hidden>
                <?php require dirname(__DIR__, 3) . '/protocols/shared/templates/diagnostic_fields.php'; ?>
            </div>
            <div class="protocol-actions">
                <button class="button primary" type="submit">Run Diagnosis</button>
            </div>
        </fieldset>
    </form>
    <noscript><p class="feedback error">Enable JavaScript to run diagnostics and view their progress.</p></noscript>
    <p id="general-diagnosis-status" role="status" aria-live="polite"></p>
    <section id="general-diagnosis-results" aria-label="Diagnostic results" hidden>
        <h2>Results</h2>
        <div data-diagnosis-results></div>
    </section>
    <?php endif; ?>
    </div>
</div>
<script id="general-diagnosis-labels" type="application/json"><?= json_encode($labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="inventory/diagnostics/js/general-diagnosis.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/general-diagnosis.js'), 0, 12) ?>" defer></script>
