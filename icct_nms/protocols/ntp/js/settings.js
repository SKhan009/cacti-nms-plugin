'use strict';

document.querySelectorAll('[data-ntp-settings]').forEach((settings) => {
    const method = settings.querySelector('[name="ntp_method"]');
    const feedback = method.form.querySelector('[data-ntp-ssh-error]');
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
        for (const group of settings.querySelectorAll('[data-ntp-methods]')) {
            const visible = group.dataset.ntpMethods.split(' ').includes(method.value);
            group.hidden = !visible;
            for (const input of group.querySelectorAll('input, select')) input.disabled = !visible;
        }
        if (method.value === 'udp') {
            const server = settings.querySelector('[name="server_address"]');
            if (server && !server.value.trim()) server.value = settings.dataset.cactiAddress || '';
        }
        updateSshFeedback();
    };
    method.form.addEventListener('ntp-settings-loaded', update);
    method.addEventListener('change', update);
    if (sshPanel && feedback) {
        sshPanel.addEventListener('change', updateSshFeedback);
        new MutationObserver(updateSshFeedback).observe(sshPanel, {attributeFilter: ['hidden']});
    }
    update();
});
