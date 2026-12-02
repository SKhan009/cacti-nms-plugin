'use strict';

document.querySelectorAll('[data-ntp-settings]').forEach((settings) => {
    const method = settings.querySelector('[name="ntp_method"]');
    const addressing = settings.querySelector('[data-ntp-addressing]');
    const feedback = method.form.querySelector('[data-ntp-ssh-error]');
    const deviceAddress = document.querySelector('#device-form [name="hostname"]');
    const detected = Array.from(settings.querySelectorAll('[data-ntp-detected]'));
    const observed = new Map(detected.map(input => [input, input.value]));
    const sshPanel = document.getElementById('protocol-ssh');
    const updateSshFeedback = () => {
        if (!feedback) return;
        let message = '';
        if (method.value === 'ssh') {
            const toggle = sshPanel?.querySelector('.protocol-enable input');
            const enabled = sshPanel?.hidden !== true &&
                (toggle ? toggle.checked : feedback.dataset.sshEnabled === '1');
            if (!enabled) {
                message = 'Enable the SSH protocol for this device to use NTP over SSH.';
            } else if (feedback.dataset.sshVerified !== '1') {
                message = 'Assign an enabled SSH profile and verify the device’s host key to use NTP over SSH.';
            }
        }
        feedback.hidden = message === '';
        if (feedback.textContent !== message) feedback.textContent = message;
        method.setCustomValidity(message);
    };
    const update = () => {
        const staticSource = addressing.querySelector('input:checked').value === 'static';
        for (const group of settings.querySelectorAll('[data-ntp-methods]')) {
            const visible = group.dataset.ntpMethods.split(' ').includes(method.value) &&
                (!group.hasAttribute('data-ntp-static-source') || staticSource) &&
                (!group.hasAttribute('data-ntp-device-source') || !staticSource);
            group.hidden = !visible;
            for (const input of group.querySelectorAll('input, select')) input.disabled = !visible;
        }
        if (staticSource && method.value === 'udp') {
            const server = settings.querySelector('[name="server_address"]');
            if (server && !server.value.trim()) server.value = settings.dataset.cactiAddress || '';
        }
        for (const input of detected) {
            const address = deviceAddress ? deviceAddress.value.trim() : (settings.dataset.deviceAddress || '');
            input.value = input.dataset.ntpDetected === 'udp' ? address
                : input.dataset.ntpDetected === 'ssh' && address !== (settings.dataset.deviceAddress || '')
                    ? '' : observed.get(input);
            input.readOnly = true;
        }
        updateSshFeedback();
    };
    const syncAddressing = () => {
        const source = settings.querySelector(['local', 'ssh'].includes(method.value)
            ? '[name="expected_source"]' : '[name="server_address"]')?.value;
        method.form.elements.namedItem('ntp_source_addressing').value = source ? 'static' : 'dhcp';
        update();
    };
    method.form.addEventListener('ntp-settings-loaded', syncAddressing);
    deviceAddress?.addEventListener('input', update);
    deviceAddress?.addEventListener('change', update);
    method.addEventListener('change', update);
    addressing.addEventListener('change', update);
    if (sshPanel && feedback) {
        sshPanel.addEventListener('change', updateSshFeedback);
        new MutationObserver(updateSshFeedback).observe(sshPanel, {attributeFilter: ['hidden']});
    }
    update();
});
