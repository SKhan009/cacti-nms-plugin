<!-- Site forms retain submitted values after validation; writes are handled by the preset controller. -->
<?php if ($management): ?>
    <form
        method="post"
        id="site-editor"
        class="site-editor"
        <?= $siteEditing ? '' : 'hidden' ?>>
        <?php icct_nms_token(); ?>
        <input
            type="hidden"
            name="action"
            value="save_site">
        <input
            type="hidden"
            name="site_id"
            value="<?= icct_nms_h($siteValues['site_id'] ?? '0') ?>">
        <div class="type-editor-heading">
            <h2 id="site-editor-title"><?= empty($siteValues['site_id']) ? 'Add' : 'Edit' ?> Site</h2>
            <div>
                <button
                    type="button"
                    id="cancel-site"
                    class="button">Cancel</button>
                <button
                    type="submit"
                    class="button primary">Save</button>
            </div>
        </div>
        <?php foreach (
            [
                'Site Information' => ['name'],
                'Address Information' => ['address1', 'address2', 'city', 'state', 'postal_code', 'country', 'timezone'],
                'Geolocation Information' => ['latitude', 'longitude', 'zoom'],
                'Additional Information' => ['notes', 'alternate_id']
            ] as $heading => $fields
        ): ?>
            <section class="site-section">
                <h3><?= $heading ?></h3>
                <div class="site-fields">
                    <?php foreach ($fields as $field):
                        [$label, $max] = icct_nms_site_fields()[$field];
                        $value = $siteValues[$field] ?? ($field === 'zoom' ? '12' : ''); ?>
                        <label class="field <?= $field === 'notes' ? 'site-notes' : '' ?>">
                            <span class="field-label"><?= $label ?><?= $field === 'name' ? ' *' : '' ?></span>
                            <?php if ($field === 'timezone'): ?>
                                <span class="select-wrap">
                                <select
                                    name="timezone"
                                    data-searchable-template="Timezone">
                                    <option value="">Select timezone</option>
                                    <?php foreach (icct_nms_site_timezones() as $zone): ?>
                                        <option
                                            <?= $value === $zone ? 'selected' : '' ?>

                                            value="<?= icct_nms_h($zone) ?>"><?= icct_nms_h($zone) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                </span>
                            <?php elseif ($field === 'notes'): ?>
                                <textarea
                                    name="notes"
                                    maxlength="<?= $max ?>"
                                    rows="3"
                                    placeholder="Enter site notes"><?= icct_nms_h($value) ?></textarea>
                            <?php else: ?>
                                <input
                                    name="<?= $field ?>"
                                    value="<?= icct_nms_h($value) ?>"
                                    <?= $field === 'name' ? 'required' : '' ?>

                                    maxlength="<?= $max ?>"
                                    placeholder="Enter <?= strtolower($label) ?>"
                                    <?php if (in_array($field, ['latitude', 'longitude', 'zoom'], true)): ?>

                                    type="number"
                                    min="<?= $field === 'latitude' ? '-90' : ($field === 'longitude' ? '-180' : '0') ?>"
                                    max="<?= $field === 'latitude' ? '90' : ($field === 'longitude' ? '180' : '23') ?>"
                                    step="<?= $field === 'zoom' ? '1' : 'any' ?>"
                                    <?php endif; ?>>
                            <?php endif; ?>
                            <?php if ($field === 'latitude' || $field === 'longitude' || $field === 'zoom'): ?>
                                <small><?= $field === 'latitude' ? '−90 to 90°' : ($field === 'longitude' ? '−180 to 180°' : '0–23') ?></small>
                            <?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </form>
<?php endif; ?>
<section
    id="site-list"
    aria-label="Sites">
    <label class="field site-search">
        <span class="field-label">Search sites</span>
        <input
            type="search"
            id="site-search"
            placeholder="Search by site name, city or country">
    </label>
    <div class="site-table-wrap">
        <table class="action-table site-table">
            <thead>
                <tr>
                    <th>Site Name</th>
                    <th>City</th>
                    <th>State</th>
                    <th>Country</th>
                    <th>Timezone</th>
                    <th>Devices</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sites as $site): ?>
                    <tr
                        data-site-row
                        data-site-search="<?= icct_nms_h(mb_strtolower(implode(' ', [$site['name'], $site['city'], $site['country']]))) ?>">
                        <td><?= icct_nms_h($site['name']) ?></td>
                        <?php foreach (['city', 'state', 'country', 'timezone', 'devices'] as $field): ?>
                            <td><?= icct_nms_h($site[$field] !== '' && $site[$field] !== null ? $site[$field] : '—') ?></td>
                        <?php endforeach; ?>
                        <td>
                            <?php if ($management): ?>
                                <button
                                    type="button"
                                    class="icon-button"
                                    data-edit-site="<?= icct_nms_h(json_encode($site, JSON_THROW_ON_ERROR)) ?>"
                                    aria-label="Edit <?= icct_nms_h($site['name']) ?>">
                                    <svg
                                        class="icct-edit-icon"
                                        viewBox="0 0 24 24"
                                        aria-hidden="true">
                                        <path d="m16 3 5 5L8 21l-5 1 1-5ZM14 5l5 5" />
                                    </svg>
                                </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p
        id="site-empty"
        class="empty-state"
        <?= $sites ? 'hidden' : '' ?>>No sites found.</p>
</section>
<!-- Collector locations are saved explicitly; GNSS configuration belongs to a selected poller. -->
<section class="lnms-site-settings">
    <h2>LNMS / Remote Poller Locations <span
            class="field-info section-help"
            tabindex="0"
            role="img"
            aria-label="Assign each Cacti poller to its physical site. Map View and Birds Eye View use these coordinates; IP addresses do not provide physical location."
            data-tooltip="Assign each Cacti poller to its physical site. Map View and Birds Eye View use these coordinates; IP addresses do not provide physical location.">ⓘ</span>
    </h2>
    <p>Leave coordinates blank to use the site location. Set a collector position to place servers separately within the same site. A configured GNSS source takes precedence.</p>
    <?php $lnmsSites = db_fetch_assoc('SELECT id,name FROM sites ORDER BY name,id');
$lnmsAssignments = icct_nms_lnms_site_assignments();
$lnmsPositions = icct_nms_lnms_location_overrides(); ?>
    <form method="post">
        <?php icct_nms_token(); ?>
        <input
            type="hidden"
            name="action"
            value="save_lnms_sites">
        <div class="site-table-wrap">
            <table class="site-table">
                <thead>
                    <tr>
                        <th>LNMS / Poller</th>
                        <th>Hostname / IP Address</th>
                        <th>Site</th>
                        <th>Latitude (optional)</th>
                        <th>Longitude (optional)</th>
                        <th>Collector</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (db_fetch_assoc('SELECT id,name,hostname FROM poller ORDER BY id') as $lnmsPoller): ?>
                        <tr>
                            <td><?= icct_nms_h($lnmsPoller['name']) ?></td>
                            <td><?= icct_nms_h($lnmsPoller['hostname']) ?></td>
                            <td>
                                <select
                                    name="poller_sites[<?= (int) $lnmsPoller['id'] ?>]"
                                    aria-label="Site for <?= icct_nms_h($lnmsPoller['name']) ?>"
                                    <?= $management ? '' : 'disabled' ?>>
                                    <option value="0">Unassigned</option>
                                    <?php foreach ($lnmsSites as $lnmsSite): ?>
                                        <option
                                            value="<?= (int) $lnmsSite['id'] ?>"
                                            <?= (int) ($lnmsAssignments[$lnmsPoller['id']] ?? 0) === (int) $lnmsSite['id'] ? 'selected' : '' ?>><?= icct_nms_h($lnmsSite['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="number" step="any" min="-90" max="90" name="poller_coordinates[<?= (int)$lnmsPoller['id'] ?>][latitude]" aria-label="Latitude for <?= icct_nms_h($lnmsPoller['name']) ?>" placeholder="Use site" value="<?= icct_nms_h($lnmsPositions[$lnmsPoller['id']][0] ?? '') ?>" <?= $management ? '' : 'disabled' ?>></td>
                            <td><input type="number" step="any" min="-180" max="180" name="poller_coordinates[<?= (int)$lnmsPoller['id'] ?>][longitude]" aria-label="Longitude for <?= icct_nms_h($lnmsPoller['name']) ?>" placeholder="Use site" value="<?= icct_nms_h($lnmsPositions[$lnmsPoller['id']][1] ?? '') ?>" <?= $management ? '' : 'disabled' ?>></td>
                            <td>
                                <?php if ($management): ?>
                                    <a
                                        class="button"
                                        href="<?= icct_nms_h($config['url_path']) ?>pollers.php?action=edit&amp;id=<?= (int) $lnmsPoller['id'] ?>">Collector Settings</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($management): ?>
            <div class="type-editor-actions">
                <button
                    class="button primary"
                    type="submit">Save LNMS Locations</button>
            </div>
        <?php endif; ?>
    </form>
</section>
