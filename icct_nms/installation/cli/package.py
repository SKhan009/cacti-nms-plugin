#!/usr/bin/env python3
"""Build a complete source + optional target-specific dependency installer archive."""
import argparse
import hashlib
import importlib.util
import json
from pathlib import Path
import re
import zipfile

ROOT = Path(__file__).resolve().parents[2]
MEDIA_PREFIX = "icct_nms/installation/bundles/media/"
spec = importlib.util.spec_from_file_location("icct_setup", ROOT / "installation/cli/setup.py")
setup = importlib.util.module_from_spec(spec)
spec.loader.exec_module(setup)


REQUIRED_SOURCE = (
    "INFO",
    "setup.php",
    "install.py",
    "installation/cli/launcher.py",
    "installation/cli/host_platform.py",
    "installation/cli/package.py",
    "installation/cli/deploy.py",
    "installation/cli/setup.py",
    "shared/services/auth.php",
    "shared/services/backend_access.php",
    "shared/services/login.php",
    "shared/services/shell_context.php",
    "shared/services/permissions.php",
    "shared/services/polling_cadence.php",
    "shared/services/device_readings.php",
    "shared/services/bootstrap.php",
    "shared/services/native_rrd.php",
    "shared/js/browser-utils.js",
    "dashboard/topology/services/topology_protocols.php",
    "dashboard/topology/services/topology_rrd_service.php",
    "dashboard/location/cli/location_worker.php",
    "inventory/discovery/cli/discovery_worker.php",
    "protocols/netflow/cli/netflow_worker.php",
    "users/controllers/users.php",
    "users/templates/field.php",
    "users/services/repository.php",
    "users/services/shared.php",
    "users/templates/settings_fields.php",
    "user_groups/controllers/user_groups.php",
)


def source_files(root):
    """Package code, never a running installation's credentials, uploads or runtime state."""
    files = []
    for path in sorted(root.rglob("*")):
        relative = path.relative_to(root)
        # Native library aliases are checked separately when packaging the selected media.
        if (relative.parts[:3] == ("installation", "bundles", "media")
                and relative.parts[-3:-1] == ("payload", "lib") and ".so" in path.name):
            continue
        if path.is_symlink():
            raise ValueError("Refusing source symlink: " + str(relative))
        if not path.is_file():
            continue
        if any(
            part in (".git", ".svn", "__pycache__", "node_modules", ".DS_Store", "tests")
            for part in relative.parts
        ):
            continue
        if path.name.startswith("test_") or path.name.endswith("_test.php"):
            continue
        if (
            path.name.startswith(("._", ".env"))
            or path.name in (".editorconfig", ".gitignore", "config.local.json", "ssh.config.local.json")
            or path.suffix in (".pyc", ".log", ".pem", ".key")
        ):
            continue
        if relative.parts[:2] == ("installation", "bundles") and relative.as_posix() != "installation/bundles/.htaccess":
            continue
        private = [
            "protocols/snmp/mibs/storage",
            "protocols/snmp/mibs/queries",
            "shared/assets/images/device-types/uploads",
        ]
        if any(str(relative).startswith(prefix + "/") for prefix in private) and path.name != ".htaccess":
            continue
        files.append((path, relative.as_posix()))
    return files


def build_dependencies_archive(root, output, media=None):
    """Publish a package-only installer; no application or receiver configuration."""
    import packages_only

    root, output = Path(root).resolve(), Path(output).resolve()
    if root in output.parents or output.exists():
        raise ValueError('Use a new archive filename outside the plugin directory.')
    files = [(root / name, 'icct_nms/' + name) for name in (
        'installation/dependencies.json', 'installation/cli/setup.py',
        'installation/cli/offline_rpm.py', 'installation/cli/packages_only.py',
        'installation/cli/host_platform.py')]
    files.append((root.parent / 'install-packages.py', 'install-packages.py'))
    target = None
    if media:
        media = Path(media).resolve()
        target = json.loads((media / 'packages/bundle.json').read_text())['target']
        packages_only.verified_packages(media, target, packages_only.profiles())
        for profile in packages_only.profiles():
            component = None if profile == 'base' else profile
            directory = media / ('packages' if component is None else 'components/' + component)
            for path in setup.verify_bundle(directory, target, component) + [directory / 'bundle.json']:
                files.append((path, MEDIA_PREFIX + path.relative_to(media).as_posix()))
    # Multiple compact component profiles can refer to the same physical base RPM.
    files = list(dict.fromkeys(files))
    manifest = {'format': 1, 'packages_only': True, 'target': target,
                'complete_package_media': media is not None, 'files': {}}
    instructions = (
        'Standalone ICCT package installer\n\n'
        'Extract the entire ZIP outside the web root. Run from the extracted directory.\n'
        'List profiles: /usr/bin/python3 install-packages.py list\n'
        'Preview all: /usr/bin/python3 install-packages.py plan\n'
        'Install all: sudo /usr/bin/python3 install-packages.py install\n'
        'Select profiles by repeating --profile, for example --profile base --profile pathchar.\n'
        'The default is all profiles. Existing RPMs are reused; repositories are never contacted.\n'
        'No Cacti deployment, database, device IP, listener, sender or receiver configuration is performed.\n'
        'Distribution RPM installation scriptlets retain their normal package behavior.\n'
        'Media must match the destination OS release and CPU architecture exactly.\n'
    )
    instructions += ('Included media target: ' + json.dumps(target) + '\n' if media else
                     'TOOLS ONLY: this archive contains no RPMs. Supply --media /path/to/matching/media '
                     'for plan/install. RHEL 9.4 x86_64 media must be obtained separately.\n')
    output.parent.mkdir(parents=True, exist_ok=True)
    try:
        with zipfile.ZipFile(output, 'x', compression=zipfile.ZIP_DEFLATED) as archive:
            for path, name in files:
                archive.write(path, name)
                manifest['files'][name] = hashlib.sha256(path.read_bytes()).hexdigest()
            archive.writestr('INSTALL-PACKAGES.txt', instructions)
            archive.writestr('packages-release.json', json.dumps(manifest, indent=2) + '\n')
    except BaseException:
        output.unlink(missing_ok=True)
        raise
    return manifest


def build_archive(root, output, bundle=None, native_bundles=None, component_bundles=None, media=None, allow_partial=False):
    setup.check_python_runtime()
    root, output = Path(root).resolve(), Path(output).resolve()
    if root in output.parents:
        raise ValueError("Release archives must be written outside the plugin directory.")
    if output.exists():
        raise ValueError("Refusing to replace an existing release archive.")
    missing = [name for name in REQUIRED_SOURCE if not (root / name).is_file() or not (root / name).stat().st_size]
    if missing:
        raise ValueError("Incomplete plugin source; extract the complete archive. Missing: " + ", ".join(missing))
    info = re.search(r"^version\s*=\s*(\d+\.\d+\.\d+)\s*$", (root / "INFO").read_text(), re.MULTILINE)
    php = re.search(r"'version'\s*=>\s*'(\d+\.\d+\.\d+)'", (root / "setup.php").read_text())
    if not info or not php or info.group(1) != php.group(1):
        raise ValueError("Plugin version mismatch between INFO and setup.php.")
    files = source_files(root)
    if media:
        if bundle or native_bundles or component_bundles:
            raise ValueError("--media supplies the base, component and native bundles together.")
        media = Path(media).resolve()
        bundle = media / "packages"
        target = json.loads((bundle / "bundle.json").read_text())["target"]
        component_bundles = [
            media / "components" / component
            for component, spec in setup.MANIFEST["optional_components"].items()
            if spec["packages"][target["family"]] and
            (not allow_partial or (media / "components" / component).exists() or (media / "components" / component).is_symlink())
        ]
        native_bundles = [media / "native" / name for name in ("guacamole-strict", "pathchar")
                          if not allow_partial or (media / "native" / name).exists() or (media / "native" / name).is_symlink()]
    packages, target = [], None
    if bundle:
        bundle = Path(bundle).resolve()
        target = json.loads((bundle / "bundle.json").read_text())["target"]
        packages = setup.verify_bundle(bundle, target)
    component_files, package_components = [], []
    for directory in component_bundles or []:
        directory = Path(directory).resolve()
        component_target = json.loads((directory / "bundle.json").read_text())["target"]
        if target is None or component_target != target:
            raise ValueError("Component bundles require a base bundle for the same OS and CPU.")
        component = setup.verify_component_bundle(directory, target)
        if component in package_components:
            raise ValueError("Duplicate package component.")
        package_components.append(component)
        for path in setup.verify_bundle(directory, target, component) + [directory / "bundle.json"]:
            # Compact media references shared RPMs from the verified base catalog.
            if path.parent == bundle and path.suffix == ".rpm":
                continue
            component_files.append((path, "components/" + component + "/" + path.name))
    if media and (media / "https").is_dir():
        for path in setup.https_adapter().files(media, target):
            component_files.append((path, "https/" + path.name))
    native_files, native_components = {}, []
    if native_bundles:
        native_spec = importlib.util.spec_from_file_location(
            "icct_package_native", root / "installation/cli/native.py"
        )
        native = importlib.util.module_from_spec(native_spec)
        native_spec.loader.exec_module(native)
        for directory in native_bundles:
            directory = Path(directory).resolve()
            native_target = json.loads((directory / "native.json").read_text())["target"]
            if target and native_target != target:
                raise ValueError("Native and OS package bundles target different systems.")
            rpm_directory = (media / "components" / directory.name
                             if media and directory.name in package_components else None)
            data, payload = native.package_payload(directory, native_target, rpm_directory)
            component = data["component"]
            if media and directory.name != component:
                raise ValueError("Native component does not match media directory.")
            if component in native_components:
                raise ValueError("Duplicate native component.")
            native_components.append(component)
            prefix = "native/" + component + "/"
            native_files[prefix + "native.json"] = (directory / "native.json").read_bytes()
            for name, content in payload.items():
                native_files[prefix + "payload/" + name] = content
    expected = {name for name, spec in setup.MANIFEST['optional_components'].items()
                if target and spec['packages'][target['family']]}
    complete = bool(media) and set(package_components) == expected and set(native_components) == {'guacamole-strict', 'pathchar'}
    manifest = {
        "format": 1,
        "target": target,
        "native_components": native_components,
        "package_components": package_components,
        "complete_media": complete,
        "partial_media": bool(media) and not complete,
        "files": {},
    }
    output.parent.mkdir(parents=True, exist_ok=True)
    try:
        with zipfile.ZipFile(output, "x", compression=zipfile.ZIP_DEFLATED) as archive:
            for path, name in files:
                name = "icct_nms/" + name
                archive.write(path, name)
                manifest["files"][name] = hashlib.sha256(path.read_bytes()).hexdigest()
            bootstrap = (root / "installation/cli/deploy.py").read_bytes()
            archive.writestr("install.py", bootstrap)
            manifest["files"]["install.py"] = hashlib.sha256(bootstrap).hexdigest()
            base_files = [
                (path, "packages/" + path.name)
                for path in packages + ([bundle / "bundle.json"] if bundle else [])
            ]
            for relative, content in native_files.items():
                name = MEDIA_PREFIX + relative
                archive.writestr(name, content)
                manifest["files"][name] = hashlib.sha256(content).hexdigest()
            for path, relative in base_files + component_files:
                name = MEDIA_PREFIX + relative
                archive.write(path, name)
                manifest["files"][name] = hashlib.sha256(path.read_bytes()).hexdigest()
            archive.writestr("release.json", json.dumps(manifest, indent=2) + "\n")
            install_options = "" if target else " --no-packages"
            if manifest['partial_media']:
                install_options += " --allow-partial-media"
            media_note = (
                "The installer automatically locates offline media in " + MEDIA_PREFIX + "."
                if target else
                "This source-only archive contains no RPM media. The offline command requires installed dependencies."
            )
            if manifest['partial_media']:
                media_note += ' Partial media: absent optional profiles remain unavailable; existing runtimes are retained.'
            archive.writestr(
                "INSTALL.txt",
                "Extract the entire ZIP outside the web root. Run these commands from the extracted directory.\n"
                f"Read-only verification: python3 install.py{install_options} --plan\n"
                f"Install: sudo python3 install.py{install_options}\n"
                "Update application files and schema on an existing collector: sudo python3 install.py --application-only\n"
                "Use the installer to update a system-owned Cacti directory. Cancel any partial desktop copy first.\n"
                "Standard Cacti paths are detected. For a custom path add --cacti-root /path/to/cacti.\n"
                f"{media_note} Existing local configuration and uploads are retained.\n"
                "SHA-256 hashes detect transport changes; obtain this archive from your trusted build system.\n",
            )
    except BaseException:
        output.unlink(missing_ok=True)
        raise
    return manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", required=True)
    parser.add_argument("--bundle")
    parser.add_argument("--media", help="Build a complete installer from packages/, components/ and native/")
    parser.add_argument("--allow-partial-media", action="store_true", help="Include available verified profiles; never ignore invalid bundles.")
    parser.add_argument("--source-only", action="store_true", help="Explicitly omit all offline media.")
    parser.add_argument("--packages-only", action="store_true", help="Build a standalone RPM installer without application integration.")
    parser.add_argument("--component-bundle", action="append", default=[])
    parser.add_argument("--native-bundle", action="append", default=[])
    args = parser.parse_args()
    if args.packages_only:
        if args.bundle or args.component_bundle or args.native_bundle or args.allow_partial_media:
            parser.error('--packages-only accepts complete --media or --source-only.')
        if args.source_only == bool(args.media):
            parser.error('With --packages-only select exactly one of --media or --source-only.')
        result = build_dependencies_archive(ROOT, args.output, args.media)
        print(json.dumps({'archive': str(Path(args.output).resolve()), 'target': result['target'],
                          'complete_package_media': result['complete_package_media']}, indent=2))
        return
    if args.source_only and (args.media or args.bundle or args.component_bundle or args.native_bundle or args.allow_partial_media):
        parser.error('--source-only cannot be combined with media options.')
    if not args.source_only and not (args.media or args.bundle or args.component_bundle or args.native_bundle):
        bundled = ROOT / 'installation/bundles/media'
        host_spec = importlib.util.spec_from_file_location(
            "icct_host_platform", Path(__file__).with_name("host_platform.py"))
        host = importlib.util.module_from_spec(host_spec)
        host_spec.loader.exec_module(host)
        selected = host.matching_media(bundled, setup.os_info())
        if selected is None:
            parser.error('No matching bundled media. Supply --media or explicitly select --source-only.')
        args.media = str(selected)
    result = build_archive(
        ROOT, args.output, args.bundle, args.native_bundle, args.component_bundle, media=args.media,
        allow_partial=args.allow_partial_media
    )
    print(
        json.dumps(
            {
                "archive": str(Path(args.output).resolve()),
                "files": len(result["files"]),
                "target": result["target"],
                "archive_type": 'complete-offline' if result['complete_media'] else ('partial-offline' if result['target'] else 'source-only'),
                "package_components": result['package_components'],
                "native_components": result['native_components'],
            },
            indent=2,
        )
    )


if __name__ == "__main__":
    main()

