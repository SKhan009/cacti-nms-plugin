#!/usr/bin/env python3
"""Build and audit one complete offline release on a matching RHEL 9 build host."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import struct
import subprocess
import sys
import tempfile
import zipfile

import host_platform
import native
import native_rpm
import package
import setup


def choose_target(requested, observed=None):
    """Auto uses the real build host; explicit targets are never cross-compiled or relabeled."""
    observed = setup.os_info() if observed is None else observed
    if (observed['family'] != 'rhel' or observed['version'].split('.')[0] != '9'
            or observed['arch'] not in ('x86_64', 'aarch64')):
        raise ValueError('The complete RPM/native builder currently requires a RHEL-family 9 '
                         'x86_64 or aarch64 host; observed ' + json.dumps(observed))
    required = host_platform.target_key(observed)
    if requested not in ('auto', required):
        raise ValueError('Build host must match requested target ' + requested + '; observed ' + required)
    return observed


def require_target(target):
    observed = setup.os_info()
    if observed != target:
        raise ValueError('Build host must match ' + json.dumps(target) +
                         '; observed ' + json.dumps(observed) +
                         '. Never relabel another platform\'s RPMs or native binaries.')


def profiles(target):
    return [None] + [name for name, spec in setup.MANIFEST['optional_components'].items()
                     if spec['packages'][target['family']]]


def profile_directory(media, component):
    return media / ('components/' + component if component else 'packages')


def rpm_identity(path):
    result = subprocess.run(['rpm', '-qp', '--qf', '%{NAME}\t%{ARCH}\t%{NEVRA}', str(path)],
                            check=True, capture_output=True, text=True)
    name, arch, nevra = result.stdout.split('\t')
    return name, arch, nevra


def verify_elf(path, arch):
    with path.open('rb') as stream:
        header = stream.read(20)
    expected = {'x86_64': 62, 'aarch64': 183}[arch]
    if (len(header) != 20 or header[:4] != b'\x7fELF' or header[4:6] != b'\x02\x01'
            or struct.unpack('<H', header[18:20])[0] != expected):
        raise ValueError('Native runtime is not a compatible 64-bit ELF executable: ' + str(path))


def audit(media, target):
    """Check bytes, RPM headers and dependency closure without the build host's RPM database."""
    import dnf

    packages = {}
    requested = set()
    counts = {}
    for component in profiles(target):
        directory = profile_directory(media, component)
        files = setup.verify_bundle(directory, target, component)
        counts[component or 'base'] = len(files)
        required = set(setup.component_packages(target, component))
        present = set()
        for path in files:
            name, arch, nevra = rpm_identity(path)
            if arch not in (target['arch'], 'noarch'):
                raise ValueError('Incompatible RPM architecture: ' + str(path))
            present.add(name)
            key = (name, arch)
            digest = native.digest(path)
            if key in packages and packages[key][1:] != (nevra, digest):
                raise ValueError('Conflicting RPM versions or bytes across profiles: ' + name)
            packages[key] = (path, nevra, digest)
        if required - present:
            raise ValueError('Bundle lacks requested RPMs: ' + ', '.join(sorted(required - present)))
        requested.update(required)
    for component, executable in [('pathchar', 'sbin/pchar'), ('guacamole-strict', 'sbin/guacd')]:
        directory = media / 'native' / component
        data = native.verify_bundle(directory, target)
        if data['component'] != component or executable not in data['files']:
            raise ValueError('Native bundle is missing its required executable: ' + component)
        verify_elf(directory / 'payload' / executable, target['arch'])
        native.verify_payload_architecture(directory, data, target)
        if component == 'guacamole-strict' and 'lib/libguac-client-ssh.so' not in data['files']:
            raise ValueError('Guacamole was built without the SSH client library.')
    with tempfile.TemporaryDirectory(prefix='icct-release-audit-') as temporary, dnf.Base() as base:
        base.conf.plugins = False
        base.conf.install_weak_deps = False
        base.conf.cachedir = temporary + '/cache'
        base.conf.persistdir = temporary + '/state'
        base.fill_sack(load_system_repo=False, load_available_repos=False)
        candidates = base.add_remote_rpms([str(entry[0]) for entry in packages.values()])
        for name in sorted(requested):
            matches = [pkg for pkg in candidates if pkg.name == name]
            if len(matches) != 1:
                raise ValueError('Expected one bundled package for ' + name)
            base.package_install(matches[0])
        base.resolve(allow_erasing=False)
        resolved = {pkg.name for pkg in base.transaction.install_set}
        if requested - resolved:
            raise ValueError('Dependency audit omitted required packages.')
    return dict(target=target, profiles=counts, unique_rpms=len(packages),
                dependency_closure='resolved without installed packages or repositories',
                native_components=['pathchar', 'guacamole-strict'],
                runtime_tested=False)


def prepare_media(media, target):
    # Package download needs no root; native compilation must never run as root.
    if os.geteuid() == 0:
        raise ValueError('Run the release builder as an unprivileged build account.')
    missing = [name for name in ('dnf', 'rpm', 'rpmbuild', 'gcc', 'g++', 'make', 'patch', 'pkg-config')
               if not shutil.which(name)]
    if missing:
        raise ValueError('Missing build tools: ' + ', '.join(missing))
    for component in [None] + setup.repository_components(target):
        directory = profile_directory(media, component)
        if (directory / 'bundle.json').is_file():
            setup.verify_bundle(directory, target, component)
        else:
            setup.download_bundle(directory, target, component)
    for component in native.PROFILES:
        directory = media / 'native' / component
        if (directory / 'native.json').is_file():
            native.verify_bundle(directory, target)
        else:
            native.build(component, directory)
        rpms = profile_directory(media, component)
        if (rpms / 'bundle.json').is_file():
            setup.verify_bundle(rpms, target, component)
        else:
            native_rpm.build(directory, rpms, 'rpmbuild')


def build(media, output, target, existing=False):
    require_target(target)
    if any(path.exists() for path in (output, output.with_suffix(output.suffix + '.sha256'),
                                     output.with_suffix(output.suffix + '.audit.json'))):
        raise ValueError('Use a new output filename; existing releases are preserved.')
    if not existing:
        prepare_media(media, target)
    report = audit(media, target)
    output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='.icct-release-', dir=output.parent) as temporary:
        staged = Path(temporary) / output.name
        result = package.build_archive(setup.PLUGIN, staged, media=media)
        if not result['complete_media'] or result['target'] != target:
            raise ValueError('Refusing to publish an incomplete or mismatched release.')
        with zipfile.ZipFile(staged) as stream:
            bad = stream.testzip()
            if bad:
                raise ValueError('Archive integrity check failed: ' + bad)
        # The report describes package validation, not a fresh-VM runtime test.
        report['archive_sha256'] = hashlib.sha256(staged.read_bytes()).hexdigest()
        staged.replace(output)
    output.with_suffix(output.suffix + '.sha256').write_text(report['archive_sha256'] + '  ' + output.name + '\n')
    output.with_suffix(output.suffix + '.audit.json').write_text(json.dumps(report, indent=2) + '\n')
    return report


def build_catalog(catalog, output, target, existing=False):
    """Publish target media only after the complete release and all audit checks pass."""
    require_target(target)
    catalog = Path(catalog).resolve()
    destination = catalog / host_platform.target_key(target)
    matching = host_platform.matching_media(catalog, target)
    if existing:
        if matching is None:
            raise ValueError('No existing audited target media to package: ' + str(destination))
        return build(matching, output, target, existing=True)
    if matching is not None or destination.exists():
        raise ValueError('Target media already exists; audit it with --existing-media or build into a new catalog. '
                         'Never merge incomplete target media: ' + str(matching or destination))
    catalog.mkdir(parents=True, exist_ok=True)
    # Stage outside the catalog so the main-ZIP launcher cannot discover a partially
    # downloaded packages/bundle.json. The same parent filesystem permits atomic rename.
    with tempfile.TemporaryDirectory(prefix='.icct-catalog-build-', dir=catalog.parent) as temporary:
        staging = Path(temporary) / 'media'
        report = build(staging, output, target)
        if report.get('target') != target:
            raise ValueError('Refusing to publish media without the matching complete audit.')
        (staging / 'audit.json').write_text(json.dumps(report, indent=2) + '\n')
        if destination.exists() or host_platform.matching_media(catalog, target) is not None:
            raise ValueError('Catalog changed during the build; the new audited release ZIP is preserved.')
        staging.rename(destination)
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    locations = parser.add_mutually_exclusive_group(required=True)
    locations.add_argument('--media', type=Path, help='Build/cache directory for the complete target media.')
    locations.add_argument('--media-root', type=Path,
                           help='Media catalog root; publish an exact platform subdirectory only after complete audit.')
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--existing-media', action='store_true', help='Audit and package already built media without downloads.')
    parser.add_argument('--target', default='auto',
                        help='auto or exact distribution-version-architecture, e.g. rhel-9.4-x86_64.')
    args = parser.parse_args()
    target = choose_target(args.target)
    if args.media_root:
        report = build_catalog(args.media_root, args.output.resolve(), target, args.existing_media)
    else:
        report = build(args.media.resolve(), args.output.resolve(), target, args.existing_media)
    print(json.dumps(report, indent=2))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, OSError, subprocess.CalledProcessError) as error:
        sys.exit('Release build stopped: ' + str(error))

