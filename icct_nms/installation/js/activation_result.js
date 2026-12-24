'use strict';
(() => {
    const panel = document.querySelector('[data-icct-activation]');
    if (!panel || panel.dataset.watching) return;
    panel.dataset.watching = '1';
    const message = panel.querySelector('[data-activation-result]');
    const started = Date.now();
    let seen = false;
    let statusFailures = 0;
    const finish = (success, detail) => {
        message.textContent = (success ? 'Installation successful. ' : 'Installation failed. ') + detail;
        message.dataset.status = success ? 'complete' : 'failed';
    };
    async function poll() {
        if (!panel.isConnected) return;
        try {
            const response = await fetch(panel.dataset.endpoint, { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new Error('Unable to read the offline installation result.');
            const state = await response.json();
            statusFailures = 0;
            const job = state.job;
            if (job?.id === panel.dataset.icctActivation && job.action === 'activate') {
                seen = true;
                if (job.status === 'complete') {
                    if (state.available !== true || state.https_activation !== true || state.media_available !== true || state.media_error || job.verified_setup !== true) {
                        finish(false, 'Full HTTPS and SSH setup was not verified.');
                        return;
                    }
                    finish(true, 'All done. The runner verified offline dependencies, SSH, Guacamole and HTTPS access for this host.');
                    return;
                }
                if (job.status === 'failed') {
                    finish(false, job.steps?.at(-1) || 'The offline runner stopped.');
                    return;
                }
            }
            if ((!seen && Date.now() - started > 60000) || (seen && job?.id !== panel.dataset.icctActivation)) {
                finish(false, 'The installation result could not be confirmed. Check Offline Packages for details.');
                return;
            }
            if (Date.now() - started > 960000) {
                finish(false, 'The offline installation did not report completion in time.');
                return;
            }
        } catch (error) {
            // Apache may reload during HTTPS configuration.
            if (++statusFailures >= 15) {
                finish(false, 'Unable to confirm installation status. Check Offline Packages.');
                return;
            }
        }
        window.setTimeout(poll, 2000);
    }
    poll();
})();
