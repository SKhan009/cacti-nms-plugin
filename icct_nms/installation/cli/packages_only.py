#!/usr/bin/env python3
"""Install all or selected offline RPM profiles independently of Cacti configuration."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys

import host_platform
import offline_rpm
import setup


def profiles():
    return ['base'] + [name for name, spec in setup.MANIFEST['optional_components'].items()
                       if spec['packages']['rhel']]


def selected_profiles(selection):
    available = profiles()
    if not selection or selection == ['all']:
        return available
    if 'all' in selection or set(selection) - set(available):
        raise ValueError('Choose all, or one or more named profiles: ' + ', '.join(available))
    return list(dict.fromkeys(selection))


def verified_packages(media, target, selection):
    """Verify every selected profile before any transaction; collapse shared RPMs."""
    if target['family'] != 'rhel':
        raise ValueError('The standalone RPM installer requires a RHEL-family system.')
    files, names = {}, set()
    for profile in selection:
        component = None if profile == 'base' else profile
        directory = media / ('packages' if component is None else 'components/' + component)
        if not (directory / 'bundle.json').is_file():
            raise ValueError('Missing offline profile ' + profile + ': ' + str(directory) +
                             '. Supply matching packages and bundle.json; no download was attempted.')
        paths = setup.verify_bundle(directory, target, component)
        names.update(setup.component_packages(target, component))
        for path in paths:
            if path.suffix != '.rpm':
                raise ValueError('RHEL media must contain RPMs: ' + str(path))
            digest = hashlib.sha256(path.read_bytes()).hexdigest()
            # A dependency may appear in several profiles. DNF needs one candidate.
            files.setdefault(digest, path)
    return list(files.values()), sorted(names)


def validate_rpms(files, target):
    identities = {}
    for path in files:
        result = subprocess.run(['rpm', '-qp', '--qf', '%{NAME}\t%{ARCH}\t%{NEVRA}', str(path)],
                                check=True, capture_output=True, text=True)
        name, arch, nevra = result.stdout.strip().split('\t')
        if arch not in (target['arch'], 'noarch'):
            raise ValueError('RPM architecture differs from this server: ' + str(path))
        if (name, arch) in identities:
            raise ValueError('Conflicting RPMs across profiles: ' + name + ' (' + nevra + ')')
        identities[name, arch] = nevra


def preserve_unmanaged_runtimes(selection):
    for profile in selection:
        spec = setup.MANIFEST['optional_components'].get(profile, {})
        binary = spec.get('native_binary')
        if binary and Path(binary).exists():
            result = subprocess.run(['rpm', '-qf', binary], capture_output=True)
            if result.returncode:
                raise ValueError('Existing runtime is managed outside RPM: ' + binary +
                                 '. Select other profiles until this runtime is migrated to RPM.')


def execute(media, selection, preview=True):
    setup.check_python_runtime()
    target = setup.os_info()
    selected = selected_profiles(selection)
    selected_media = host_platform.matching_media(Path(media).resolve(), target)
    if selected_media is None:
        raise ValueError('No matching offline media for ' + json.dumps(target) + '; no download was attempted.')
    files, names = verified_packages(selected_media, target, selected)
    validate_rpms(files, target)
    preserve_unmanaged_runtimes(selected)
    if not preview and os.geteuid() != 0:
        raise ValueError('Run install with sudo /usr/bin/python3; plan does not install packages.')
    print(json.dumps({'mode': 'plan' if preview else 'install', 'target': target,
                      'profiles': selected, 'required_packages': names,
                      'verified_rpms': len(files)}, indent=2), flush=True)
    # One resolution/transaction for all selected profiles. No repository fallback.
    return offline_rpm.install_missing(files, names, target, preview=preview)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['list', 'plan', 'install'])
    parser.add_argument('--media', type=Path, default=setup.PLUGIN / 'installation/bundles/media')
    parser.add_argument('--profile', action='append', choices=['all'] + profiles(),
                        help='Repeat to choose profiles; default: all profiles.')
    args = parser.parse_args()
    if args.action == 'list':
        print('\n'.join(profiles()))
        return
    execute(args.media, args.profile, preview=args.action == 'plan')


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, KeyError, subprocess.CalledProcessError) as error:
        sys.exit('Package installation stopped: ' + str(error))

