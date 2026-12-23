<!-- Only measured terminal output reaches the display; credentials remain in the broker's private store. -->
<link
    rel="stylesheet"
    href="protocols/ssh/css/terminal.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/terminal.css'), 0, 12) ?>">
<section
    id="ssh-terminal"
    data-host-id="<?= (int) $id ?>"
    data-api-url="protocols/ssh/controllers/ssh_console.php">
    <div class="titlebar">
        <div class="ssh-terminal-heading">
            <h1>SSH Terminal</h1>
            <span
                class="field-info"
                tabindex="0"
                role="img"
                aria-label="SSH terminal help"
                data-tooltip="Click the terminal to type. Sessions use the saved credential and approved host key. Closing this terminal ends its authorization.">ⓘ</span>
        </div>
        <a
            class="button"
            href="inventory/controllers/device.php?id=<?= (int) $id ?>&amp;view=1">Back to device</a>
    </div>
    <div class="ssh-terminal-content">
        <div class="ssh-terminal-toolbar">
            <div class="ssh-terminal-details">
                <?php
                $caption = trim($device['description']);
                if ($caption === '' || filter_var($caption, FILTER_VALIDATE_IP)) {
                    $caption = filter_var($device['hostname'], FILTER_VALIDATE_IP) ? 'SSH Terminal' : $device['hostname'];
                }
                ?>
                <strong><?= icct_nms_h($caption) ?></strong>
                <p
                    id="ssh-terminal-status"
                    role="status"
                    aria-live="polite">Disconnected</p>
            </div>
            <?php require __DIR__ . '/browser_choice.php'; ?>
            <div class="ssh-terminal-actions">
                <button
                    type="button"
                    class="button"
                    id="ssh-test">Test saved credential</button>
                <button
                    type="button"
                    class="button primary"
                    id="ssh-connect">Connect</button>
                <button
                    type="button"
                    class="button"
                    id="ssh-disconnect"
                    disabled>Disconnect</button>
            </div>
        </div>
        <div
            id="ssh-terminal-display"
            class="ssh-terminal-display"
            tabindex="0"
            role="application"
            aria-label="SSH terminal keyboard and display"></div>
    </div>
    <form
        id="ssh-terminal-token"
        hidden>
        <?php icct_nms_token(); ?>
    </form>
</section>
<script src="protocols/ssh/assets/guacamole-1.6.0.js"></script>
<script
    src="protocols/ssh/js/terminal.js?v=<?= substr(hash_file('sha256', __DIR__ . '/../js/terminal.js'), 0, 12) ?>"
    defer></script>
