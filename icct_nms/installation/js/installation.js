/* Only display progress measured by the local runner. */
(function () {
    'use strict';

    const receiverPort = document.querySelector('[data-syslog-runner]');
    if (receiverPort) {
        const note = document.querySelector('[data-syslog-runner-status]');
        const watchedPortJob = note?.dataset.syslogSaveJob;
        const portJobDeadline = Date.now() + 90000;
        let watchedJobFinished = false;
        let jobResult = '';
        let dirty = false;
        let ready = false;
        let busy = false;
        let editable = false;
        receiverPort.addEventListener('input', () => { dirty = true; jobResult = ''; });
        receiverPort.form.addEventListener('submit', (event) => {
            if (dirty && !editable) {
                event.preventDefault();
                note.hidden = false;
                note.textContent = 'Wait for the local runner before saving the receiver port.';
            }
        });
        const setReady = (available) => {
            editable = available;
            receiverPort.readOnly = !available;
            receiverPort.required = available;
            if (available) receiverPort.name = 'receiver_port';
            else receiverPort.removeAttribute('name');
        };
        const pollPort = async () => {
            try {
                const response = await fetch('installation/controllers/installation.php?view=package-job', { cache: 'no-store' });
                if (!response.ok) throw new Error();
                const state = await response.json();
                const port = state.syslog_port;
                const validPort = Number.isInteger(port) && port > 0 && port <= 65535;
                ready = Boolean(state.syslog_available && validPort);
                busy = state.job?.status === 'running';
                if (watchedPortJob && !watchedJobFinished) {
                    if (state.job?.id === watchedPortJob && !busy) {
                        watchedJobFinished = true;
                        jobResult = state.job.status === 'complete'
                            ? 'Receiver port updated to ' + port + '.'
                            : (state.job.steps?.at(-1) || 'The receiver port change failed.');
                    } else if (Date.now() >= portJobDeadline && !busy) {
                        watchedJobFinished = true;
                        jobResult = 'The receiver port change could not be confirmed.';
                    }
                }
                const waitingJob = watchedPortJob && !watchedJobFinished;
                setReady(ready && !busy && !waitingJob);
                if (ready && !dirty && !waitingJob) receiverPort.value = String(port);
                note.hidden = ready && !busy && !waitingJob && !jobResult;
                note.textContent = busy || waitingJob
                    ? 'Waiting for the local runner to finish…'
                    : (!ready ? 'Waiting for the local runner…' : jobResult);
            } catch {
                ready = false;
                setReady(false);
                note.hidden = false;
                note.textContent = 'Waiting for the local runner…';
            }
            window.setTimeout(pollPort, 5000);
        };
        pollPort();
    }

    const page = document.querySelector('[data-package-page]');
    if (!page) return;

    const endpoint = page.dataset.endpoint;
    const token = page.querySelector('[name="__csrf_magic"]');
    const dialog = page.querySelector('dialog');
    const title = dialog.querySelector('h2');
    const summary = dialog.querySelector('[data-package-summary]');
    const progress = dialog.querySelector('progress');
    const steps = dialog.querySelector('[data-package-steps]');
    const log = dialog.querySelector('.installation-runner-log');
    const review = dialog.querySelector('[data-package-review]');
    const confirm = dialog.querySelector('[data-package-confirm]');
    const close = dialog.querySelector('.message-actions [data-package-close]');
    const last = page.querySelector('[data-package-last]');
    const availability = page.querySelector('[data-package-availability]');
    const packageHelp = page.querySelector('[data-package-help]');
    const nextStep = packageHelp.querySelector('[data-package-next-step]');
    const command = packageHelp.querySelector('[data-package-command]');
    const notification = page.querySelector('[data-package-notification]');
    let notifiedJob;
    let selection;
    let watchedJob;
    let latestJob;
    let submitting = false;
    let startedAt = 0;
    let previousSteps = 0;
    let previewId = '';

    async function request(options) {
        const response = await fetch(endpoint, options);
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'The package runner request failed.');
        return data;
    }

    function updatePackages(state) {
        latestJob = state.job;
        if (last) last.hidden = !latestJob;
        const installed = { ...state.installed, ...state.external };
        const busy = submitting || Boolean(watchedJob) || state.job?.status === 'running';
        const verify = page.querySelector('[data-package-action="verify"]');
        if (availability.textContent !== state.message) availability.textContent = state.message;
        availability.dataset.state = state.available ? 'ready' : 'unavailable';
        availability.hidden = !state.message;
        packageHelp.hidden = !state.next_step;
        nextStep.textContent = state.next_step || '';
        command.hidden = !state.command;
        command.querySelector('code').textContent = state.command || '';
        if (verify) verify.disabled = false;
        page.querySelectorAll('[data-package-profile]').forEach((profile) => {
            const rows = Array.from(profile.querySelectorAll('[data-rpm]'));
            const names = rows.map((row) => row.dataset.rpm);
            const versions = state.inventory_available ? (state.versions?.[profile.dataset.packageVersionProfile] || {}) : {};
            const hasPackage = (name) => Object.prototype.hasOwnProperty.call(installed, name);
            const count = names.filter(hasPackage).length;
            profile.querySelector('[data-profile-count]').textContent =
                state.inventory_available ? count + ' / ' + names.length : 'Not checked';
            rows.forEach((row) => {
                const name = row.dataset.rpm;
                const version = versions[name];
                const external = state.inventory_available ? state.external?.[name] : null;
                row.querySelector('[data-rpm-installed]').textContent =
                    external || version?.installed.join(', ') || (state.inventory_available ? (hasPackage(name) ? 'Installed' : 'Missing') : '—');
                row.querySelector('[data-rpm-bundled]').textContent = version?.bundled.join(', ') || '—';
                row.querySelector('[data-rpm-status]').textContent =
                    external ? 'Managed outside RPM' : (version?.status || 'Not checked');
            });
            profile.querySelectorAll('[data-package-action]').forEach((button) => {
                const target = button.dataset.target;
                const selected = target.startsWith('rpm:') ? [target.slice(4)] : names;
                const install = button.dataset.packageAction === 'install';
                const missing = selected.filter((name) => !hasPackage(name));
                const removable = selected.some((name) => state.removable?.includes(name));
                let reason = '';
                if (!state.available) reason = state.message || 'Package runner unavailable.';
                else if (busy) reason = 'A package operation is in progress.';
                else if (install && !missing.length) reason = 'Already installed.';
                else if (install && missing.some((name) => !versions[name]?.bundled.length))
                    reason = 'Matching offline RPMs are unavailable.';
                else if (!install && !removable) {
                    if (!selected.some(hasPackage)) reason = 'Package is not installed.';
                    else if (selected.every((name) => state.protected?.includes(name)))
                        reason = 'Cacti or collector dependencies are protected from removal.';
                    else reason = 'Uninstall requires an eligible RPM managed by this runner.';
                }
                if (install) button.textContent = state.inventory_available && !missing.length ? 'Installed' : 'Install';
                button.hidden = false;
                button.disabled = false;
                button.dataset.reason = reason;
                button.title = reason || (install ? 'Install missing packages' : 'Review package removal');
                const note = button.closest('td').querySelector('[data-package-action-note]');
                if (note) {
                    const installButton = button.closest('td').querySelector('[data-package-action="install"]');
                    const uninstallButton = button.closest('td').querySelector('[data-package-action="uninstall"]');
                    note.textContent = [installButton, uninstallButton]
                        .filter((action) => action.dataset.reason)
                        .map((action) => action.title)
                        .filter((text, index, all) => all.indexOf(text) === index)
                        .join(' ');
                }
            });
        });
    }

    function resetDialog() {
        previousSteps = 0;
        steps.replaceChildren();
        review.replaceChildren();
        review.hidden = log.hidden = progress.hidden = true;
        log.open = false;
        confirm.hidden = true;
        confirm.removeAttribute('data-destructive');
        summary.removeAttribute('data-status');
        close.textContent = 'Close';
        previewId = '';
    }

    function reviewList(heading, entries) {
        if (!entries.length) return;
        const title = document.createElement('h3');
        title.textContent = heading;
        const list = document.createElement('ul');
        for (const entry of entries) {
            const item = document.createElement('li');
            item.textContent = entry;
            list.append(item);
        }
        review.append(title, list);
    }

    function removalReason(message) {
        const service = message.match(/^(.+)\.service is (.+)\.$/);
        if (service) {
            return service[2] === 'active'
                ? 'The ' + service[1] + ' service is running.'
                : 'The ' + service[1] + ' service could be in use (status: ' + service[2] + ').';
        }
        const program = message.match(/^\/.*\/([^/]+) is running\.$/);
        if (program) return 'The ' + program[1] + ' program is running.';
        return message.replace(
            'No eligible installed RPMs in this selection.',
            'There are no installed packages in this selection that Offline Packages can remove.',
        );
    }

    function keptPackageReason(reason) {
        switch (reason) {
            case 'Managed outside this package runner':
            case 'Installed outside RPM. Remove it through the original installer.':
                return 'Installed outside Offline Packages. Use the original installation method to manage it.';
            case 'Protected collector dependency':
                return 'Required by this monitoring server.';
            case 'Changed since this runner installed it':
                return 'The installed version changed after Offline Packages installed it.';
            default:
                return reason;
        }
    }

    function showJob(job, allowConfirm = false) {
        summary.dataset.status = job.status;
        if (job.action === 'preview-uninstall' && job.status === 'running') {
            summary.textContent = 'Checking whether these packages can be safely removed…';
            return;
        }
        if (job.removal) {
            const plan = job.removal;
            const blocked = plan.blockers.length > 0;
            const kept = Object.entries(plan.skipped);
            summary.textContent = blocked ? 'Uninstall isn’t available for this selection.' :
                'Review the packages and features affected, then confirm to uninstall.';
            summary.dataset.status = blocked ? 'failed' : 'review';
            review.hidden = false;
            review.replaceChildren();
            reviewList('Why uninstall is unavailable', plan.blockers
                .filter((reason) => !kept.length || reason !== 'No eligible installed RPMs in this selection.')
                .map(removalReason));
            reviewList(blocked ? 'Packages checked' : 'Packages to remove and features affected',
                plan.packages.map((name) => name + ' — ' + plan.impacts[name]));
            reviewList('Packages that will stay installed',
                kept.map(([name, reason]) => name + ' — ' + keptPackageReason(reason)));
            if (allowConfirm && !blocked) {
                previewId = job.id;
                confirm.hidden = false;
                confirm.textContent = 'Confirm uninstall';
                confirm.setAttribute('data-destructive', '');
                close.textContent = 'Cancel';
            }
            if (job.id === watchedJob) watchedJob = null;
            return;
        }
        progress.hidden = false;
        progress.max = job.total;
        progress.value = job.completed;
        progress.dataset.status = job.status;
        for (const message of job.steps.slice(previousSteps)) {
            const item = document.createElement('li');
            item.textContent = message;
            steps.append(item);
        }
        previousSteps = job.steps.length;
        log.hidden = !previousSteps;
        if (job.status === 'running') {
            summary.textContent = job.action === 'uninstall' ? 'Uninstalling and checking the result…' :
                job.completed + ' / ' + job.total + ' steps complete';
        } else {
            summary.textContent = job.status === 'complete'
                ? (job.action === 'syslog-port' ? 'Syslog port updated.' :
                    job.action === 'uninstall' ? 'Uninstall complete.' : 'Package operation complete.') :
                (job.steps[job.steps.length - 1] || 'Package operation stopped.');
            if (notification && notifiedJob !== job.id) {
                notification.textContent = summary.textContent;
                notification.dataset.status = job.status;
                notification.hidden = false;
                notifiedJob = job.id;
            }
            if (job.id === watchedJob) watchedJob = null;
        }
    }

    async function refresh() {
        try {
            const state = await request();
            if (watchedJob && state.job?.id === watchedJob) {
                showJob(state.job, state.job.action === 'preview-uninstall' &&
                    dialog.open && selection?.dataset.target === state.job.target);
            } else if (watchedJob && Date.now() - startedAt > 40000) {
                watchedJob = null;
                summary.textContent = 'The runner did not start this request. Check its status and try again.';
            }
            updatePackages(state);
        } catch {
            availability.dataset.state = 'unavailable';
            availability.hidden = false;
            const message = 'Could not read Offline Packages status. Reload this page or sign in again if your session expired.';
            if (availability.textContent !== message) availability.textContent = message;
            page.querySelectorAll('[data-package-action]').forEach((button) => {
                button.disabled = false;
            });
        }
        window.setTimeout(refresh, watchedJob ? 1200 : 5000);
    }

    page.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-profile-toggle]');
        if (toggle) {
            const expanded = toggle.getAttribute('aria-expanded') === 'true';
            const open = page.querySelector('[data-profile-toggle][aria-expanded="true"]');
            if (open) {
                open.setAttribute('aria-expanded', 'false');
                document.getElementById(open.getAttribute('aria-controls')).hidden = true;
            }
            if (!expanded) {
                toggle.setAttribute('aria-expanded', 'true');
                document.getElementById(toggle.getAttribute('aria-controls')).hidden = false;
            }
            return;
        }
        const button = event.target.closest('[data-package-action]');
        if (button && (submitting || watchedJob || latestJob?.status === 'running')) {
            title.textContent = 'Package operation in progress';
            if (latestJob?.status === 'running') {
                watchedJob = latestJob.id;
                showJob(latestJob);
            }
            else summary.textContent = 'Waiting for the current package request…';
            confirm.hidden = true;
            if (!dialog.open) dialog.showModal();
            return;
        }
        if (button) {
            const action = button.dataset.packageAction;
            selection = button;
            title.textContent = button.getAttribute('aria-label');
            resetDialog();
            const descriptions = {
                install: 'Install the missing packages from the verified offline bundle on this collector.',
                uninstall: 'Checking whether these packages can be safely removed…',
                verify: 'Check the local RPM and native bundles, file hashes, OS release, and CPU architecture.',
            };
            summary.textContent = descriptions[action];
            confirm.hidden = action === 'uninstall';
            confirm.textContent = button.textContent.trim();
            dialog.showModal();
            if (action === 'uninstall') submit('preview-uninstall');
        } else if (event.target.closest('[data-package-last]') && latestJob) {
            resetDialog();
            selection = null;
            title.textContent = 'Last package operation';
            if (latestJob.status === 'running') watchedJob = latestJob.id;
            showJob(latestJob);
            dialog.showModal();
        } else if (event.target.closest('[data-package-close]')) {
            dialog.close();
        }
    });

    dialog.addEventListener('close', () => {
        if (!dialog.open) selection = null;
    });

    async function submit(action) {
        if (submitting || watchedJob) return;
        submitting = true;
        confirm.hidden = true;
        if (action !== 'preview-uninstall') {
            review.hidden = true;
            close.textContent = 'Close';
            summary.textContent = 'Submitting package request…';
        }
        summary.removeAttribute('data-status');
        const body = new URLSearchParams({
            __csrf_magic: token.value,
            action,
            target: selection.dataset.target,
            preview: previewId,
        });
        try {
            const data = await request({ method: 'POST', body });
            watchedJob = data.id;
            startedAt = Date.now();
            if (action !== 'preview-uninstall') summary.textContent = 'Waiting for the local package runner…';
        } catch (error) {
            summary.textContent = error.message;
            summary.dataset.status = 'failed';
            if (notification) {
                notification.textContent = error.message;
                notification.dataset.status = 'failed';
                notification.hidden = false;
            }
        } finally {
            submitting = false;
        }
    }
    confirm.addEventListener('click', () => submit(selection.dataset.packageAction));

    refresh();
}());
