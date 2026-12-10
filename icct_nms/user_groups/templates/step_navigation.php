<?php
$stepKeys = array_keys($view['steps']);
$stepPosition = array_search($step, $stepKeys, true);
?>
<nav class="group-actions group-step-actions" aria-label="Configuration steps">
    <?php if ($id && $stepPosition > 0): ?>
        <a class="button" href="<?= icct_nms_h(
            icct_groups_url(['id' => $id, 'step' => $stepKeys[$stepPosition - 1]]),
        ) ?>">Previous ←</a>
    <?php else: ?>
        <button class="button" type="button" disabled>Previous ←</button>
    <?php endif; ?>
    <?php if ($id && $stepPosition < count($stepKeys) - 1): ?>
        <a class="button" href="<?= icct_nms_h(
            icct_groups_url(['id' => $id, 'step' => $stepKeys[$stepPosition + 1]]),
        ) ?>">Next →</a>
    <?php else: ?>
        <button class="button" type="button" disabled<?= !$id
            ? ' title="Create the group before continuing"'
            : '' ?>>Next →</button>
    <?php endif; ?>
</nav>
