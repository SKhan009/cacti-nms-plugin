<?php $ready = count(array_filter($items, static fn($item) => !$item['error'])); ?>
<div class="titlebar">
    <h1><?= icct_nms_h($title) ?></h1>
    <div class="title-actions">
        <a class="button" href="dashboard/topology/controllers/topology_configuration.php?tab=discovered"><?= !$submitted && $ready ? 'Cancel' : 'Back to Discovered Devices' ?></a>
        <?php if (!$submitted && $ready): ?>
            <button class="button primary" type="submit" form="discovery-preview-form"><?= $ready === 1 ? 'Add selected device' : 'Add ' . $ready . ' selected devices' ?></button>
        <?php endif; ?>
    </div>
</div>
<section class="discovery-preview" aria-labelledby="discovery-preview-title">
    <div class="discovery-preview-top">
    <div class="discovery-preview-intro">
        <h2 id="discovery-preview-title"><?= $submitted ? 'Device results' : 'Preview details' ?> <span class="discovery-preview-count"><?= count($items) ?> <?= count($items) === 1 ? 'device' : 'devices' ?></span></h2>
    </div>
        <?php if ($items): ?>
            <nav class="discovery-preview-pagination" aria-label="Device preview pages">
                <label class="preview-size-label">Items per page: <select id="previewSize"><option selected>10</option><option>25</option><option>50</option><option>100</option></select></label>
                <span id="previewRange" aria-live="polite"></span>
                <div class="discovery-preview-page-actions">
                    <label class="preview-page-label"><span class="discovery-preview-sr-only">Page</span><select id="previewPageNumber"><option>1</option></select></label>
                    <span id="previewPage"></span>
                    <button type="button" id="previewPrevious" aria-label="Previous page" title="Previous page"><svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="M10 3 5 8l5 5" fill="none" stroke="currentColor" stroke-width="1.25"/></svg></button>
                    <button type="button" id="previewNext" aria-label="Next page" title="Next page"><svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="m6 3 5 5-5 5" fill="none" stroke="currentColor" stroke-width="1.25"/></svg></button>
                </div>
            </nav>
        <?php endif; ?>
    </div>
    <?php if ($error): ?><p class="discovery-preview-error" role="alert"><?= icct_nms_h($error) ?></p><?php endif; ?>
    <?php if ($items): ?>
        <?php if ($submitted): ?><p role="status"><?= count(array_filter($items, static fn($item) => $item['saved'] > 0)) ?> of <?= count($items) ?> selections added or linked to existing devices.</p><?php endif; ?>
        <form method="post" id="discovery-preview-form">
            <?php icct_nms_token(); ?>
            <div class="discovery-preview-list">
                <?php foreach ($items as $index => $item): ?>
                    <article class="discovery-preview-item" aria-label="Device <?= $index + 1 ?>: <?= icct_nms_h($item['address']) ?>">
                        <div class="discovery-preview-summary">
                            <dl class="discovery-preview-summary-fields">
                                <div><dt>Hostname / IP Address</dt><dd><?= icct_nms_h($item['name'] === $item['address'] ? '-' : $item['name']) ?><small><?= icct_nms_h($item['address']) ?></small></dd></div>
                                <div><dt>Device type</dt><dd><?= icct_nms_h($item['type']) ?></dd></div>
                                <div><dt>Configured protocols</dt><dd><?= icct_nms_h($item['details']['Configured protocols'] ?? '-') ?></dd></div>
                                <div><dt>Discovery protocols</dt><dd><?= icct_nms_h($item['details']['Discovery protocols'] ?? '-') ?></dd></div>
                                <div><dt>Device template</dt><dd><?= icct_nms_h($item['details']['Device template'] ?? '-') ?></dd></div>
                            </dl>
                            <div class="discovery-preview-item-actions">
                                <span class="discovery-preview-status <?= $item['error'] ? 'needs-review' : '' ?>"><?= $item['error'] ? 'Needs review' : ($item['saved'] ? 'Added / linked' : 'Ready to add') ?></span>
                                <?php if ($item['saved']): ?>
                                    <a href="inventory/controllers/device.php?id=<?= (int) $item['saved'] ?>">View device</a>
                                <?php elseif (!empty($item['native'])): ?>
                                    <?php if (!$item['error']): ?>
                                        <a href="inventory/controllers/device.php?automation_device=<?= (int) $item['id'] ?>">Configure</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <a href="inventory/controllers/device.php?discovery_result=<?= (int) $item['id'] ?>" aria-label="Configure device <?= $index + 1 ?>">Configure</a>
                                <?php endif; ?>
                                <?php if ($item['details']): ?>
                                    <button type="button" class="preview-accordion-toggle" aria-label="Details for device <?= $index + 1 ?>" aria-expanded="false" aria-controls="preview-details-<?= $index + 1 ?>" title="Expand device details">
                                        <svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="m3 6 5 5 5-5" fill="none" stroke="currentColor" stroke-width="1.25"/></svg>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($item['error']): ?><p class="discovery-preview-error" role="alert"><?= icct_nms_h($item['error']) ?></p><?php endif; ?>
                        <?php if ($item['details']): ?>
                            <div class="discovery-preview-expanded" id="preview-details-<?= $index + 1 ?>" role="region" aria-label="Details for device <?= $index + 1 ?>" hidden>
                                <dl class="discovery-preview-details">
                                    <?php foreach ($item['details'] as $label => $value): ?>
                                        <div><dt><?= icct_nms_h($label) ?></dt><dd><?= icct_nms_h($value) ?></dd></div>
                                    <?php endforeach; ?>
                                </dl>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php foreach ($items as $item): ?>
                <?php if (!$submitted && !$item['error']): ?><input type="hidden" name="<?= empty($item['native']) ? 'discovery_results[]' : 'automation_devices[]' ?>" value="<?= (int) $item['id'] ?>"><?php endif; ?>
            <?php endforeach; ?>

        </form>
        <script src="inventory/js/discovery-preview.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/discovery-preview.js'), 0, 12) ?>" defer></script>
    <?php endif; ?>
</section>
