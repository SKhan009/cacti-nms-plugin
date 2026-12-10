<fieldset class="group-section group-permission-section">
    <legend>ICCT NMS Section Permissions</legend>
    <p>Edit includes View. These permissions also require the applicable Cacti permissions and plugin access above. Enabled group permissions are inherited. Submenus require both their own permission and the parent section permission.</p>
    <table class="group-section-permissions">
        <thead><tr><th scope="col">Section</th><th scope="col">View</th><th scope="col">Edit</th></tr></thead>
        <tbody>
        <?php foreach ($view['realms'] as $section => $realms): ?>
            <?php if (!str_starts_with($section, 'ICCT NMS — ')) {
                continue;
            } ?>
            <?php $sectionLabel = substr($section, strlen('ICCT NMS — ')); ?>
            <tr><th scope="row"><?= icct_nms_h($sectionLabel) ?></th>
            <?php foreach (['View', 'Edit'] as $access): ?>
                <td>
                <?php $realm = array_search($access, $realms, true); ?>
                <?php if ($realm !== false): ?>
                    <label class="switch-label group-switch">
                        <input type="checkbox" class="switch-input" role="switch" name="realms[]" value="<?= (int) $realm ?>" aria-label="<?= icct_nms_h(
    $access . ' ' . $sectionLabel,
) ?>" <?= in_array((int) $realm, $view['selected_realms'], true) ? 'checked' : '' ?>>
                        <span class="switch-track" aria-hidden="true"></span><span class="group-switch-state" aria-hidden="true"></span>
                        <?php if (
                            in_array((int) $realm, $view['inherited_realms'] ?? [], true)
                        ): ?><small>Inherited</small><?php endif; ?>
                    </label>
                <?php endif; ?>
                </td>
            <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</fieldset>
