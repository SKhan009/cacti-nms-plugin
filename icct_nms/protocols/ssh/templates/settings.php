<!-- SSH settings expose the local bridge status and the configured connection parameters. -->
<link rel="stylesheet" href="protocols/ssh/css/settings.css?v=<?= substr(hash_file('sha256', __DIR__ . '/../css/settings.css'), 0, 12) ?>">
<details
    class="protocol-item"
    id="protocol-ssh"
    data-saved="<?= $ssh ? '1' : '0' ?>"
    <?= $ssh || in_array('ssh', $protocolDraft, true) ? '' : 'hidden' ?>

    <?= $failedProtocol === 'ssh' ? 'open' : '' ?>>
    <summary>
        <span
            class="accordion-chevron"
            aria-hidden="true"></span>
        <span>SSH <?php $protocolPresetHelp('ssh', 'SSH'); ?></span>
        <button
            type="button"
            class="delete-protocol"
            aria-label="Remove protocol">
            <svg
                viewBox="0 0 24 24"
                aria-hidden="true">
                <path d="M5 6h14M9 6V3h6v3M7 6l1 15h8l1-15M10 10v7M14 10v7" />
            </svg>
        </button>
    </summary>
    <div class="protocol-content">
        <?php
        $sshBlocked = false;
        $sshSecure = null;
        if (!$presetMode) {
            try {
                $sshSecure = icct_backend_ssh_config()['origin'];
                icct_nms_ssh_browser_origin($sshSecure, $_SERVER, icct_nms_ssh_http_test(), time());
            } catch (Throwable $error) {
                $sshBlocked = true;
            }
        }
        if ($sshBlocked): ?>
            <p role="alert">
                <?php if ($sshSecure): ?>
                    <a href="<?= icct_nms_h($sshSecure . ($GLOBALS['config']['url_path'] ?? '/')) ?>">Open Cacti securely (<?= icct_nms_h($sshSecure) ?>)</a> before entering SSH credentials.
                    Save other changes before switching addresses.
                <?php else: ?>
                    SSH setup is incomplete. Check Installation and the offline activation job before entering credentials.
                <?php endif; ?>
            </p>
        <?php else: ?>
        <form
            method="post"
            enctype="multipart/form-data">
            <?php icct_nms_token(); ?>
            <input
                type="hidden"
                name="action"
                value="<?= $presetMode ? 'save_protocol_defaults' : 'ssh' ?>" />
            <?php if (
                $presetMode
            ): ?>
                <input
                    type="hidden"
                    name="preset_protocol"
                    value="<?= 'ssh' ?>" />
            <?php endif; ?>
            <div class="protocol-grid cols-4">
                <?php icct_nms_input('Port Number', 'port', $ssh['port'] ?? '', 'number', 'required min="1" max="65535"');
    icct_nms_input(
        'Timeout (Sec)',
        'connect_timeout',
        $ssh['connect_timeout'] ?? '',
        'number',
        'required min="1" max="120"',
    );
                ?>
                <?php
                require_once __DIR__ . '/../session_timeout.php';
                $sessionTimeout = !$presetMode && !empty($ssh['id'])
                    ? icct_nms_ssh_saved_timeout((int) $ssh['id'])
                    : ($ssh['session_timeout'] ?? ICCT_SSH_SESSION_DEFAULT);
                icct_nms_select('Session Timeout', 'session_timeout', icct_nms_ssh_session_choices(),
                    $sessionTimeout, 'required title="Disconnect the SSH terminal after this much inactivity"');
                ?>
                <div class="ssh-common-settings">
                    <?php icct_nms_input('Retries', 'retries', $ssh['retries'] ?? '', 'number', 'required min="0" max="2"'); ?>
                </div>
            </div>
            <div class="protocol-grid cols-4 ssh-auth-row">
                <?php
    icct_nms_select(
        'Authentication Method',
        'auth_method',
        [
            'password' => 'Username & Password',
            'key' => 'Private Key',
        ],
        $ssh['auth_method'] ?? 'password',
    );
    icct_nms_input('Username', 'username', $ssh['username'] ?? '', 'text', 'required');
    icct_nms_input(
        'Password',
        'secret',
        '',
        $presetMode ? 'text' : 'password',
        $presetMode
            ? 'disabled placeholder="Set on each device"'
            : 'data-ssh-password autocomplete="new-password" spellcheck="false" autocapitalize="none" placeholder="Leave blank to keep current password"',
    ); ?>
                <div class="ssh-private-key">
                    <?php icct_nms_input(
                        'Key Passphrase',
                        'passphrase',
                        '',
                        'password',
                        'autocomplete="new-password"',
                    ); ?>
                </div>
                <?php if (!$presetMode && !empty($wizard)) require __DIR__.'/browser_choice.php'; ?>
            </div>
            <label class="check-row">
                <input
                    name="monitoring"
                    type="checkbox"
                    <?= !empty($ssh['monitoring']) ? 'checked' : '' ?> /> Enable SSH monitoring
            </label>
            <div class="ssh-key-upload">
                <h3>Upload files</h3>
                <p>Maximum file size is 64 KB. Supported formats are .ppk, PEM and OpenSSH.</p>
                <label class="upload-zone">
                    <span>Upload</span>
                    <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <path d="M12 5v14M5 12h14" />
                    </svg>
                    <input
                        name="key_file"
                        type="file"
                        accept=".ppk,.pem,.key"
                        aria-label="Upload private key" />
                </label>
                <span class="selected-file" aria-live="polite"></span>
            </div>
            <div class="protocol-actions">
                <button class="button primary">Save</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</details>
