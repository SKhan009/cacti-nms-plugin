#!/usr/bin/python3 -I
"""Run from a clean, trusted download on the collector's Linux desktop."""
import hashlib
from pathlib import Path
import os
import shutil
import subprocess
import tempfile
import zipfile

# A desktop administrator approves this fixed installation. No web request can
# provide a path, executable, setup arguments, or a password to this launcher.
EXPECTED = 'b30fd31de60ed5fdee7bdfdf5ea02c7184b6c00ffb7474f00954cde0748a38b2'
STAGE = r"""
import hashlib, pathlib, subprocess, sys, tempfile, zipfile
with tempfile.TemporaryDirectory(prefix='icct-release-', dir='/root') as work:
    archive = pathlib.Path(work) / 'source.zip'
    digest = hashlib.sha256()
    with archive.open('xb') as output:
        while True:
            block = sys.stdin.buffer.read(1048576)
            if not block:
                break
            if output.tell() + len(block) > 536870912:
                sys.exit('Release exceeds size limit.')
            output.write(block)
            digest.update(block)
    if digest.hexdigest() != sys.argv[1]:
        sys.exit('Release integrity check failed. Extract a clean copy of the original ZIP.')
    with zipfile.ZipFile(archive) as files:
        files.extractall(work)
    subprocess.run(['/usr/bin/python3', '-I', '-B', str(pathlib.Path(work) / 'install.py'),
                    '--cacti-root', '/usr/share/cacti', '--offline', '--prepare-enable'],
                   cwd=work, check=True)
    subprocess.run(['/usr/bin/python3', '-I', '-B', str(pathlib.Path(work) / 'installation/cli/finish_desktop.py')],
                   cwd=work, check=True)
"""


def pack(root, output):
    with zipfile.ZipFile(output, 'w') as archive:
        for path in sorted(root.rglob('*')):
            if path.is_symlink():
                raise ValueError('Unexpected link in download: ' + path.name)
            if not path.is_file() or path == root / 'Install-ICCT-NMS.py':
                continue
            name = path.relative_to(root).as_posix()
            if '__pycache__' in path.parts or path.name in ('.DS_Store', '.directory'):
                continue
            info = zipfile.ZipInfo(name)
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            archive.writestr(info, path.read_bytes())
    output.seek(0)
    digest = hashlib.sha256()
    for block in iter(lambda: output.read(1048576), b''):
        digest.update(block)
    output.seek(0)
    return digest.hexdigest()


def install(root):
    if root.is_relative_to(Path('/usr/share/cacti')) or not (root / 'install.py').is_file():
        raise ValueError('Open the installer from a clean extracted download outside Cacti.')
    if not (os.environ.get('DISPLAY') or os.environ.get('WAYLAND_DISPLAY')):
        raise ValueError('Open this installer on the collector desktop.')
    with tempfile.TemporaryFile() as archive:
        if pack(root, archive) != EXPECTED:
            raise ValueError('Download changed or incomplete. Extract the original ZIP into an empty folder.')
        command = ['/usr/bin/python3', '-I', '-B', '-c', STAGE, EXPECTED]
        if os.geteuid():
            command = ['/usr/bin/pkexec', '--disable-internal-agent', *command]
        result = subprocess.run(command, cwd='/', stdin=archive, stdout=subprocess.PIPE,
                                stderr=subprocess.STDOUT, text=True, errors='replace')
        if result.returncode:
            lines = [line for line in result.stdout.splitlines()
                     if 'stopped' in line.lower() or 'error:' in line.lower()]
            raise ValueError(('\n'.join(lines[:6]) or result.stdout[-1600:] or
                              'Linux authorization cancelled or unavailable.')[:2000])
        confirmed = [line for line in result.stdout.splitlines() if line.startswith('Verified offline activation for https://')]
        if not confirmed:
            raise ValueError('Installation could not be verified. Check Offline Packages.')
        return confirmed[-1]


if __name__ == '__main__':
    try:
        report = install(Path(__file__).resolve().parent)
        kind, message = '--info', report + '. Open Cacti at this HTTPS address.'
    except (ValueError, OSError, zipfile.BadZipFile) as error:
        kind, message = '--error', str(error)
    print(message)
    if shutil.which('zenity'):
        subprocess.run(['zenity', kind, '--no-markup', '--title=ICCT NMS', '--text=' + message])
    raise SystemExit(int(kind == '--error'))
