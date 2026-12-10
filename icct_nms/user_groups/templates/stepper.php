<?php
/** Native plugin progress navigation, matching the Add Device stepper. */
?>
<nav class="steps group-steps" aria-label="User group configuration">
    <ol>
        <?php $index = 0; ?>
        <?php foreach ($view['steps'] as $key => $label): ?>
            <?php $index++; ?>
            <li class="<?= $step === $key ? 'current' : '' ?>">
                <?php if ($id || $key === 'general'): ?>
                    <a href="<?= icct_nms_h(icct_groups_url(['id' => $id, 'step' => $key])) ?>"
                        <?= $step === $key ? 'aria-current="step"' : '' ?>>
                        <span class="step-marker" aria-hidden="true"></span>
                        <span><?= icct_nms_h($label) ?><small><?= $index ?>/<?= count(
    $view['steps'],
) ?></small></span>
                    </a>
                <?php else: ?>
                    <span class="group-step-disabled" aria-disabled="true"><span class="step-marker" aria-hidden="true"></span><span><?= icct_nms_h(
                        $label,
                    ) ?><small><?= $index ?>/<?= count($view['steps']) ?></small></span></span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</nav>
