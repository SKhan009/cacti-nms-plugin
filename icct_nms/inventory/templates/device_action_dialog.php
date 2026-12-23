<?php if (is_realm_allowed(3) && icct_nms_can('devices', 'edit')): ?>
<link rel="stylesheet" href="inventory/css/device-actions.css">
<dialog id="icct-device-action" aria-labelledby="device-action-heading" aria-describedby="device-action-caption">
    <form method="post" action="inventory/controllers/inventory.php">
        <?php icct_nms_token(); ?>
        <input type="hidden" name="device_id">
        <input type="hidden" name="device_identity">
        <input type="hidden" name="device_action">
        <div class="message-heading">
            <h2 id="device-action-heading"></h2>
            <button type="button" aria-label="Close" data-dismiss>×</button>
        </div>
        <p id="device-action-caption"></p>
        <fieldset>
            <legend>Graphs and data sources</legend>
            <label><input type="radio" name="delete_type" value="1" checked>Keep graphs and disable data sources</label>
            <label><input type="radio" name="delete_type" value="2">Delete associated graphs and data sources</label>
            <p>This action cannot be undone.</p>
        </fieldset>
        <div class="message-actions">
            <button type="button" class="button" data-dismiss autofocus>Cancel</button>
            <button class="button" type="submit" name="confirmed" value="yes"></button>
        </div>
    </form>
</dialog>
<script src="inventory/js/device-actions.js" defer></script>
<?php endif; ?>
