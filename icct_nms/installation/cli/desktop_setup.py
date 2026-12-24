"""Local desktop authorization. The browser cannot supply any installer argument."""
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile

PLUGIN = Path('/usr/share/cacti/plugins/icct_nms')
RUNTIME = {'protocols/snmp/mibs/storage', 'protocols/snmp/mibs/queries',
           'shared/assets/images/device-types/uploads'}
LOCAL = {'ssh.config.local.json', 'config.local.json'}
MEDIA = 'installation/bundles/media'


def check_copy(plugin, uid=0):
    def check(path):
        info = path.lstat()
        if (info.st_uid != uid or info.st_mode & 0o022 or
                not (stat.S_ISDIR(info.st_mode) or stat.S_ISREG(info.st_mode))):
            raise ValueError(f'Expected administrator-owned, protected files. Check {path}')

    def fail(error):
        raise error

    check(plugin)
    for directory, folders, files in os.walk(plugin, onerror=fail):
        for name in folders[:] + files:
            path = Path(directory) / name
            rel = path.relative_to(plugin).as_posix()
            if rel in RUNTIME and stat.S_ISDIR(path.lstat().st_mode):
                folders.remove(name)
                continue
            if rel in LOCAL:
                info = path.lstat()
                if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
                    raise ValueError(f'Unsafe local configuration at {path}')
                continue
            check(path)
            if rel == MEDIA and os.geteuid() and not os.access(path, os.R_OK | os.X_OK):
                folders.remove(name)  # The authorized process always checks all media.


def install(plugin):
    media = plugin / MEDIA
    if not (media / 'rhel-9.4-x86_64/packages/bundle.json').is_file():
        raise ValueError('Missing full RHEL 9.4 x86_64 offline media. Restore the complete release.')
    media.chmod(0o700)

    # Existing web-writable uploads, local settings and runtime .htaccess files
    # must never enter the administrator's source archive.
    def excluded(directory, names):
        return [name for name in names if (Path(directory) / name).relative_to(plugin).as_posix()
                in RUNTIME | LOCAL | {MEDIA}]

    with tempfile.TemporaryDirectory(prefix='icct-desktop-') as temp:
        source = Path(temp) / 'icct_nms'
        shutil.copytree(plugin, source, ignore=excluded)
        # Run the full offline installer once. It persists the approved origin
        # in the restricted runner for subsequent Cacti enable operations.
        return subprocess.run(['/usr/bin/python3', '-I', '-B', str(source / 'install.py'),
                               '--offline', '--media', str(media),
                               '--cacti-root', str(plugin.parents[1]),
                               '--ssh-origin', 'auto'], cwd='/').returncode


def prepare():
    if not sys.stdin.isatty():
        raise ValueError('Open Prepare ICCT NMS from the local desktop.')
    script = PLUGIN / 'installation/cli/desktop_setup.py'
    if Path(__file__).absolute() != script:
        raise ValueError(f'Copy the full trusted icct_nms folder to {PLUGIN} first.')
    for path in PLUGIN.parents:
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid or info.st_mode & 0o022:
            raise ValueError(f'Unsafe installation parent {path}')
    check_copy(PLUGIN)
    if os.geteuid():
        if not (os.environ.get('DISPLAY') or os.environ.get('WAYLAND_DISPLAY')):
            raise ValueError('Sign in to the local Linux desktop to authorize setup.')
        print('Approve offline packages, HTTPS firewall access, SSH and Cacti services on this computer.',
              flush=True)
        return subprocess.run(['/usr/bin/pkexec', '--disable-internal-agent', '/usr/bin/python3',
                               '-I', '-B', str(script)], cwd='/').returncode
    return install(PLUGIN)


if __name__ == '__main__':
    try:
        result = prepare()
    except (OSError, ValueError, EOFError) as error:
        print(f'Installation stopped. {error}', file=sys.stderr)
        result = 1
    if sys.stdin.isatty() and (os.geteuid() or 'PKEXEC_UID' not in os.environ):
        message = {0: 'Setup finished. Open the HTTPS address shown above.',
                   126: 'Authorization cancelled.', 127: 'Linux desktop authorization unavailable or denied.'}
        input(message.get(result, 'Setup failed. Review the output above.') + ' Press Enter to close.')
    sys.exit(result)
