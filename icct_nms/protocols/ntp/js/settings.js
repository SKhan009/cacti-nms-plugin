'use strict';

// One shared direct-NTP editor for presets, device types and device forms.
document.querySelectorAll('[data-ntp-settings]').forEach((settings) => {
    const method = settings.querySelector('[name="ntp_method"]');
    const update = () => {
        method.value = 'udp';
        method.setCustomValidity('');
        const server = settings.querySelector('[name="server_address"]');
        if (server && !server.value.trim()) server.value = settings.dataset.cactiAddress || '';
    };
    method.form.addEventListener('ntp-settings-loaded', update);
    method.addEventListener('change', update);
    update();
});
