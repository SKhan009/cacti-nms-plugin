"""Local desktop bootstrap for a trusted administrator copy on a RHEL collector."""
import os
from pathlib import Path
import stat
import subprocess
import sys

PLUGIN = Path('/usr/share/cacti/plugins/icct_nms')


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
        for name in folders + files:
            check(Path(directory) / name)
        # A retry can encounter private media after an interrupted first run.
        # The authorized process always checks every file before using it.
        if (os.geteuid() and Path(directory) == plugin / 'installation/bundles'
                and 'media' in folders and not os.access(Path(directory) / 'media', os.R_OK | os.X_OK)):
            folders.remove('media')


def prepare():
    if not sys.stdin.isatty():
        raise ValueError('Open this launcher in a local desktop terminal.')
    script = PLUGIN / 'installation/cli/desktop_setup.py'
    if Path(__file__).absolute() != script:
        raise ValueError(f'Copy the full trusted icct_nms folder to {PLUGIN} first.')
    for path in PLUGIN.parents:
        info = path.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid or info.st_mode & 0o022:
            raise ValueError(f'Unsafe installation parent {path}')
    check_copy(PLUGIN)
    if os.geteuid():
        return subprocess.run(['/usr/bin/pkexec', '/usr/bin/python3', '-I', '-B',
                               str(script)], cwd='/').returncode
    media = PLUGIN / 'installation/bundles/media'
    if not (media / 'rhel-9.4-x86_64/packages/bundle.json').is_file():
        raise ValueError('Missing full RHEL 9.4 x86_64 offline media.')
    media.chmod(0o700)
    origin = input('Cacti HTTPS origin (e.g. https://nms.example.org) or Enter for single IPv4 detection: ').strip()
    return subprocess.run(['/usr/bin/python3', '-I', '-B', str(PLUGIN / 'install.py'),
                           '--offline', '--cacti-root', str(PLUGIN.parents[1]),
                           '--prepare-enable', '--ssh-origin', origin or 'auto'],
                          cwd='/').returncode


if __name__ == '__main__':
    try:
        result = prepare()
    except (OSError, ValueError, EOFError) as error:
        print(f'Preparation stopped. {error}', file=sys.stderr)
        result = 1
    if os.geteuid() and sys.stdin.isatty():
        input('Preparation failed. Press Enter to close.' if result else
              'Ready for Cacti Install and Enable. Press Enter to close.')
    sys.exit(result)
