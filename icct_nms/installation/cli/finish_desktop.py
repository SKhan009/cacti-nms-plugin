"""Complete the desktop deployment through the same fixed activation as Cacti."""
import json
import os
from pathlib import Path
import pwd
import secrets
import subprocess
import sys
import time

STATE = Path('/var/lib/icct-nms-package-runner')
ROOT = Path('/usr/share/cacti')


def validate_status(status):
    if (status.get('root') != str(ROOT) or not status.get('media_available')
            or status.get('media_error') or status.get('https_activation') is not True
            or not status.get('auto_activation_supported')):
        raise ValueError(status.get('media_error') or 'Full offline runner provisioning failed.')


def result(status, request_id):
    job = status.get('job') or {}
    if job.get('id') != request_id or job.get('action') != 'activate':
        return False
    if job.get('status') == 'failed':
        raise ValueError((job.get('steps') or ['Activation failed.'])[-1])
    if job.get('status') != 'complete':
        return False
    validate_status(status)
    return True


def finish():
    if os.geteuid():
        raise ValueError('Run the trusted desktop installer.')
    config = json.loads((STATE / 'config.json').read_text())
    status = STATE / 'public/status.json'
    validate_status(json.loads(status.read_text()))
    account = pwd.getpwuid(config['uid'])
    if account.pw_uid == 0 or config['root'] != str(ROOT):
        raise ValueError('Invalid Cacti service account or root.')
    user = ['/usr/sbin/runuser', '-u', account.pw_name, '--']
    def as_user(*args):
        return subprocess.run(user + list(args), cwd=ROOT, check=True, timeout=120,
                              stdout=subprocess.PIPE, text=True).stdout

    subprocess.run(['/usr/bin/systemctl', 'is-active', '--quiet',
                    'icct-nms-package-runner.timer'], check=True)
    # CLI calls don't submit browser jobs. Explicitly enable an existing installation too.
    for action in ('--install', '--enable'):
        as_user('/usr/bin/php', str(ROOT / 'cli/plugin_manage.php'), '--plugin=icct_nms', action)
    request_id = secrets.token_hex(16)
    # Create the request as the configured web account. Never follow or overwrite
    # a queued request, and never accept a previous activation as this one's result.
    as_user('/usr/bin/python3', '-I', '-c', """
import json, os, pathlib, sys
directory = pathlib.Path('/var/lib/icct-nms-package-runner/requests')
path = directory / (sys.argv[1] + '.tmp')
with path.open('x') as stream:
    json.dump(dict(id=sys.argv[1], action='activate', target='all'), stream)
try:
    os.link(path, directory / 'activation.json')
finally:
    path.unlink()
""", request_id)
    deadline = time.monotonic() + 960
    while not result(json.loads(status.read_text()), request_id):
        if time.monotonic() >= deadline:
            raise ValueError('No confirmed result within 16 minutes. Check Offline Packages.')
        time.sleep(2)
    checks = json.loads(as_user('/usr/bin/php', str(ROOT / 'plugins/icct_nms/installation/cli/check.php')))
    failures = [row['item'] + ' - ' + row['detail'] for row in checks
                if row['feature'] in ('Core', 'SSH', 'Permissions') and row['status'] != 'Ready']
    if not any(row['feature'] == 'SSH' and row['item'] == 'Configuration' for row in checks):
        failures.append('Missing SSH broker check.')
    if failures:
        raise ValueError('\n'.join(failures))
    print('Verified offline activation for ' + config['ssh']['origin'], flush=True)


if __name__ == '__main__':
    try:
        finish()
    except (OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
        sys.exit('Offline repair stopped. ' + str(error))
