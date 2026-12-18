"""Read-only host identity, usable even where the Linux installer cannot run."""
import json
from pathlib import Path
import platform
import re


def normalized_arch(machine):
    value = machine.strip().lower()
    return {'amd64': 'x86_64', 'arm64': 'aarch64'}.get(value, value)


def detect():
    system = platform.system()
    arch = normalized_arch(platform.machine())
    if system == 'Linux':
        # Python 3.9 has no freedesktop_os_release; always read the actual system
        # release file, rather than an environment override or the build host.
        values = {}
        for line in Path('/etc/os-release').read_text().splitlines():
            if '=' in line and not line.startswith('#'):
                key, value = line.split('=', 1)
                values[key] = value.strip('"\'')
        identifier = values.get('ID', '')
        names = (identifier + ' ' + values.get('ID_LIKE', '')).split()
        if any(name in names for name in ('rhel', 'fedora', 'centos', 'rocky', 'almalinux')):
            family = 'rhel'
        elif any(name in names for name in ('debian', 'ubuntu')):
            family = 'debian'
        else:
            family = 'unsupported'
        return dict(family=family, id=identifier, version=values.get('VERSION_ID', ''), arch=arch)
    if system == 'Windows':
        return dict(family='windows', id='windows', version=platform.version(), arch=arch)
    return dict(family='unsupported', id=system.lower(), version=platform.release(), arch=arch)


def linux_target(target=None):
    target = detect() if target is None else target
    if target['family'] == 'windows':
        raise ValueError('Native Windows collector installation is not implemented: ICCT workers require Linux '
                         'systemd, POSIX permissions and Linux native packages. No changes were made.')
    if target['family'] not in ('rhel', 'debian') or not target['version'] or not target['id']:
        raise ValueError('Unsupported OS or incomplete distribution identity: ' + json.dumps(target))
    if target['arch'] not in ('x86_64', 'aarch64'):
        raise ValueError('Unsupported collector CPU architecture: ' + target['arch'])
    return target


def target_key(target):
    """A safe catalog directory name; identity is still checked against manifests."""
    value = '-'.join(target[key] for key in ('id', 'version', 'arch'))
    if not re.fullmatch(r'[a-zA-Z0-9][a-zA-Z0-9._-]*', value):
        raise ValueError('Invalid platform identity for media directory.')
    return value


def inventory(directory):
    """Report actual declared media only; a match is not proof of readiness."""
    rows = []
    for manifest in sorted(Path(directory).rglob('packages/bundle.json')):
        data = json.loads(manifest.read_text())
        rows.append(dict(target=data.get('target'), path=str(manifest.parent.parent)))
    return rows


def matching_media(directory, target):
    matches = sorted({Path(row['path']) for row in inventory(directory) if row['target'] == target})
    if len(matches) > 1:
        raise ValueError('Multiple matching offline bundles; select one with --media.')
    return matches[0] if matches else None


def report(directory):
    target = detect()
    media = inventory(directory)
    try:
        linux_target(target)
        supported, reason = True, None
    except ValueError as error:
        supported, reason = False, str(error)
    return dict(target=target, linux_installer_supported=supported, reason=reason,
                matching_media=[row['path'] for row in media if row['target'] == target],
                available_media=media, installation_performed=False)
