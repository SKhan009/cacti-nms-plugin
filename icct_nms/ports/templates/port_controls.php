        <div class="field port-monitor-switch">
            <span class="field-label">Port Monitoring <span
                    class="field-info"
                    tabindex="0"
                    data-tooltip="Enable the saved link-status alarms for this device."
                    aria-label="About Port Monitoring">ⓘ</span>
            </span>
            <label class="switch-label">
                <input
                    class="switch-input"
                    type="checkbox"
                    id="port-monitor-enabled"
                    <?= $portSettings['enabled'] ? 'checked' : '' ?>

                    aria-label="Port Monitoring">
                <span class="switch-track"></span>
                <span id="port-monitor-label"><?= $portSettings['enabled'] ? 'Yes' : 'No' ?></span>
            </label>
        </div>
        <div
            id="port-rows"
            class="port-config-rows"></div>

        <div id="port-empty-state" class="port-empty-state" role="status" hidden>
            <img src="protocols/snmp/mibs/assets/mib-empty.svg" width="98" height="60" alt="">
            <p id="port-empty-message">No ports discovered yet. Ports will appear here after discovery.</p>
        </div>
