#!/usr/bin/env python3
"""Install a GitHub main ZIP using the same verified bootstrap as release ZIPs."""
import argparse
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import zipfile


def matching_media(directory, target):
    """Select exact, declared targets; never substitute another release or CPU."""
    spec = importlib.util.spec_from_file_location(
        'icct_host_platform', Path(__file__).with_name('host_platform.py'))
    host = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(host)
    return host.matching_media(directory, target)


def installation_source(setup, directory, arguments, offline=False):
    explicit_source = any(flag in arguments for flag in ('--online', '--no-packages', '--application-only', '-h', '--help'))
    if offline and explicit_source:
        raise ValueError('--offline cannot be combined with online, source-only or help options.')
    if explicit_source:
        return None, list(arguments)
    target = setup.os_info()
    media = matching_media(directory, target)
    print('Detected collector: ' + json.dumps(target), flush=True)
    if media:
        print('Using matching offline media: ' + str(media), flush=True)
        return media, list(arguments)
    manifests = sorted(Path(directory).rglob('packages/bundle.json'))
    found = '; '.join(str(path) + ': ' + json.dumps(json.loads(path.read_text()).get('target'))
                      for path in manifests)
    raise ValueError('No matching offline media for ' + json.dumps(target) +
                     '. Searched: ' + str(Path(directory).absolute()) + '. ' +
                     ('Found media: ' + found + '. ' if found else
                      'No packages/bundle.json found. Loose RPMs alone are not a verified installer bundle. ') +
                     'Supply matching media with --media /path/to/media. '
                     'To update an already provisioned collector without installing RPMs, use --no-packages '
                     '(without --offline); this never uses repositories. '
                     'Repository installation requires explicit --online.')


def main():
    source = Path(__file__).resolve().parents[2]
    parser = argparse.ArgumentParser(description=__doc__, add_help=False)
    parser.add_argument('--cacti-root')
    parser.add_argument('--platform-info', action='store_true', help='Read-only host and media inventory (also on Windows).')
    parser.add_argument('--media', type=Path, help='Offline media or a directory containing platform-specific media trees.')
    parser.add_argument('--offline', action='store_true', help='Require matching offline media; never use repositories.')
    parser.add_argument('--allow-partial-media', action='store_true',
                        help='Explicitly allow a verified but incomplete package bundle.')
    args, remaining = parser.parse_known_args()
    location = args.media or source / 'installation/bundles/media'
    spec = importlib.util.spec_from_file_location('icct_host_platform', source / 'installation/cli/host_platform.py')
    host = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(host)
    if args.platform_info:
        if remaining or args.offline or args.allow_partial_media or args.cacti_root:
            parser.error('--platform-info is read-only; only --media may be added.')
        print(json.dumps(host.report(location), indent=2))
        return
    if any(flag in remaining for flag in ('-h', '--help')):
        # Do not repackage the entire source (or import Linux-only modules) for help.
        parser.print_help()
        print('\nInstallation options:', flush=True)
        subprocess.run([sys.executable, str(source / 'installation/cli/deploy.py'), '--help'], check=True)
        return
    host.linux_target()
    spec = importlib.util.spec_from_file_location('icct_release_package', source / 'installation/cli/package.py')
    package = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(package)
    args.cacti_root = str(package.setup.discover_cacti_root(args.cacti_root))
    media, remaining = installation_source(package.setup,
        location, remaining, args.offline)
    with tempfile.TemporaryDirectory(prefix='icct-complete-installer-') as temporary:
        archive = Path(temporary) / 'installer.zip'
        package.build_archive(source, archive, media=media, allow_partial=args.allow_partial_media)
        release = Path(temporary) / 'release'
        with zipfile.ZipFile(archive) as stream:
            stream.extractall(release)
        command = [sys.executable, str(release / 'install.py')]
        if args.allow_partial_media:
            command.append('--allow-partial-media')
        if args.offline:
            command.append('--offline')
        if args.cacti_root:
            command += ['--cacti-root', args.cacti_root]
        subprocess.run(command + remaining, check=True)


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, subprocess.CalledProcessError) as error:
        print('Installation stopped: ' + str(error), file=sys.stderr)
        sys.exit(1)

