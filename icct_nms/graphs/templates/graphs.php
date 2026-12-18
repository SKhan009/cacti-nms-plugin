<?php /** Native graph template associations, without graph image previews. */ ?>
<section
    id="device-graphs"
    class="graphs-page"
    hidden>
    <div class="graph-add-control">
        <button
            type="button"
            class="add-graph-button"
            aria-expanded="false"
            aria-controls="graph-add-panel">+ Add Graph</button>
        <div
            id="graph-add-panel"
            hidden>
            <form
                method="post"
                class="graph-template-add">
                <?php icct_nms_token(); ?>
                <input
                    type="hidden"
                    name="action"
                    value="add_graph_template" />
                <label class="field">
                    <span
                        class="field-label"
                        data-field-help="Choose an installed Cacti graph template to associate with this device.">Add Graph Template</span>
                    <span class="select-wrap">
                        <select
                            name="graph_template_id"
                            data-searchable-template="Graph Template"
                            required
                            <?= $availableGraphTemplates ? '' : 'disabled' ?>>
                            <option value="">Select Graph Template</option>
                            <?php foreach (
                                $availableGraphTemplates as $template
                            ): ?>
                                <option value="<?= (int) $template['id'] ?>"><?= icct_nms_h($template['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </span>
                </label>
                <button
                    class="button primary"
                    type="submit"
                    <?= $availableGraphTemplates ? '' : 'disabled' ?>>Add</button>
            </form>
        </div>
    </div>
    <div class="graph-search-bar" hidden>
        <label class="field">
            <span class="sr-only">Search graphs</span>
            <input id="graph-search" type="search" placeholder="Search by graph or template name"
                aria-controls="graph-accordion-list" />
        </label>
    </div>
    <div class="graph-accordion-list" id="graph-accordion-list">
        <?php foreach ($graphAssociations as $index => $template):
            $origin = icct_nms_graph_origin((int)$template['id']);
            ?>
            <details
                class="graph-association"
                data-graph-template-id="<?= (int) $template['id'] ?>"
                <?php if (!empty($template['instance_id'])): ?>
                    data-graph-instance-id="<?= (int) $template['instance_id'] ?>"
                <?php endif; ?>>
                <summary>
                    <span class="graph-association-name">
                        <span class="graph-association-number"><?= (int) $index + 1 ?>)</span>
                        <span data-graph-name><?= icct_nms_h($template['name']) ?></span>
                    </span>
                    <span class="graph-badges">
                        <?php if (!empty($template['device_template_name'])): ?>
                            <span class="graph-badge"><?= icct_nms_h($template['device_template_name']) ?></span>
                        <?php endif; ?>
                        <span class="graph-badge"><?= icct_nms_h($origin['label']) ?><?php if ($origin['edited']): ?> (Edited)<?php endif; ?></span>
                    </span>
                    <?php if (!empty($template['instance_removable']) || (empty($template['instance_id']) && (!empty($template['draft_inherited']) || !empty($template['indexed_removable']) || (!empty($template['removable']) && empty($template['indexed_count']))))): ?>
                    <form
                        method="post"
                        data-remove-graph-template
                        data-template-name="<?= icct_nms_h($template['name']) ?>">
                        <?php icct_nms_token(); ?>
                        <input
                            type="hidden"
                            name="action"
                            value="remove_graph_template" />
                        <input
                            type="hidden"
                            name="graph_template_id"
                            value="<?= (int) $template['id'] ?>" />
                        <?php if (!empty($template['instance_id'])): ?>
                            <input type="hidden" name="graph_instance_id" value="<?= (int) $template['instance_id'] ?>" />
                        <?php elseif (!empty($template['draft_inherited'])): ?>
                            <input type="hidden" name="delete_inherited" value="1" />
                        <?php elseif (!empty($template['indexed_removable'])): ?>
                            <input type="hidden" name="delete_indexed" value="1" />
                        <?php endif; ?>
                        <button
                            class="icon-button"
                            type="submit"
                            aria-label="Remove <?= icct_nms_h($template['name']) ?> <?= !empty($template['instance_id']) ? 'graph instance' : (!empty($template['draft_inherited']) ? 'selection' : (!empty($template['indexed_removable']) ? 'graphs' : 'association')) ?>"
                            data-tooltip="<?= !empty($template['instance_id']) ? 'Remove only this graph instance. Data sources and history remain saved.' : (!empty($template['draft_inherited']) ? 'Remove this graph from the new device selection.' : (!empty($template['indexed_removable']) ? 'Remove these graph instances from this device. Data sources and history remain saved.' : 'Remove this template association. Existing graphs and data remain saved.')) ?>">
                            <svg
                                viewBox="0 0 24 24"
                                aria-hidden="true">
                                <path d="M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7" />
                            </svg>
                        </button>
                    </form>
                    <?php endif; ?>
                </summary>
                <div class="graph-association-content">
                    <?php foreach ($template['details'] ?: [$template['parameters']] as $detail): ?>
                        <?php $graphSettings = $detail['settings'];
                        $graphItems = $detail['items']; ?>
                        <h3><?= icct_nms_h(
                            $graphSettings['title_cache'] ?? '' ?: $graphSettings['title'] ?? $template['name'],
                        ) ?></h3>
                        <?php include __DIR__ . '/graph_parameters.php'; ?>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endforeach; ?>
    </div>
    <template id="graph-draft-row">
        <details class="graph-association" data-graph-template-id="" data-graph-draft>
            <summary>
                <span class="graph-association-name">
                    <span class="graph-association-number"></span>
                    <span data-graph-name></span>
                </span>
                <span class="graph-badges">
                    <span class="graph-badge" data-graph-draft-badge>Selected</span>
                </span>
                <form data-graph-draft-action>
                    <button type="button" class="icon-button" data-cancel-graph-draft
                        aria-label="Remove unsaved graph" data-tooltip="Remove this selection">
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7" />
                        </svg>
                    </button>
                </form>
            </summary>
            <div class="graph-association-content">
                <p data-graph-draft-message>This graph will be added when you create the device.</p>
            </div>
        </details>
    </template>
    <p id="graph-list-empty" class="empty-state" <?= $graphAssociations ? 'hidden' : '' ?>>
        No associated graph templates.
    </p>
    <div class="inventory-pagination graph-pagination" role="navigation" aria-label="Graph pages" hidden>
        <label>Items per page:
            <select id="graph-page-size" aria-controls="graph-accordion-list">
                <option>10</option>
                <option>25</option>
                <option>50</option>
                <option>100</option>
            </select>
        </label>
        <span id="graph-result-count" aria-live="polite"></span>
        <div class="page-controls">
            <label>
                <span class="sr-only">Graph page</span>
                <select id="graph-page-number" aria-controls="graph-accordion-list"></select>
            </label>
            <span id="graph-page-count"></span>
            <button type="button" id="graph-page-previous" aria-label="Previous graph page"
                aria-controls="graph-accordion-list" class="pagination-control">
                <svg class="pagination-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M15 5 7 12 15 19Z" />
                </svg>
            </button>
            <button type="button" id="graph-page-next" aria-label="Next graph page"
                aria-controls="graph-accordion-list" class="pagination-control">
                <svg class="pagination-arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M9 5 17 12 9 19Z" />
                </svg>
            </button>
        </div>
    </div>
</section>
