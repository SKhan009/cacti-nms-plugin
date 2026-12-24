#!/usr/bin/env python3
"""Portable ICCT dependency setup. Package/service mutations require an explicit install command."""
import argparse
import datetime
import hashlib
import importlib.util
import ipaddress
import json
import os
from pathlib import Path
import platform
import re
import shutil
import subprocess
import sys
import tempfile
import time

# Windows can import platform detection without importing POSIX-only modules.
if os.name == "posix":
    import grp
    import pwd

PLUGIN = Path(__file__).resolve().parents[2]
MANIFEST = json.loads((PLUGIN / "installation/dependencies.json").read_text())


def run(args, **kwargs):
    print("+ " + " ".join(map(str, args)), flush=True)
    return subprocess.run(list(map(str, args)), check=True, **kwargs)


def os_info():
    spec = importlib.util.spec_from_file_location(
        "icct_host_platform", Path(__file__).with_name("host_platform.py"))
    host = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(host)
    return host.linux_target()


def validate_root(value):
    root = Path(value).resolve()
    if not (root / "include/cli_check.php").is_file() or root / "plugins/icct_nms" != PLUGIN:
        raise ValueError(
            "Run the installer shipped inside the target Cacti plugins/icct_nms directory."
        )
    # systemd substitution and existing adapters require simple absolute paths.
    if not re.fullmatch(r"/[A-Za-z0-9_./-]+", str(root)):
        raise ValueError("Cacti path must use letters, digits, slash, dot, underscore or hyphen.")
    return root


def discover_cacti_root(value=None):
    if value:
        return Path(value).resolve()
    candidates = [path for path in (Path('/usr/share/cacti'), Path('/var/www/html/cacti'))
                  if (path / 'include/cli_check.php').is_file()]
    if len(candidates) != 1:
        raise ValueError('Specify --cacti-root /path/to/cacti (no unique Cacti installation found).')
    return candidates[0]


def check_python_runtime(version=None):
    current = tuple(sys.version_info[:3] if version is None else version)
    required = tuple(int(part) for part in MANIFEST["python_min"].split("."))
    if current < required:
        raise ValueError(
            "Python "
            + MANIFEST["python_min"]
            + " or newer is required for setup and collectors; use a supported Python runtime."
        )
    # Validate every platform before distributing a manifest, not only this host's list.
    for family in MANIFEST['packages']:
        component_packages({'family': family})
    for component, spec in MANIFEST['optional_components'].items():
        for family, packages in spec['packages'].items():
            if packages:
                component_packages({'family': family}, component)


def component_packages(target, component=None):
    if component is not None and component not in MANIFEST["optional_components"]:
        raise ValueError("Unknown component: " + str(component))
    packages = (
        MANIFEST["packages"][target["family"]]
        if component is None
        else MANIFEST["optional_components"][component]["packages"][target["family"]]
    )
    if not isinstance(packages, list):
        raise ValueError('Package definitions must be lists of package names.')
    packages = list(packages)
    if not packages:
        raise ValueError(
            "No supported repository package for this component on this OS; use the approved native build guide."
        )
    version = tuple(int(part) for part in re.findall(r"\d+", target.get("version", "0")))
    for rule in MANIFEST.get("package_overrides", []):
        minimum = tuple(int(part) for part in rule.get("min_version", "0").split("."))
        if rule["id"] == target.get("id") and version >= minimum:
            packages = [rule["replacements"].get(package, package) for package in packages]
    for package in packages:
        if not isinstance(package, str) or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9+_.:-]*', package):
            raise ValueError('Invalid package name in dependencies.json: ' + repr(package) +
                             '. Executable paths belong in binary definitions, not package lists.')
    return packages


def verify_bundle(directory, target, component=None):
    directory = Path(directory).resolve()
    data = json.loads((directory / "bundle.json").read_text())
    if data.get("format") != 1 or data.get("target") != target:
        raise ValueError("Offline bundle OS version or CPU architecture differs from this server.")
    if (
        data.get("packages") != component_packages(target, component)
        or data.get("component") != component
    ):
        raise ValueError("Bundle package list does not match this plugin release; rebuild it.")
    files = []
    shared = None
    for name, expected in data.get("files", {}).items():
        if Path(name).name != name or not name.endswith((".rpm", ".deb")):
            raise ValueError("Invalid bundle package path.")
        path = directory / name
        # Compact Git archives retain shared RPMs once, in this target's base profile.
        # A present local copy (including a broken symlink) must pass its own checks.
        if (component and directory.name == component and directory.parent.name == "components"
                and name.endswith(".rpm") and not path.is_symlink() and not path.exists()):
            base = directory.parent.parent / "packages"
            if shared is None:
                manifest = base / "bundle.json"
                if base.is_symlink() or manifest.is_symlink() or not manifest.is_file():
                    raise ValueError("Missing or unsafe shared RPM catalog.")
                catalog = json.loads(manifest.read_text())
                if (catalog.get("format") != 1 or catalog.get("target") != target
                        or catalog.get("component") is not None
                        or catalog.get("packages") != component_packages(target)):
                    raise ValueError("Shared RPM catalog does not match this release.")
                shared = catalog.get("files", {})
            if name not in shared or shared[name] != expected:
                raise ValueError("Missing or changed offline package: " + name)
            path = base / name
        if (
            path.is_symlink()
            or not path.is_file()
            or hashlib.sha256(path.read_bytes()).hexdigest() != expected
        ):
            raise ValueError("Missing or changed offline package: " + name)
        files.append(path)
    if not files:
        raise ValueError("Offline bundle has no packages.")
    return sorted(files)


def verify_package_headers(files, target, required):
    """Before any release deployment, validate package format/CPU from actual metadata."""
    allowed = {'x86_64': 'amd64', 'aarch64': 'arm64'}
    family = target['family']
    expected_arch = target['arch'] if family == 'rhel' else allowed[target['arch']]
    independent = 'noarch' if family == 'rhel' else 'all'
    suffix = '.rpm' if family == 'rhel' else '.deb'
    present = set()
    identities = set()
    for path in files:
        path = Path(path)
        if path.suffix != suffix:
            raise ValueError('Unexpected package format for collector: ' + str(path))
        if family == 'rhel':
            args = ['rpm', '-qp', '--qf', '%{NAME}\t%{ARCH}', str(path)]
            output = subprocess.run(args, check=True, capture_output=True, text=True).stdout
            name, arch = output.strip().split('\t')
        else:
            output = subprocess.run(['dpkg-deb', '-f', str(path), 'Package', 'Architecture'],
                                    check=True, capture_output=True, text=True).stdout
            fields = dict(line.split(': ', 1) for line in output.splitlines() if ': ' in line)
            name, arch = fields['Package'], fields['Architecture']
        if arch not in (expected_arch, independent):
            raise ValueError('Package header architecture differs from collector: ' + str(path) + ' (' + arch + ')')
        key = (name, arch)
        if key in identities:
            raise ValueError('Multiple package versions in the same profile: ' + name)
        identities.add(key)
        present.add(name)
        present.add(name + ':' + arch)
    missing = set(required) - present
    if missing:
        raise ValueError('Offline media lacks requested packages: ' + ', '.join(sorted(missing)))
    return identities


def verify_component_bundle(directory, target):
    component = json.loads((Path(directory) / "bundle.json").read_text()).get("component")
    if component not in MANIFEST["optional_components"]:
        raise ValueError("Unknown component bundle.")
    verify_bundle(directory, target, component)
    return component


def download_bundle(directory, target, component=None):
    output = Path(directory).resolve()
    if output.exists() and any(output.iterdir()):
        raise ValueError("Use an empty bundle directory; never mix OS versions or architectures.")
    output.mkdir(parents=True, exist_ok=True)
    # Failed downloads never leave a partial bundle in the requested output.
    with tempfile.TemporaryDirectory(prefix=".icct-bundle-", dir=output.parent) as staging:
        dest = Path(staging)
        packages = component_packages(target, component)
        if target["family"] == "rhel":
            # dnf-plugins-core provides download; --alldeps includes already installed dependencies.
            run(["dnf", "--releasever=" + target["version"], "--forcearch=" + target["arch"],
                 "download", "--resolve", "--alldeps", "--destdir", dest, *packages])
        else:
            # Empty dpkg status makes apt include dependencies already installed on the build machine.
            cache = dest / "cache"
            (cache / "partial").mkdir(parents=True)
            status = dest / "empty-status"
            status.touch()
            run(
                [
                    "apt-get",
                    "-y",
                    "--download-only",
                    "-o",
                    "Dir::State::status=" + str(status),
                    "-o",
                    "Dir::Cache::archives=" + str(cache),
                    "install",
                    *packages,
                ]
            )
            for package in cache.glob("*.deb"):
                shutil.move(str(package), dest / package.name)
            shutil.rmtree(cache)
            status.unlink()
        suffix = "*.rpm" if target["family"] == "rhel" else "*.deb"
        files = {
            path.name: hashlib.sha256(path.read_bytes()).hexdigest()
            for path in sorted(dest.glob(suffix))
        }
        if not files:
            raise ValueError("Package manager produced no packages.")
        (dest / "bundle.json").write_text(
            json.dumps(
                dict(
                    format=1,
                    target=target,
                    component=component,
                    packages=packages,
                    files=files,
                ),
                indent=2,
            )
            + "\n"
        )
        verify_bundle(dest, target, component)
        for path in dest.iterdir():
            path.replace(output / path.name)
    print("Bundle built for exactly: " + json.dumps(target))


def repository_components(target):
    return [name for name, spec in MANIFEST['optional_components'].items()
            if spec['packages'][target['family']] and not spec.get('native_binary')]


def missing_packages(target, packages):
    """Ask the destination package database before requesting repository packages."""
    executable = shutil.which('rpm' if target['family'] == 'rhel' else 'dpkg-query')
    if not executable:
        return list(packages)
    missing = []
    for package in packages:
        command = ([executable, '-q', package] if target['family'] == 'rhel' else
                   [executable, '-W', '-f=${Status}', package])
        result = subprocess.run(command, capture_output=True, text=True)
        installed = result.returncode == 0 and (target['family'] == 'rhel' or
                                               result.stdout.strip() == 'install ok installed')
        if not installed:
            missing.append(package)
    return missing


def bundled_ssh_policy(target):
    return (target.get("id"), target.get("version"), target.get("arch")) == ("rhel", "9.4", "x86_64")


def runtime_packages(target, component=None, ssh_policy=False):
    """Avoid installing policy headers tied to a different SELinux policy update."""
    names = component_packages(target, component)
    if target["family"] == "rhel" and (not ssh_policy or bundled_ssh_policy(target)):
        return [name for name in names if name != "selinux-policy-devel"]
    return names


def unmanaged_runtime(target, component):
    binary = MANIFEST["optional_components"].get(component, {}).get("native_binary")
    if not binary or not Path(binary).exists():
        return False
    installed = subprocess.run(
        ["/usr/bin/rpm", "-q", *component_packages(target, component)],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    if installed.returncode:
        print(f"Existing {component} installation is managed outside RPM. Keeping its files.")
        return True
    return False


def resolve_rpms(files, names, target, preview=False):
    spec = importlib.util.spec_from_file_location(
        "icct_offline_rpm", Path(__file__).with_name("offline_rpm.py"))
    offline = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(offline)
    return offline.install_missing(files, sorted(set(names)), target, preview=preview)


def https_adapter():
    spec = importlib.util.spec_from_file_location(
        "icct_offline_https", Path(__file__).with_name("offline_https.py"))
    adapter = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(adapter)
    return adapter


def offline_profiles(target, bundle, components, ssh_policy=False, preview=False):
    """Resolve the complete selected RPM set against this host in one transaction."""
    files, names = {}, set()
    for component, directory in [(None, bundle), *components.items()]:
        paths = verify_bundle(directory, target, component)
        if unmanaged_runtime(target, component):
            continue
        names.update(runtime_packages(target, component, ssh_policy))
        for path in paths:
            previous = files.setdefault(path.name, path)
            if (previous != path and hashlib.sha256(previous.read_bytes()).digest()
                    != hashlib.sha256(path.read_bytes()).digest()):
                raise ValueError("Conflicting offline package copies: " + path.name)
    if "guacamole-strict" in components and "guacamole" in components:
        # The strict ELF needs libwebp.so.7 but its RPM does not declare it.
        # The distribution Guacamole profile supplies the verified provider.
        names.add("libwebp")
    if ssh_policy and bundled_ssh_policy(target):
        selected = https_adapter().select(Path(bundle).parent, target)
        if selected:
            verify_package_headers(selected, target, ["mod_ssl", "hostname", "sscg", "libpath_utils"])
            files.update({path.name: path for path in selected})
        names.update(["openssl", "mod_ssl"])
    print(f"Offline RPM profiles: base, {', '.join(components)} ({len(files)} distinct RPMs).", flush=True)
    return resolve_rpms(list(files.values()), names, target, preview=preview)


def install_packages(target, bundle, online=False, component=None, ssh_policy=False):
    if bundle and online:
        raise ValueError("--online cannot be combined with --bundle.")
    native_binary = MANIFEST["optional_components"].get(component, {}).get("native_binary")
    if native_binary and online:
        raise ValueError("Use the offline ICCT NMS RPM bundle for this component.")
    if bundle:
        files = (
            verify_bundle(bundle, target, component) if component else verify_bundle(bundle, target)
        )
        if target["family"] == "rhel":
            # Share the destination RPM database instead of requesting installation
            # of every dependency in the build machine's downloaded closure.
            if not unmanaged_runtime(target, component):
                resolve_rpms(files, runtime_packages(target, component, ssh_policy), target)
        else:
            # APT 2.6's --no-download breaks local-DEB dependency installation.
            # Empty sources AND lists leave only installed packages and verified local DEBs.
            with tempfile.TemporaryDirectory(prefix="icct-offline-apt-") as temporary:
                location = Path(temporary)
                os.chmod(location, 0o755)
                (location / "sources.list").touch()
                (location / "sources.list.d").mkdir()
                (location / "lists").mkdir()
                run(
                    [
                        "apt-get",
                        "-y",
                        "--no-remove",
                        "-o",
                        "Dir::Etc::sourcelist=" + str(location / "sources.list"),
                        "-o",
                        "Dir::Etc::sourceparts=" + str(location / "sources.list.d"),
                        "-o",
                        "Dir::State::lists=" + str(location / "lists"),
                        "-o",
                        "Dir::Cache::pkgcache=",
                        "-o",
                        "Dir::Cache::srcpkgcache=",
                        "install",
                        *files,
                    ],
                    env=dict(os.environ, DEBIAN_FRONTEND="noninteractive"),
                )
    elif online:
        packages = missing_packages(target, runtime_packages(target, component, ssh_policy))
        if not packages:
            print('Required packages already installed; reusing existing dependencies.')
            return
        if target["family"] == "rhel":
            run(["dnf", "-y", "install", *packages])
        else:
            run(["apt-get", "update"])
            run(
                [
                    "apt-get",
                    "-y",
                    "--no-remove",
                    "install",
                    *packages,
                ],
                env=dict(os.environ, DEBIAN_FRONTEND="noninteractive"),
            )
    else:
        raise ValueError(
            "Offline install requires --bundle, or use --no-packages after provisioning dependencies from approved media. Use --online explicitly for configured repositories."
        )


def write_unit(name, content):
    destination = Path("/etc/systemd/system") / name
    if destination.is_symlink():
        raise ValueError("Refusing service symlink: " + str(destination))
    changed = not destination.exists() or destination.read_text() != content
    if changed and destination.exists():
        backup = Path("/var/backups/icct-nms-install") / datetime.datetime.now().strftime(
            "%Y%m%dT%H%M%S%f"
        )
        backup.mkdir(parents=True, exist_ok=True)
        shutil.copy2(destination, backup / name)
    if changed:
        destination.write_text(content)
        destination.chmod(0o644)
    return changed


def check_cacti_lifecycle(root):
    if not (root / "cli/plugin_manage.php").is_file():
        raise ValueError(
            "Cacti CLI plugin_manage.php is missing. Use Cacti Plugin Management for installation."
        )


def preflight(root):
    php = shutil.which("php")
    if not php:
        raise ValueError(
            "PHP CLI is missing. Install it from the matching offline bundle."
        )
    code = """
try {
    require $argv[2];
    $issues = icct_nms_php_requirement_issues();
    if (!$issues) {
        require $argv[1] . '/include/cli_check.php';
        $issues = icct_nms_cacti_requirement_issues();
    }
    if ($issues) {
        throw new RuntimeException(implode(' ', $issues));
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
"""
    run([php, "-r", code, root, PLUGIN / "installation/services/runtime.php"])
    return php


def configure_selinux_writable(paths, context="httpd_sys_rw_content_t"):
    getenforce = shutil.which("getenforce")
    if not getenforce:
        return
    state = subprocess.check_output([getenforce], text=True).strip()
    if state not in ("Enforcing", "Permissive"):
        return
    semanage = shutil.which("semanage")
    restorecon = shutil.which("restorecon")
    if not semanage or not restorecon:
        raise ValueError(
            "SELinux tools are required: install policycoreutils-python-utils before service setup."
        )
    rules = subprocess.check_output([semanage, "fcontext", "-l", "-C"], text=True)
    for path in paths:
        matchpathcon = shutil.which("matchpathcon")
        if matchpathcon:
            expected = subprocess.check_output([matchpathcon, "-n", str(path)], text=True).strip()
            if ":" + context + ":" in expected:
                run([restorecon, "-RF", path])
                continue
        pattern = re.escape(str(path)) + "(/.*)?"
        existing = any(line.split() and line.split()[0] == pattern for line in rules.splitlines())
        run(
            [
                semanage,
                "fcontext",
                "-m" if existing else "-a",
                "-t",
                context,
                pattern,
            ]
        )
        run([restorecon, "-RF", path])


def configure_peer_discovery(target):
    """Persist Avahi startup and its dedicated HTTPD SELinux permission on RHEL."""
    if target["family"] == "rhel":
        run(["bash", PLUGIN / "shared/deployment/configure_peer_discovery_rhel.sh"])


def writable_paths(root):
    """Resolve the packaged Cacti resource link and validate plugin-owned children."""
    resource = root / "resource"
    if not resource.is_dir():
        raise ValueError("Cacti resource directory is missing or its symlink is broken: " + str(resource))
    destinations = [
        (PLUGIN.resolve(strict=True), Path("protocols/snmp/mibs/storage")),
        (PLUGIN.resolve(strict=True), Path("shared/assets/images/device-types/uploads")),
        (resource.resolve(strict=True), Path("snmp_queries/icct_nms")),
    ]
    writable = []
    for anchor, relative in destinations:
        path = anchor
        for part in relative.parts:
            path = path / part
            if path.is_symlink():
                raise ValueError("Refusing writable directory symlink: " + str(path))
            if path.exists() and not path.is_dir():
                raise ValueError("Writable directory path is not a directory: " + str(path))
        writable.append(path)
    return writable


def refresh_local_exporter():
    """Upgrade a configured optional exporter without enabling or retargeting it."""
    unit = Path('/etc/systemd/system/icct-nms-local-exporter.service')
    settings = Path('/etc/sysconfig/icct-nms-local-exporter')
    if not unit.exists():
        return False
    if not settings.is_file():
        print('Local exporter uses legacy/custom settings. Configure /etc/sysconfig/icct-nms-local-exporter before updating it; see protocols/netflow/README.md.', flush=True)
        return False
    helper = Path('/usr/local/libexec/icct-nms-local-exporter.sh')
    if helper.is_symlink():
        raise ValueError('Refusing local exporter helper symlink.')
    source = PLUGIN / 'protocols/netflow/rhel'
    content = (source / 'local_exporter.sh').read_text()
    changed = not helper.exists() or helper.read_text() != content
    if changed:
        if helper.exists():
            backup = Path('/var/backups/icct-nms-install') / datetime.datetime.now().strftime('%Y%m%dT%H%M%S%f')
            backup.mkdir(parents=True, exist_ok=True)
            shutil.copy2(helper, backup / helper.name)
        helper.parent.mkdir(parents=True, exist_ok=True)
        helper.write_text(content)
        helper.chmod(0o755)
    unit_changed = write_unit(unit.name, (source / unit.name).read_text())
    if shutil.which('restorecon'):
        run(['restorecon', helper, unit])
    return changed or unit_changed


WORKER_SCRIPTS = {
    "icct-nms-diagnostics.service": "inventory/diagnostics/cli/diagnostic_listener.php",
    "icct-nms-discovery.service": "inventory/discovery/cli/discovery_worker.php",
    "icct-nms-location.service": "dashboard/location/cli/location_worker.php",
    "icct-nms-netflow.service": "protocols/netflow/cli/netflow_worker.php",
}


def worker_unit(name, content):
    """Let the existing changed-unit restart path pick up updated long-running PHP loops."""
    if name not in WORKER_SCRIPTS:
        return content
    digest = hashlib.sha256()
    for source in ("shared/services/bootstrap.php", WORKER_SCRIPTS[name]):
        digest.update(hashlib.sha256((PLUGIN / source).read_bytes()).digest())
    return "# ICCT worker SHA256 " + digest.hexdigest() + "\n" + content


def worker_state(name):
    result = subprocess.run(
        ["systemctl", "show", "--property=ActiveState", "--property=SubState",
         "--property=Result", "--property=NRestarts", "--property=MainPID", "--", name],
        capture_output=True, text=True, timeout=5,
    )
    if result.returncode:
        return {}
    return dict(line.split("=", 1) for line in result.stdout.splitlines() if "=" in line)


def wait_for_workers(names, timeout=30, stable_seconds=7, interval=1):
    """Type=simple can briefly be active before PHP exits; reject restart loops."""
    names = list(names)
    deadline = time.monotonic() + timeout
    observed = {}
    states = {}
    while True:
        now = time.monotonic()
        ready = set()
        for name in names:
            state = states[name] = worker_state(name)
            signature = (state.get("MainPID"), state.get("NRestarts"))
            if (state.get("ActiveState") != "active" or state.get("SubState") != "running"
                    or state.get("MainPID", "0") in ("", "0") or state.get("Result") != "success"):
                observed.pop(name, None)
                continue
            if name not in observed or observed[name][0] != signature:
                observed[name] = (signature, now)
            if now - observed[name][1] >= stable_seconds:
                ready.add(name)
        if ready == set(names):
            return
        if time.monotonic() >= deadline:
            failed = [name for name in names if name not in ready]
            for name in failed:
                print("Worker did not stabilize: " + name + " " + json.dumps(states[name]), flush=True)
                print("Inspect: sudo journalctl -u " + name + " -n 80 --no-pager", flush=True)
            raise ValueError("Workers did not remain active: " + ", ".join(failed))
        time.sleep(interval)


def services(root, user, group):
    php = shutil.which("php")
    if not php or not shutil.which("systemctl"):
        raise ValueError("PHP CLI and systemd are required for automatic service setup.")
    account = pwd.getpwnam(user)
    group_id = grp.getgrnam(group).gr_gid
    if account.pw_uid == 0:
        raise ValueError("Worker account must not be root.")
    writable = writable_paths(root)
    for path in writable:
        path.mkdir(parents=True, exist_ok=True)
        os.chown(path, account.pw_uid, group_id)
        path.chmod(0o750)
    configure_selinux_writable(writable)
    log = (root / "log").resolve()
    state = Path("/var/lib/icct-nms/netflow")
    state.mkdir(parents=True, exist_ok=True)
    os.chown(state, account.pw_uid, group_id)
    state.chmod(0o700)
    sources = {
        "icct-nms-chat.service": "chat/deployment/icct-nms-chat.service",
        "icct-nms-diagnostics.service": "shared/deployment/icct-nms-diagnostics.service",
        "icct-nms-discovery.service": "inventory/discovery/deploy/icct-nms-discovery.service",
        "icct-nms-location.service": "inventory/discovery/deploy/icct-nms-location.service",
        "icct-nms-netflow.service": "protocols/netflow/rhel/icct-nms-netflow.service.in",
    }
    changed = {}
    for name, source in sources.items():
        content = (PLUGIN / source).read_text().replace("/var/www/html/cacti", str(root))
        content = content.replace("User=apache", "User=" + user).replace(
            "Group=apache", "Group=" + group
        )
        content = (
            content.replace("/usr/bin/php", php)
            .replace("@PLUGIN_ROOT@", str(PLUGIN))
            .replace("@CACTI_LOG@", str(log))
        )
        if "SupplementaryGroups=dialout" in content:
            try:
                grp.getgrnam("dialout")
            except KeyError:
                raise ValueError(
                    "The dialout group is missing. Provision serial-device permissions before installing GNSS services."
                )
        changed[name] = write_unit(name, worker_unit(name, content))
    exporter_changed = refresh_local_exporter()
    run(["systemctl", "daemon-reload"])
    for name, updated in changed.items():
        run(["systemctl", "enable", name])
        # A changed unit needs one restart, not a start followed by a restart.
        run(["systemctl", "restart" if updated else "start", name])
    wait_for_workers(changed)
    if exporter_changed and subprocess.run(
        ['systemctl', 'is-active', '--quiet', 'icct-nms-local-exporter.service'],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    ).returncode == 0:
        run(['systemctl', 'restart', 'icct-nms-local-exporter.service'])
    if shutil.which("restorecon"):
        run(
            [
                "restorecon",
                "-R",
                PLUGIN / "installation",
                PLUGIN / "protocols/snmp/mibs/storage",
                PLUGIN / "shared/assets/images/device-types/uploads",
            ]
        )


def receiver_services(root, user, group, target, authorization=None, listener=None, no_packages=False):
    """Start receivers before unrelated collectors; preserve the collector's authorization."""
    php = shutil.which("php")
    env = dict(os.environ, WEB_USER=user, WEB_GROUP=group, PHP_BINARY=php,
               ICCT_WEB_USER=user, ICCT_WEB_GROUP=group)
    if no_packages:
        env['ICCT_SKIP_PACKAGE_MEDIA'] = '1'
    run(["bash", PLUGIN / "protocols/syslog/rhel/install_syslog_rhel.sh", root], env=env)
    saved_auth = Path("/etc/icct-nms/traps/authorized-senders")
    saved_listener = Path("/etc/icct-nms/traps/listener")
    if not authorization and saved_auth.is_file() and saved_listener.is_file():
        listener = saved_listener.read_text().strip()
        authorization = validate_trap_settings(saved_auth, listener, target)
    if authorization:
        run(["bash", PLUGIN / "protocols/snmp/traps/rhel/install_traps_rhel.sh",
             root, authorization, listener], env=env)
    else:
        units = ["icct-nms-trap-receiver.service", "icct-nms-trap-worker.service"]
        if all((Path("/etc/systemd/system") / unit).is_file() for unit in units):
            run(["systemctl", "enable", "--now", *units])
            run(["systemctl", "restart", *units])
            run(["systemctl", "is-active", *units])
        else:
            print("SNMP traps need this collector's authorized senders and listener. "
                  "Provide --trap-auth-file and --trap-listener once; future upgrades reuse them.")


def validate_trap_settings(authorization, listener, target):
    if target["family"] not in ("rhel", "debian") or not authorization or not listener:
        raise ValueError("Trap setup requires both --trap-auth-file and --trap-listener.")
    endpoints = set()
    for spec in listener.split(","):
        address = re.fullmatch(r"udp:([0-9.]+):([0-9]+)", spec)
        family = 4
        if not address:
            address = re.fullmatch(r"udp6:\[([0-9a-fA-F:]+)\]:([0-9]+)", spec)
            family = 6
        if not address or ipaddress.ip_address(address[1]).version != family or not 1 <= int(address[2]) <= 65535:
            raise ValueError("Use an explicit UDP IP address and port for each trap listener.")
        endpoint = (ipaddress.ip_address(address[1]), int(address[2]))
        if endpoint in endpoints:
            raise ValueError("Duplicate trap listener.")
        endpoints.add(endpoint)
    path = Path(authorization).resolve(strict=True)
    if not path.is_file():
        raise ValueError("Use a local trap authorization file.")
    content = path.read_text()
    if not re.search(r"^\s*auth(?:Community|User)[ \t]+\S", content, re.I | re.M) or re.search(
        r"^\s*(?:disableAuthorization|include|traphandle|forward|agentAddress|logOption|format|outputOption)",
        content, re.I | re.M,
    ):
        raise ValueError("Use explicit authCommunity or authUser entries in a dedicated receiver authorization file.")
    return path


def ssh_adapter():
    spec = importlib.util.spec_from_file_location(
        "icct_ssh_configuration", PLUGIN / "protocols/ssh/configure.py"
    )
    adapter = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(adapter)
    return adapter


def validate_ssh_settings(origin, service_user, state_directory, guacd_port):
    ssh_adapter().validate_settings(origin, service_user, state_directory, guacd_port)


def ssh_bundle(bundles):
    matches = [
        directory
        for directory in bundles
        if json.loads((Path(directory) / "native.json").read_text()).get("component")
        == "guacamole-strict"
    ]
    if len(matches) != 1:
        raise ValueError(
            "SSH setup requires exactly one verified guacamole-strict --native-bundle."
        )
    return matches[0]


def configure_ssh(root, user, group, origin, bundles, service_user, state_directory, guacd_port):
    # All dependencies are local; configure.py verifies installed bytes before starting either service.
    run(
        [
            sys.executable,
            PLUGIN / "protocols/ssh/configure.py",
            "--cacti-path",
            root,
            "--origin",
            origin,
            "--web-user",
            user,
            "--web-group",
            group,
            "--poller-id",
            str(poller_id(root, user)),
            "--native-bundle",
            ssh_bundle(bundles),
            "--service-user",
            service_user,
            "--state-directory",
            state_directory,
            "--guacd-port",
            str(guacd_port),
        ]
    )


def poller_id(root, user=None):
    code = 'require $argv[1]."/include/cli_check.php";echo (int)$config["poller_id"];'
    command = [shutil.which("php"), "-r", code, str(root)]
    if user:
        command = ["runuser", "-u", user, "--", *command]
    value = subprocess.check_output(command, text=True).strip()
    if not value.isdigit() or int(value) < 1:
        raise ValueError("Cannot identify the native Cacti collector ID.")
    return int(value)


def main():
    check_python_runtime()
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["plan", "install", "bundle"])
    parser.add_argument("--cacti-root", default=str(PLUGIN.parents[1]))
    parser.add_argument(
        "--bundle",
        help="Offline bundle directory (input for install, output for bundle)",
    )
    parser.add_argument(
        "--web-user",
        help="Existing PHP/collector account; defaults apache on RHEL, www-data on Debian",
    )
    parser.add_argument("--web-group")
    parser.add_argument(
        "--ssh-origin",
        help="Explicit browser HTTPS origin; configure the offline strict SSH broker",
    )
    parser.add_argument("--ssh-service-user", default="icct-nms-ssh")
    parser.add_argument("--ssh-state-directory", default="/var/lib/icct-nms-ssh")
    parser.add_argument("--ssh-guacd-port", type=int, default=4823)
    parser.add_argument("--trap-auth-file", help="Local Net-SNMP authorization file for trap setup")
    parser.add_argument("--trap-listener", help="Comma-separated UDP listeners, for example udp:127.0.0.1:162")
    parser.add_argument(
        "--all-components",
        action="store_true",
        help="Install all available protocol dependency profiles",
    )
    parser.add_argument(
        "--component-bundle",
        action="append",
        default=[],
        help="Offline optional dependency bundle; may be repeated",
    )
    parser.add_argument(
        "--native-bundle",
        action="append",
        default=[],
        help="Verified native dependency bundle; may be repeated",
    )
    parser.add_argument(
        "--component",
        choices=list(MANIFEST["optional_components"]),
        help="Install or bundle one optional dependency only; no plugin or service configuration",
    )
    parser.add_argument(
        "--application-only",
        action="store_true",
        help="Install application pages/schema only; leave OS packages and services managed externally",
    )
    parser.add_argument(
        "--online",
        action="store_true",
        help="Explicitly allow installing packages from configured repositories",
    )
    parser.add_argument(
        "--no-packages",
        action="store_true",
        help="Use packages already provisioned by the administrator",
    )
    args = parser.parse_args()
    if args.ssh_origin:
        if args.application_only or args.component:
            parser.error("SSH setup requires full service setup.")
        validate_ssh_settings(
            args.ssh_origin,
            args.ssh_service_user,
            args.ssh_state_directory,
            args.ssh_guacd_port,
        )
        ssh_bundle(args.native_bundle)
    if args.component and (args.native_bundle or args.component_bundle):
        parser.error("--component cannot be combined with additional bundles.")
    if args.application_only and (
        args.bundle
        or args.online
        or args.no_packages
        or args.native_bundle
        or args.component_bundle
        or args.all_components
    ):
        parser.error("--application-only cannot be combined with package options.")
    if args.online and (args.bundle or args.no_packages):
        parser.error("--online cannot be combined with --bundle or --no-packages.")
    if args.all_components and (args.no_packages or args.component):
        parser.error("--all-components cannot be combined with --component or --no-packages.")
    if args.no_packages and args.component_bundle:
        parser.error("--no-packages cannot install component packages.")
    target = os_info()
    trap_auth = None
    if args.trap_auth_file or args.trap_listener:
        if args.action == "bundle" or args.application_only or args.component:
            parser.error("Trap setup requires full service setup.")
        trap_auth = validate_trap_settings(args.trap_auth_file, args.trap_listener, target)
    if args.action == "bundle":
        if os.geteuid() != 0:
            raise ValueError("Run bundle as root on the matching build system.")
        if not args.bundle:
            raise ValueError("bundle requires --bundle OUTPUT_DIRECTORY")
        (
            download_bundle(args.bundle, target, args.component)
            if args.component
            else download_bundle(args.bundle, target)
        )
        return
    root = validate_root(args.cacti_root)
    user = args.web_user or ("apache" if target["family"] == "rhel" else "www-data")
    group = args.web_group or user
    if not re.fullmatch(r"[a-z_][a-z0-9_-]*", user) or not re.fullmatch(
        r"[a-z_][a-z0-9_-]*", group
    ):
        raise ValueError("Invalid service user/group.")
    component_bundles = {}
    for directory in args.component_bundle:
        component = verify_component_bundle(directory, target)
        if component in component_bundles:
            raise ValueError("Duplicate component bundle.")
        component_bundles[component] = directory
    selected_components = list(component_bundles)
    if args.all_components:
        selected_components = repository_components(target) if args.online else [
            name
            for name, spec in MANIFEST["optional_components"].items()
            if spec["packages"][target["family"]]
        ]
        if not args.online and set(selected_components) - set(component_bundles):
            raise ValueError(
                "Offline --all-components requires bundles for: "
                + ", ".join(sorted(set(selected_components) - set(component_bundles)))
            )
    plan = dict(
        target=target,
        cacti=str(root),
        user=user,
        group=group,
        packages=component_packages(target, args.component),
        component=args.component,
        native_bundles=args.native_bundle,
        component_bundles=component_bundles,
        selected_components=selected_components,
        offline=not args.online,
        pending=MANIFEST["pending_features"],
        ssh_origin=args.ssh_origin,
        ssh_guacd_port=args.ssh_guacd_port if args.ssh_origin else None,
        trap_listener=args.trap_listener,
        additional=[
            "Strict SSH/HTTPS setup",
            "Pathchar binary from an approved source",
            "Device credentials and protocol assignments",
            "Exporter/firewall configuration",
        ],
    )
    if args.action == "plan":
        for directory in args.native_bundle:
            subprocess.run(
                [
                    sys.executable,
                    str(PLUGIN / "installation/cli/native.py"),
                    "verify",
                    "--bundle",
                    directory,
                ],
                check=True,
                stdout=subprocess.DEVNULL,
            )
        if args.bundle:
            verify_bundle(args.bundle, target, args.component)
        print(json.dumps(plan, indent=2))
        return
    if os.geteuid() != 0:
        raise ValueError("Run install/bundle as root; plan is read-only and needs no privileges.")
    if args.component:
        if args.application_only or args.no_packages:
            raise ValueError("--component requires --online or --bundle.")
        install_packages(target, args.bundle, args.online, args.component)
        print(
            "Dependency installed. Application integration and service configuration are separate."
        )
        return
    for directory in args.native_bundle:
        run(
            [
                sys.executable,
                PLUGIN / "installation/cli/native.py",
                "verify",
                "--bundle",
                directory,
            ]
        )
    check_cacti_lifecycle(root)
    if not args.application_only and not args.no_packages:
        if args.ssh_origin and bundled_ssh_policy(target):
            ssh_adapter().verified_policy(PLUGIN)
        if args.bundle and target["family"] == "rhel" and component_bundles:
            offline_profiles(target, args.bundle, component_bundles, ssh_policy=bool(args.ssh_origin))
            if args.ssh_origin and bundled_ssh_policy(target):
                https_adapter().configure(args.ssh_origin)
        else:
            install_packages(target, args.bundle, args.online, ssh_policy=bool(args.ssh_origin))
            for component in selected_components:
                directory = component_bundles.get(component)
                install_packages(target, directory, online=directory is None and args.online,
                                 component=component)
    elif args.bundle:
        raise ValueError("--no-packages cannot be combined with --bundle.")
    # Use native Cacti lifecycle APIs; never grant all user realms or create core devices.
    php = preflight(root)
    run([php, root / "cli/plugin_manage.php", "--plugin=icct_nms", "--install"])
    run([php, root / "cli/plugin_manage.php", "--plugin=icct_nms", "--enable"])
    run([php, PLUGIN / "installation/cli/ups_core.php"])
    run([php, PLUGIN / "installation/cli/cisco_core.php", "--optional"])
    run([php, PLUGIN / "installation/cli/check_protocol_templates.php"])
    if args.application_only:
        print(
            "Application pages/schema installed through native Cacti. OS packages and services were not changed."
        )
        return
    for directory in args.native_bundle:
        run(
            [
                sys.executable,
                PLUGIN / "installation/cli/native.py",
                "install",
                "--bundle",
                directory,
                "--web-group",
                group,
            ]
        )
    receiver_services(root, user, group, target, trap_auth, args.trap_listener, args.no_packages)
    # Full releases provision the runner before unrelated collectors can fail.
    if target["family"] == "rhel" and os.environ.get("ICCT_DEFER_RUNNER_TO_FULL_INSTALLER") == "1":
        runner = [sys.executable, PLUGIN / "installation/cli/package_runner.py", "provision",
                  "--cacti-root", root, "--web-user", user, "--web-group", group]
        if args.bundle:
            runner.extend(["--media", Path(args.bundle).parent])
            # Keep the administrator's settings for subsequent Cacti Enable jobs.
            if args.ssh_origin and bundled_ssh_policy(target):
                runner.extend(["--prepare-enable", "--ssh-origin", args.ssh_origin,
                               "--ssh-service-user", args.ssh_service_user,
                               "--ssh-state-directory", args.ssh_state_directory,
                               "--ssh-guacd-port", str(args.ssh_guacd_port)])
        if args.no_packages:
            runner.append("--no-packages")
        run(runner)
    if target["family"] == "rhel":
        # Only the collector account gets this fixed read command; no daemon or clock edits.
        run([sys.executable, PLUGIN / "installation/cli/ntp_access.py", "install", "--user", user])
    configure_peer_discovery(target)
    try:
        services(root, user, group)
        if args.ssh_origin:
            configure_ssh(
                root,
                user,
                group,
                args.ssh_origin,
                args.native_bundle,
                args.ssh_service_user,
                args.ssh_state_directory,
                args.ssh_guacd_port,
            )
            if args.bundle and bundled_ssh_policy(target):
                print(https_adapter().check_access(args.ssh_origin, repair=True), flush=True)
    except (ValueError, OSError, subprocess.SubprocessError):
        # Publish measured readiness even if one worker fails to stabilize.
        # Do not mask the original failure with a secondary inventory failure.
        try:
            run([php, PLUGIN / "installation/cli/check.php", "--save"])
        except (ValueError, OSError, subprocess.SubprocessError) as error:
            print("Could not save installation checks: " + str(error), file=sys.stderr)
        raise
    run([php, PLUGIN / "installation/cli/check.php", "--save"])
    print(
        "Selected packages and common services installed and checked. Open Settings > Installation Checks for feature readiness and remaining configuration."
    )


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, OSError, subprocess.CalledProcessError) as error:
        print("Setup stopped: " + str(error), file=sys.stderr)
        sys.exit(1)

