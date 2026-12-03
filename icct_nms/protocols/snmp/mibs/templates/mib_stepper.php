<?php /** Wizard step controls expose the current stage to both navigation and accessibility APIs. */
$stepperStage = $generationStage ?? 1;
$stepperQueries = $stepperStage === 4 && isset($_GET['queries']);
$stepperPosition = 0;
$stepperId = $generationBundle['id'] ?? $selectionBundle['id'];
$stepperToken = $generationReadyToken ?? ($selectionReadyToken ?? null);
$stepperCompleted = isset($generationCompleted)
    ? $generationCompleted
    : (isset($selectionDraft) ? icct_mib_staging_work($selectionDraft)['stage'] : 1) - 1; ?>
<nav
    class="mib-generation-stepper"
    aria-label="MIB generation steps">
    <?php foreach (
        [
            1 => 'MIB Tree / OID Selection',
            2 => 'Data Source Generation',
            3 => 'Graph Template Generation',
            'queries' => 'Data Queries',
            4 => 'Device Template Generation',
        ] as $number => $label
    ):
        ++$stepperPosition;
        $stepperActive = $number === 'queries' ? $stepperQueries : !$stepperQueries && $number === $stepperStage;
        $stepperRoute = $number === 'queries' ? '4&queries=1' : $number;
        $stepperUrl =
                'protocols/snmp/mibs/controllers/mib_repository.php?' .
                ($number === 1 ? 'select=' : 'generate=') .
                $stepperId .
                ($number === 1 ? '' : '&stage=' . $stepperRoute . '&tab=1') .
                ($stepperToken ? '&ready=' . $stepperToken : '');
        $stepperComplete =
            ($number === 1 && $stepperToken) || ($number === 'queries' ? $stepperCompleted >= 3 : ($number > 1 && $stepperCompleted >= $number - 1));
        ?>
        <div class="<?= $stepperActive ? 'active' : ($stepperComplete ? 'complete' : '') ?>">
            <a
                href="<?= icct_nms_h($stepperUrl) ?>"
                <?= $stepperActive ? 'aria-current="step"' : '' ?>>
                <span
                    class="mib-generation-step-icon"
                    aria-hidden="true"></span>
                <strong><?= $label ?></strong>
                <small><?= $stepperPosition ?>/5</small>
            </a>
        </div>
    <?php
    endforeach; ?>
</nav>
