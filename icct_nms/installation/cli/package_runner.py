#!/usr/bin/env python3
"""Run fixed, offline RPM operations requested by the local Cacti administrator."""

import argparse
import fcntl
import hashlib
import grp
import json
import logging
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import time

from setup import (
    MANIFEST, check_python_runtime, component_packages, configure_selinux_writable,
    os_info, run, validate_root, verify_bundle, write_unit,
)
import native
import activation
import setup
import host_platform

STATE = Path("/var/lib/icct-nms-package-runner")
UNIT = "icct-nms-package-runner"
SYSLOG_UNIT = "icct-nms-syslog-port"
SYSLOG_SCRIPTS = STATE / "runner/syslog"
LOGGER = logging.getLogger(UNIT)
REMOVAL_IMPACTS = {
    "traceroute": "Traceroute UDP, ICMP and TCP tools",
    "iperf3": "iPerf bandwidth tests",
    "netperf": "Netperf throughput tests",
    "python3-websockets": "Python applications that use the WebSocket library",
    "chrony": "Chrony clock synchronization and local NTP statistics",
    "tacacs": "The local TACACS+ server supplied by this RPM",
    "guacd": "The distribution Guacamole daemon supplied by this RPM",
    "icct-nms-pathchar": "Pathchar path capacity diagnostics",
    "icct-nms-guacamole-strict": "The strict-auth SSH daemon",
    "lftp": "FTP and LFTP client commands",
    "tftp": "TFTP client commands",
    "openssh-clients": "OpenSSH ssh, scp and sftp client commands",
}
NATIVE_EXECUTABLES = {"pathchar": "sbin/pchar", "guacamole-strict": "sbin/guacd"}



def write_json(path, data, mode=0o600):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False, mode="w") as stream:
        staged = Path(stream.name)
        try:
            os.fchmod(stream.fileno(), mode)
            json.dump(data, stream)
            stream.flush()
            os.fsync(stream.fileno())
            staged.replace(path)
        finally:
            staged.unlink(missing_ok=True)


def profiles(target):
    return {"base": component_packages(target), **{
        name: component_packages(target, name)
        for name, spec in MANIFEST["optional_components"].items() if spec['packages'][target['family']]
    }}


def bundle_path(media, profile):
    return media / ("packages" if profile == "base" else "components/" + profile)


def verified_media(media, target, profile):
    return verify_bundle(bundle_path(media, profile), target, None if profile == "base" else profile)


def native_media(media, target, component):
    data = native.verify_bundle(media / "native" / component, target)
    if data["component"] != component:
        raise ValueError("Native bundle does not match its directory.")
    return data


def media_profiles(media, target):
    """Absent optional bundles are distinct from present but invalid bundles."""
    return [profile for profile in profiles(target)
            if bundle_path(media, profile).exists() or bundle_path(media, profile).is_symlink()]


def verify_available_media(media, target):
    available = media_profiles(media, target)
    if 'base' not in available:
        raise ValueError('Matching base package media is required.')
    for profile in available:
        verified_media(media, target, profile)
    for component in NATIVE_EXECUTABLES:
        if (media / 'native' / component).exists() or (media / 'native' / component).is_symlink():
            native_media(media, target, component)
    return available


def acquire_runner_lock(lock, timeout=0):
    if not 0 <= timeout <= 900:
        raise ValueError('Runner lock timeout must be between 0 and 900 seconds.')
    deadline = time.monotonic() + timeout
    while True:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return True
        except BlockingIOError:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                return False
            time.sleep(min(0.2, remaining))


def require_root_path(paths):
    """Never turn previously writable bytes into privileged RPMs or scripts."""
    for path in paths:
        info = path.lstat()
        if (info.st_uid != 0 or info.st_mode & 0o022
                or not (stat.S_ISREG(info.st_mode) or stat.S_ISDIR(info.st_mode))):
            raise ValueError("Offline media must be on a root-owned path without symlinks or non-root writes: " + str(path))


def require_private_media(media):
    """The privileged runner must only consume bundled media controlled by root."""
    require_root_path([*media.parents, media, *media.rglob("*")])
    if media.stat().st_mode & 0o077:
        raise ValueError("Offline media directory must be private to root: " + str(media))


def select_runner_media(config, target):
    """Recover a legacy catalog pointer, using only already trusted local media.

    Prefer the exact platform subdirectory over a catalog's different default.
    A root-owned read-only catalog may be made private, but never chmod/chown
    previously non-root-writable content into trusted media.
    """
    configured = config.get("media")
    catalog = Path(configured) if configured else (
        Path(config["root"]) / "plugins/icct_nms/installation/bundles/media")
    if not catalog.is_absolute():
        raise ValueError("Offline media must be an absolute administrator-controlled path.")
    if not catalog.exists() and not catalog.is_symlink():
        if configured:
            raise ValueError("Configured offline media is missing: " + str(catalog))
        return None
    require_root_path([*catalog.parents, catalog])
    for candidate in (catalog / host_platform.target_key(target), catalog):
        manifest = candidate / "packages/bundle.json"
        if not manifest.exists() and not manifest.is_symlink():
            continue
        require_root_path([*manifest.parents, manifest])
        if json.loads(manifest.read_text()).get("target") != target:
            continue
        require_root_path([*candidate.parents, candidate, *candidate.rglob("*")])
        migrated = str(candidate) != configured
        public = bool(candidate.stat().st_mode & 0o077)
        if migrated or public:
            verify_available_media(candidate, target)
            if config.get("full_activation"):
                setup.https_adapter().files(candidate, target)
        if public:
            candidate.chmod(0o700)
        require_private_media(candidate)
        if migrated:
            updated = dict(config, media=str(candidate))
            write_json(STATE / "config.json", updated)
            config.update(updated)
        return candidate
    raise ValueError("No matching verified offline media for " + host_platform.target_key(target) +
                     " in " + str(catalog))


def strict_runtime_verified(binary):
    """Check the receipt adjacent to the service-selected daemon, never another installation."""
    try:
        prefix = Path(binary).resolve(strict=True).parents[1]
        receipt = prefix / "icct-verified.json"
        info = receipt.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            return False
        data = json.loads(receipt.read_text())
        profile = native.PROFILES["guacamole-strict"]
        if (data.get("component") != "guacamole-strict"
                or data.get("source_sha256") != profile["sha256"]
                or data.get("patch_sha256") != profile["patch_sha256"]
                or not {"sbin/guacd", "lib/libguac-client-ssh.so"}.issubset(data.get("files", {}))
                or (prefix / "sbin/guacd").resolve(strict=True) != Path(binary).resolve(strict=True)):
            return False
        for name, details in data["files"].items():
            relative = Path(name)
            if relative.is_absolute() or ".." in relative.parts or "\\" in name:
                return False
            path = prefix / relative
            info = path.lstat()
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022
                    or native.digest(path) != details["sha256"]):
                return False
        return True
    except (OSError, ValueError, KeyError, TypeError):
        return False


def external_installations(target, installed):
    result = {}
    for component in NATIVE_EXECUTABLES:
        packages = component_packages(target, component)
        if not packages or packages[0] in installed:
            continue
        spec = MANIFEST["optional_components"][component]
        available = False
        if "runtime_service" in spec:
            systemctl = shutil.which("systemctl")
            if systemctl:
                try:
                    output = subprocess.check_output(
                        [systemctl, "show", "--property=ExecStart", "--value", "--", spec["runtime_service"]],
                        text=True, stderr=subprocess.DEVNULL, timeout=2,
                    )
                    match = re.match(r"^\{ path=([^;]+) ;", output.strip())
                    available = bool(match and strict_runtime_verified(match.group(1).strip()))
                except (OSError, subprocess.SubprocessError):
                    available = False
        elif "runtime_feature" in spec and "runtime_binary" in spec:
            names = MANIFEST["features"][spec["runtime_feature"]]["binaries"][spec["runtime_binary"]]
            # Discovery uses this process's executable search path. No alternate installation directories.
            available = any(shutil.which(name) for name in names if not Path(name).is_absolute())
        if available:
            result[packages[0]] = "Installed outside RPM"
    return result


def activation_settings(args, target, previous=None):
    """Only an administrator can opt a runner into service and firewall setup."""
    if previous is not None:
        return {k: previous[k] for k in ("full_activation", "ssh") if k in previous}
    if not getattr(args, "prepare_enable", False):
        return {}
    origin = args.ssh_origin
    if setup.bundled_ssh_policy(target) and (not origin or origin == "auto"):
        origin = setup.https_adapter().auto_origin()
    settings = {"full_activation": True}
    if origin:
        setup.validate_ssh_settings(origin, args.ssh_service_user,
                                    args.ssh_state_directory, args.ssh_guacd_port)
        if setup.bundled_ssh_policy(target):
            adapter = setup.https_adapter()
            host, _, _ = adapter.endpoint(origin)
            adapter.local_interface(host)
        settings["ssh"] = dict(origin=origin, service_user=args.ssh_service_user,
                               state_directory=args.ssh_state_directory, guacd_port=args.ssh_guacd_port)
    return settings


def provision(args, target):
    root = validate_root(args.cacti_root)
    account = pwd.getpwnam(args.web_user)
    uid = account.pw_uid
    gid = grp.getgrnam(args.web_group).gr_gid if args.web_group else account.pw_gid
    if uid == 0:
        raise ValueError("Use the existing unprivileged PHP service account.")
    bundled = root / "plugins/icct_nms/installation/bundles/media"
    location = Path(args.media).absolute() if args.media else bundled
    # Both a single-target release and the main ZIP's multi-target catalog are valid.
    source = host_platform.matching_media(location, target) if not args.syslog_only else None
    # Explicit media is always verified and copied to the runner's private state.
    # This also permits a durable snapshot before changing plugin folder modes.
    use_bundled = not args.media and source == bundled
    # Receiver setup also runs on air-gapped hosts without RPM bundles.
    # Preserve the verified package media on upgrades of full installations.
    syslog_only = args.syslog_only or (args.no_packages and not args.media and source is None)
    if source is None and not syslog_only:
        raise ValueError("No matching offline media for this OS release and architecture in " + str(location))
    settings = activation_settings(args, target) if not syslog_only else {}
    if syslog_only:
        previous = STATE / "config.json"
        saved = json.loads(previous.read_text()) if previous.exists() else {}
        media = Path(saved["media"]) if saved.get("media") else None
        settings = activation_settings(args, target, saved)
    elif use_bundled:
        require_private_media(bundled)
        media = bundled
    else:
        source = source.resolve(strict=True)
        media = Path(tempfile.mkdtemp(prefix="media-", dir=STATE))
    try:
        if not syslog_only:
            available = media_profiles(source, target)
            if 'base' not in available:
                raise ValueError('Matching base package media is required.')
            for profile in available:
                print("Checking offline profile " + profile, flush=True)
                files = verified_media(source, target, profile)
                if not use_bundled:
                    destination = bundle_path(media, profile)
                    destination.mkdir(parents=True)
                    shutil.copyfile(bundle_path(source, profile) / "bundle.json", destination / "bundle.json")
                    for file in files:
                        shutil.copyfile(file, destination / file.name)
                    verified_media(media, target, profile)
            if not use_bundled and (source / "https").is_dir():
                (media / "https").mkdir()
                for path in setup.https_adapter().files(source, target):
                    shutil.copyfile(path, media / "https" / path.name)
                setup.https_adapter().files(media, target)
            for component in NATIVE_EXECUTABLES:
                original = source / "native" / component
                if original.exists() or original.is_symlink():
                    data = native_media(source, target, component)
                    if not use_bundled:
                        destination = media / "native" / component
                        for name in ["native.json", *("payload/" + name for name in data["files"])]:
                            output = destination / name
                            output.parent.mkdir(parents=True, exist_ok=True)
                            shutil.copyfile(original / name, output)
                        native_media(media, target, component)
        prerequisites = []
        if getattr(args, "prepare_enable", False):
            # Cacti runs its PHP requirements check before accepting Enable.
            required = [name for name in component_packages(target) if name.startswith("php-")]
            prerequisites.extend(set(required) - set(installed_packages(required)))
        if not shutil.which("setfacl"):
            prerequisites.append("acl")
        if shutil.which("getenforce") and not shutil.which("semanage"):
            prerequisites.append("policycoreutils-python-utils")
        if prerequisites:
            if args.no_packages or syslog_only:
                raise ValueError("Install the runner prerequisites from approved RHEL media first: " +
                                 ", ".join(prerequisites))
            files = verified_media(media, target, "base")
            apply_transaction("install", prerequisites, files, target, lambda *lines: print(*lines))

        request_dir = STATE / "requests"
        request_dir.mkdir(exist_ok=True)
        os.chown(request_dir, 0, 0)
        request_dir.chmod(0o730)
        # Limit submission to the PHP account even when it shares a group.
        run(["/usr/bin/setfacl", "-m", "u:" + args.web_user + ":rwx,g::---", request_dir])
        configure_selinux_writable([request_dir])
        public = STATE / "public"
        public.mkdir(exist_ok=True, mode=0o755)
        if public.is_symlink() or public.stat().st_uid or public.stat().st_mode & 0o022:
            raise ValueError("Unsafe runner status directory.")
        public.chmod(0o755)
        if getattr(args, "prepare_enable", False):
            configure_selinux_writable([public], context="httpd_sys_content_t")
        program = STATE / "runner/installation"
        (program / "cli").mkdir(parents=True, exist_ok=True)
        for file in [Path(__file__), Path(__file__).with_name("setup.py"), Path(__file__).with_name("native.py"),
                     Path(__file__).with_name("host_platform.py"),
                     Path(__file__).with_name("activation.py"),
                     Path(__file__).with_name("offline_rpm.py"),
                     Path(__file__).with_name("offline_https.py"),
                     Path(__file__).with_name("rpm_backend.py"),
                     Path(__file__).parents[1] / "dependencies.json"]:
            destination = program / ("cli" if file.suffix == ".py" else "") / file.name
            shutil.copyfile(file, destination)
        for component in NATIVE_EXECUTABLES:
            patch = Path(native.PROFILES[component]["patch"])
            destination = program.parent / patch
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(native.ROOT / patch, destination)
        syslog_source = root / "plugins/icct_nms/protocols/syslog/rhel"
        SYSLOG_SCRIPTS.mkdir(exist_ok=True)
        for name in ("install_syslog_rhel.sh", "syslog_port.sh", "rsyslog-template.conf"):
            shutil.copyfile(syslog_source / name, SYSLOG_SCRIPTS / name)
        write_unit(
            SYSLOG_UNIT + "@.service",
            "[Unit]\nDescription=Apply ICCT NMS Syslog receiver port %i\n"
            "[Service]\nType=oneshot\nTimeoutStartSec=60s\nIPAddressDeny=any\n"
            "Environment=SYSLOG_PORT=%i SYSLOG_RECEIVER_ONLY=1 OPEN_FIREWALL=0\n"
            f"Environment=WEB_USER={account.pw_name} WEB_GROUP={grp.getgrgid(gid).gr_name}\n"
            f"ExecStart=/usr/bin/bash {SYSLOG_SCRIPTS}/install_syslog_rhel.sh {root}\n",
        )
        write_unit(UNIT + ".service", "[Unit]\nDescription=ICCT NMS offline package runner\n"
                   "[Service]\nType=oneshot\nUMask=0022\nTimeoutStartSec=15min\n"
                   f"ExecStart={sys.executable} {program}/cli/package_runner.py work\n")
        write_unit(UNIT + ".timer", "[Unit]\nDescription=Check for ICCT NMS package jobs\n"
                   "[Timer]\nOnBootSec=3s\nOnUnitInactiveSec=4s\nAccuracySec=1s\n"
                   "[Install]\nWantedBy=timers.target\n")
        config = {"root": str(root), "uid": uid, "gid": gid, "media": str(media) if media else None}
        config.update(settings)
        config["dispatcher_repairs"] = True
        write_json(STATE / "config.json", config)
        (STATE / "active-worker.json").unlink(missing_ok=True)
    except BaseException:
        if not syslog_only and not use_bundled:
            shutil.rmtree(media)
        raise

    for old in STATE.glob("media-*"):
        if not syslog_only and old != media:
            shutil.rmtree(old)
    # Publish readiness while provisioning holds the runner lock. Starting the
    # service here cannot publish yet because its work process uses that lock.
    # Never consume an existing queued operation during setup.
    work(target, inventory_only=True)
    run(["/usr/bin/systemctl", "daemon-reload"])
    run(["/usr/bin/systemctl", "enable", "--now", UNIT + ".timer"])
    run(["/usr/bin/systemctl", "start", "--no-block", UNIT + ".service"])


def installed_packages(names):
    result = subprocess.run(
        ["/usr/bin/rpm", "-qa", "--qf", "%{NAME}\t%{EPOCHNUM}:%{VERSION}-%{RELEASE}.%{ARCH}:%{INSTALLTID}\\n"],
        check=True, capture_output=True, text=True,
    )
    installed = {}
    for line in result.stdout.splitlines():
        name, version = line.split("\t", 1)
        if name in names:
            installed.setdefault(name, []).append(version)
    return {name: sorted(versions) for name, versions in installed.items()}



def inventory_versions(grouped, installed):
    """Display installed NEVRA without needing offline media or Python RPM bindings."""
    def display(receipt):
        version = receipt.rsplit(":", 1)[0]
        return version[2:] if version.startswith("0:") else version

    return {
        profile: {
            name: {
                "installed": sorted({display(value) for value in installed.get(name, [])}),
                "bundled": [],
                "status": "Offline media unavailable" if name in installed else "Missing",
            }
            for name in names
        }
        for profile, names in grouped.items()
    }


def package_versions(media, target, grouped, installed):
    from functools import cmp_to_key

    try:
        import rpm
    except ImportError:
        rpm = None

    def compare(left, right):
        if rpm is not None:
            return rpm.labelCompare(left[:3], right[:3])
        return int(platform_rpm_call(dict(operation="compare", left=left[:3], right=right[:3])))

    def display(version):
        epoch, value, release, arch = version
        prefix = epoch + ":" if epoch != "0" else ""
        return f"{prefix}{value}-{release}.{arch}"

    arches = {target["arch"], "noarch"}
    current = {}
    for name, versions in installed.items():
        current[name] = []
        for receipt in versions:
            nevra, _ = receipt.rsplit(":", 1)
            epoch, version_release_arch = nevra.split(":", 1)
            version_release, arch = version_release_arch.rsplit(".", 1)
            version, release = version_release.rsplit("-", 1)
            current[name].append((epoch, version, release, arch))

    result = {}
    for profile, names in grouped.items():
        candidates = {}
        readable = True
        directory = bundle_path(media, profile)
        if not directory.exists() and not directory.is_symlink():
            result[profile] = inventory_versions({profile: names}, installed)[profile]
            continue
        try:
            manifest = json.loads((directory / "bundle.json").read_text())
            if (manifest["format"] != 1 or manifest["target"] != target or manifest["packages"] != names
                    or manifest["component"] != (None if profile == "base" else profile)):
                raise ValueError("Media does not match this profile.")
            files = [
                directory / filename for filename in manifest["files"]
                if Path(filename).name == filename and filename.endswith(".rpm")
                and filename[:-4].rsplit("-", 2)[0] in names
                and (directory / filename).is_file() and not (directory / filename).is_symlink()
            ]
            if files:
                headers = subprocess.run(
                    ["/usr/bin/rpm", "-qp", "--qf", "%{NAME}\\t%{EPOCHNUM}\\t%{VERSION}\\t%{RELEASE}\\t%{ARCH}\\n",
                     *files],
                    check=True, capture_output=True, text=True,
                ).stdout
                for line in headers.splitlines():
                    name, *version = line.split("\t")
                    if name in names and len(version) == 4 and version[3] in arches:
                        candidates.setdefault(name, []).append(tuple(version))
        except (OSError, KeyError, TypeError, ValueError, subprocess.CalledProcessError) as error:
            readable = False
            LOGGER.warning("Cannot read offline versions for %s: %s", profile, error)
        result[profile] = {}
        for name in names:
            versions = current.get(name, [])
            compatible = [version for version in versions if version[3] in arches]
            bundled = candidates.get(name, [])
            status = "No bundled RPM" if readable else "Bundle version unavailable"
            if len(bundled) > 1:
                status = "Multiple bundled RPMs"
            elif bundled and not versions:
                status = "Missing"
            elif bundled and not compatible:
                status = "Architecture differs"
            elif bundled:
                difference = compare(max(compatible, key=cmp_to_key(compare)), bundled[0])
                status = "Matches bundle" if difference == 0 else (
                    "Bundle is newer" if difference < 0 else "Installed is newer"
                )
            result[profile][name] = {
                "installed": sorted({display(version) for version in versions}),
                "bundled": sorted({display(version) for version in bundled}),
                "status": status,
            }
    return result


def removable_packages(actual, receipts, protected, versions, media, target):
    """Accept unchanged runner installs or exact RPM matches from verified offline media."""
    eligible = {name for name, installed in actual.items()
                if name not in protected and installed == receipts.get(name)}
    if media is not None:
        for profile, packages in versions.items():
            matching = {name for name, version in packages.items()
                        if name in actual and name not in protected
                        and version["installed"] and len(version["bundled"]) == 1
                        and version["installed"] == version["bundled"]}
            if not matching - eligible:
                continue
            try:
                require_private_media(media)
                verified_media(media, target, profile)
            except (OSError, ValueError, KeyError) as error:
                LOGGER.warning("Cannot verify removal recovery media for %s: %s", profile, error)
                continue
            eligible.update(matching)
    return sorted(eligible)


def package_scope(target):
    grouped = profiles(target)
    tools = {name: profile for profile, names in reversed(list(grouped.items())) for name in names}
    protected = set(grouped["base"]) - set(MANIFEST["rhel_removable_tools"])
    return grouped, tools, protected


def read_request(path, uid, max_age=90):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        info = os.fstat(stream.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != uid or info.st_size > 512
                or not 0 <= time.time() - info.st_mtime < max_age):
            raise ValueError("Invalid or expired package request.")
        job = json.loads(stream.read(513))
    if (not isinstance(job, dict) or not re.fullmatch(r"[a-f0-9]{32}", job.get("id", ""))
            or job.get("action") not in ("install", "uninstall", "preview-uninstall", "verify", "syslog-port", "activate")
            or not isinstance(job.get("target"), str)):
        raise ValueError("Invalid package request.")
    if job["action"] == "activate" and job["target"] != "all":
        raise ValueError("Unknown activation request.")
    if job["action"] == "uninstall" and not re.fullmatch(r"[a-f0-9]{32}", job.get("preview") or ""):
        raise ValueError("Review the uninstall preview before confirming.")
    if job["action"] == "syslog-port" and not valid_syslog_port(job["target"]):
        raise ValueError("Choose a Syslog port from 1 to 65535.")
    return job


def valid_syslog_port(value):
    return bool(re.fullmatch(r"[1-9][0-9]{0,4}", value)) and int(value) <= 65535


def current_syslog_port():
    helper = SYSLOG_SCRIPTS / "syslog_port.sh"
    if not helper.is_file():
        return None
    port = subprocess.check_output(
        ["/usr/bin/bash", "-c", 'source "$1"; icct_syslog_port "$(icct_syslog_saved_port)"',
         "syslog-port", str(helper)],
        text=True,
        timeout=5,
    ).strip()
    return int(port) if valid_syslog_port(port) else None


def apply_syslog_port(port):
    unit = f"{SYSLOG_UNIT}@{port}.service"
    result = subprocess.run(
        ["/usr/bin/systemctl", "start", unit], capture_output=True, text=True, timeout=75,
    )
    if result.returncode:
        raise ValueError(
            f"Could not apply Syslog port {port}. Check whether the port is in use or "
            f"blocked by SELinux. See the local journal for {unit}."
        )


def platform_rpm_call(payload):
    # RHEL 8 exposes DNF/RPM bindings via platform-python (often Python 3.6).
    # Keep the plugin itself on its supported Python 3.9+ runtime.
    interpreter = Path("/usr/libexec/platform-python")
    if not interpreter.is_file():
        raise ValueError("The RHEL system RPM/DNF Python bindings are required.")
    result = subprocess.run([str(interpreter), str(Path(__file__).with_name("rpm_backend.py"))],
                            input=json.dumps(payload), capture_output=True, text=True)
    if result.returncode:
        raise ValueError("Offline RPM operation failed: " + result.stderr[-2000:])
    return result.stdout.strip()


def apply_transaction(action, names, files, target, step, preview=False):
    try:
        import dnf
    except ImportError:
        messages = json.loads(platform_rpm_call(dict(
            operation="transaction", action=action, names=names, files=list(map(str, files)),
            target=target, preview=preview)).splitlines()[-1])
        step(*messages)
    else:
        from rpm_backend import apply_transaction as transaction
        transaction(action, names, files, target, step, preview)


def removal_usage(config, names):
    paths = set(subprocess.check_output(["/usr/bin/rpm", "-ql", *names], text=True).splitlines())
    # Check actual paths so a separate native installation does not block removal of an idle RPM.
    units = sorted(Path(path).name for path in paths if
                   path.startswith("/usr/lib/systemd/system/") and path.endswith(".service"))
    blockers = []
    if "icct-nms-guacamole-strict" in names:
        service = subprocess.run(
            ["/usr/bin/systemctl", "is-enabled", "icct-nms-guacd.service"],
            capture_output=True, text=True, timeout=5,
        ).stdout.strip()
        if service.startswith("enabled"):
            blockers.append("The ICCT NMS Guacamole service is enabled for SSH sessions.")
    for unit in units:
        state = subprocess.run(
            ["/usr/bin/systemctl", "is-active", unit], capture_output=True, text=True, timeout=5,
        ).stdout.strip()
        if state not in {"inactive", "failed", "unknown"}:
            blockers.append(f"{unit} is {state or 'in an unknown state'}.")
    running = set()
    for process in Path("/proc").iterdir():
        if process.name.isdigit():
            try:
                executable = os.readlink(process / "exe")
            except OSError:
                continue
            if executable in paths:
                running.add(executable)
    blockers.extend(f"{path} is running." for path in sorted(running))
    script = Path(config["root"]) / "plugins/icct_nms/installation/cli/package_usage.php"
    result = subprocess.run(
        ["/usr/sbin/runuser", "-u", pwd.getpwuid(config["uid"]).pw_name, "--",
         "/usr/bin/php", str(script), *names], capture_output=True, text=True, timeout=15,
    )
    if result.returncode:
        raise ValueError("Could not verify which ICCT NMS features use these RPMs.")
    blockers.extend(json.loads(result.stdout))
    return blockers


def removal_plan(config, requested, state, receipts, protected):
    installed = state["installed"]
    eligible = set(state["removable"])
    packages = sorted(eligible.intersection(requested))
    skipped = {}
    for name in sorted(set(requested).intersection(installed) - eligible):
        skipped[name] = (
            "Protected collector dependency" if name in protected else
            "Changed since this runner installed it" if name in receipts else
            "Managed outside this package runner"
        )
    for name in sorted(set(requested).intersection(state.get("external", {}))):
        skipped[name] = "Installed outside RPM. Remove it through the original installer."
    if packages:
        blockers = removal_usage(config, packages)
    else:
        blockers = ["No eligible installed RPMs in this selection."]
        if len(requested) == 1 and set(skipped).intersection(installed):
            blockers.extend(removal_usage(config, list(skipped)))
    return {
        "packages": packages,
        "versions": {name: installed[name] for name in packages},
        "impacts": {name: REMOVAL_IMPACTS.get(name, f"Tools supplied by {name}") for name in packages},
        "skipped": skipped,
        "blockers": blockers,
    }


def adopt_bundled_media(config, target):
    """Select the exact trusted catalog even if a legacy pointer already exists."""
    return select_runner_media(config, target)


def repair_request_permissions(config):
    """Restore only the fixed submission directory for the configured PHP account."""
    uid = int(config["uid"])
    if uid <= 0:
        raise ValueError("The package runner requires an unprivileged PHP account.")
    account = pwd.getpwuid(uid)
    directory = STATE / "requests"
    if directory.is_symlink():
        raise ValueError("The package request directory must not be a symlink.")
    directory.mkdir(exist_ok=True)
    os.chown(directory, 0, 0)
    directory.chmod(0o730)
    run(["/usr/bin/setfacl", "--set", "u::rwx,u:" + account.pw_name +
         ":rwx,g::---,m::rwx,o::---", directory])
    # Reapply the already-provisioned SELinux label without widening policy.
    restorecon = shutil.which("restorecon")
    if restorecon:
        run([restorecon, str(directory)])


def work(target, inventory_only=False):
    config = json.loads((STATE / "config.json").read_text())
    media_error = None
    media = None
    try:
        media = adopt_bundled_media(config, target)
    except (OSError, ValueError, KeyError) as error:
        media_error = "Bundled media could not be verified: " + str(error)
        LOGGER.warning("%s", media_error)
    grouped, tools, protected = package_scope(target)
    groups = MANIFEST.get("rhel_package_groups", {})
    names = set().union(*map(set, grouped.values()))
    path = STATE / "public/status.json"
    pending = STATE / "requests/pending.json"
    automatic = STATE / "requests/activation.json"
    receipts_path = STATE / "receipts.json"
    receipts = json.loads(receipts_path.read_text()) if receipts_path.exists() else {}
    state = json.loads(path.read_text()) if path.exists() else {}
    job = state.get("job")

    def publish():
        write_json(path, dict(state, root=config["root"], time=int(time.time()), job=job), 0o644)

    def refresh():
        state["target"] = target
        state["runner_version"] = RUNNER_VERSION
        state["permission_repair"] = bool(config.get("full_activation") and config.get("ssh"))
        state["dispatcher_repairs"] = bool(config.get("dispatcher_repairs"))
        state["runner_updates"] = bool(config.get("full_activation") and config.get("ssh"))
        state["auto_activation_supported"] = True
        state["https_activation"] = bool(config.get("full_activation") and config.get("ssh") and media)
        state.pop("media_error", None)
        if media_error:
            state["media_error"] = media_error
        state["protected"] = sorted(protected)
        try:
            state["syslog_port"] = current_syslog_port()
        except (OSError, subprocess.SubprocessError) as error:
            LOGGER.warning("Could not read the Syslog port: %s", error)
            state["syslog_port"] = None
        state["syslog_only"] = media is None
        state["media_available"] = media is not None
        actual = installed_packages(names)
        state["installed"] = actual
        state["external"] = external_installations(target, actual)
        state.pop("native", None)
        state["versions"] = (inventory_versions(grouped, actual) if media is None
                             else package_versions(media, target, grouped, actual))
        state["removable"] = removable_packages(
            actual, receipts, protected, state["versions"], media, target)

    if inventory_only:
        refresh()
        publish()
        return

    interrupted = job and job["status"] == "running"
    if interrupted:
        job["status"] = "failed"
        job["steps"].append("The runner stopped before verifying the result. Check installed packages before retrying.")
        interrupted_path = automatic if job["action"] == "activate" else pending
        interrupted_path.unlink(missing_ok=True)
    if not pending.is_symlink() and not pending.exists():
        pending = automatic
    if not pending.is_symlink() and not pending.exists():
        if time.time() - state.get("time", 0) >= 12 or interrupted:
            refresh()
            publish()
        return
    try:
        request = read_request(pending, config["uid"], 86400 if pending == automatic else 90)
    except (OSError, ValueError, TypeError) as error:
        LOGGER.warning("Rejected package request: %s", error)
        pending.unlink(missing_ok=True)
        publish()
        return
    previous_job = job
    job = dict(request, status="running", steps=[], completed=0, total=4)

    def step(*messages):
        job["steps"].extend(messages)
        job["completed"] += 1
        publish()

    try:
        selection = job["target"]
        if job["action"] == "activate":
            if pending != automatic:
                raise ValueError("Activation must be submitted through the enable lifecycle.")
            if not activation.enabled(config):
                raise ValueError("The plugin is no longer enabled in Cacti.")
            if config.get("full_activation") and config.get("ssh"):
                repaired = repair_release_files(Path(config["root"]) / "plugins/icct_nms")
                if repaired:
                    job["steps"].append("Restored release file permissions: " + ", ".join(repaired))
            activation.validate_service_inputs(config)
            refresh()
            if config.get("full_activation"):
                if not media:
                    raise ValueError(media_error or "Missing administrator-staged media.")
                require_private_media(media)
                step("Validating local packages and installing missing requirements.")
                activation.install_profiles(config, media, target, grouped, receipts, receipts_path,
                                            installed_packages, write_json)
                step("Verified all offline profile requirements against the local RPM database.")
                plan = []
            else:
                plan = activation.plan_packages(
                    sys.modules[__name__], media, target, grouped,
                    state["installed"], state["external"])
            for _, requested, files in plan:
                apply_transaction("install", requested, files, target, lambda *_: None, preview=True)
            job["total"] = 4 if config.get("full_activation") else 2 + 2 * len(plan)
            step("Verified missing package profiles for " + target["id"] + " " +
                 target["version"] + " " + target["arch"] + ".")
            for profile, requested, files in plan:
                actual = installed_packages(names)
                selected = sorted(set(requested) - set(actual))
                if selected:
                    apply_transaction("install", selected, files, target, step)
                else:
                    step("No new RPM transaction required for " + profile + ".")
                actual = installed_packages(names)
                if set(selected) - set(actual):
                    raise ValueError("RPM database did not confirm all requested packages.")
                for name in selected:
                    receipts[name] = actual[name]
                write_json(receipts_path, receipts)
                step("Verified installed RPMs for " + profile + ".")
            # Pathchar requires the same scoped group access as an individual install.
            if config.get("full_activation"):
                native.install(media / "native/pathchar", grp.getgrgid(config["gid"]).gr_name)
            elif any("icct-nms-pathchar" in selected for _, selected, _ in plan):
                binary = Path(native.PROFILES["pathchar"]["prefix"]) / NATIVE_EXECUTABLES["pathchar"]
                os.chown(binary, 0, config["gid"])
                run(["/usr/sbin/setcap", "cap_net_raw=ep", binary])
            # The strict RPM provides native bytes, but the receipt must be
            # created from the matching verified native bundle, not RPM presence.
            strict_dir = media / "native/guacamole-strict" if media else None
            strict_binary = Path(native.PROFILES["guacamole-strict"]["prefix"]) / NATIVE_EXECUTABLES["guacamole-strict"]
            if strict_dir and strict_dir.is_dir() and (config.get("full_activation") or not strict_runtime_verified(strict_binary)):
                require_private_media(media)
                native_media(media, target, "guacamole-strict")
                native.install(strict_dir, grp.getgrgid(config["gid"]).gr_name)
            if not activation.enabled(config):
                raise ValueError("Plugin disabled before service configuration.")
            notes = activation.provision_services(config, target)
            if not activation.enabled(config):
                raise ValueError("Plugin disabled during offline installation.")
            refresh()
            job["status"] = "complete"
            job["verified_setup"] = bool(config.get("full_activation") and config.get("ssh")
                                         and setup.bundled_ssh_policy(target) and media and not media_error)
            step("Common services installed, enabled and verified.", *notes)
            return
        if pending == automatic:
            raise ValueError("Only activation may use the activation queue.")
        if job["action"] == "syslog-port":
            job["total"] = 1
            apply_syslog_port(selection)
            state["syslog_port"] = current_syslog_port()
            if state["syslog_port"] != int(selection):
                raise ValueError("The receiver did not report the requested Syslog port.")
            job["status"] = "complete"
            step(f"TCP, UDP and enabled local forwarding use Syslog port {selection}.")
            return
        if media is None and job["action"] == "verify":
            raise ValueError(media_error or "Matching offline media has not been provisioned. Install requires verified media for this collector's OS release and CPU architecture.")
        if job["action"] == "verify":
            if selection != "media":
                raise ValueError("Unknown media verification request.")
            native_components = [name for name in NATIVE_EXECUTABLES if (media / "native" / name).exists()]
            available = media_profiles(media, target)
            job["total"] = len(available) + len(native_components)
            absent = sorted(set(grouped) - set(available))
            if absent:
                job['steps'].append('Optional profiles not bundled: ' + ', '.join(absent))
            for profile in available:
                files = verified_media(Path(config["media"]), target, profile)
                step(f"{profile}: verified {len(files)} local RPMs.")
            for component in native_components:
                data = native_media(media, target, component)
                step(f"{component}: verified {len(data['files'])} native files.")
            refresh()
            job["status"] = "complete"
            publish()
            return
        if selection.startswith("rpm:") and selection[4:] in tools:
            profile, requested = tools[selection[4:]], [selection[4:]]
        elif selection in grouped:
            profile, requested = selection, grouped[selection]
        elif selection in groups:
            profile, requested = "base", groups[selection]["packages"]
            if not set(requested) <= set(grouped["base"]):
                raise ValueError("Package group is outside the base media scope.")
        else:
            raise ValueError("Unknown offline package selection.")
        refresh()
        installed = state["installed"]
        if job["action"] in ("preview-uninstall", "uninstall"):
            plan = removal_plan(config, requested, state, receipts, protected)
            if job["action"] == "preview-uninstall":
                if not plan["blockers"]:
                    try:
                        apply_transaction("uninstall", plan["packages"], [], target, lambda *_: None, preview=True)
                    except Exception as error:
                        plan["blockers"].append(str(error)[:1000])
                plan["expires"] = int(time.time()) + 180
                job.update(status="complete", removal=plan)
                publish()
                return
            reviewed = (previous_job or {}).get("removal", {})
            if ((previous_job or {}).get("id") != job["preview"]
                    or (previous_job or {}).get("target") != selection
                    or reviewed.get("expires", 0) <= time.time() or reviewed.get("blockers")
                    or reviewed.get("versions") != plan["versions"]
                    or reviewed.get("skipped") != plan["skipped"]):
                raise ValueError("The uninstall review expired or the package selection changed. Review it again.")
            if plan["blockers"]:
                raise ValueError("Uninstall blocked. " + " ".join(plan["blockers"]))
        selected = sorted(
            name for name in requested
            if (name not in installed and name not in state["external"]
                if job["action"] == "install" else name in state["removable"])
        )
        step("Checked installed RPMs for this selection.", "Requested: " + ", ".join(requested))
        if job["action"] == "install":
            if selected and media is None:
                raise ValueError((media_error or "Matching offline media is missing.") +
                                 " Required packages: " + ", ".join(selected) +
                                 ". Provide verified media matching this collector's OS release and CPU architecture.")
            files = verified_media(media, target, profile) if selected else []
            step("Verified local RPM hashes and OS release and architecture." if files
                 else "All requested packages are already installed.")
        else:
            files = []
            step("Verified removal eligibility for: " + ", ".join(selected))
        if selected:
            apply_transaction(job["action"], selected, files, target, step)
            if job["action"] == "install" and "icct-nms-pathchar" in selected:
                path = Path(native.PROFILES["pathchar"]["prefix"]) / NATIVE_EXECUTABLES["pathchar"]
                gid = config.get("gid", pwd.getpwuid(config["uid"]).pw_gid)
                if path.stat().st_gid != gid:
                    os.chown(path, 0, gid)
                    run(["/usr/sbin/setcap", "cap_net_raw=ep", path])
        else:
            step("No RPM transaction was needed.")
        actual = installed_packages(names)
        for name in selected:
            if job["action"] == "install":
                if name not in actual:
                    raise ValueError("RPM database did not confirm installation of " + name + ".")
                receipts[name] = actual[name]
            else:
                if name in actual:
                    raise ValueError("RPM database still lists " + name + ".")
                receipts.pop(name, None)
        if selected:
            write_json(receipts_path, receipts)
        refresh()
        job["status"] = "complete"
        step("Verified the result in the RPM database.")
    except Exception as error:
        LOGGER.exception("Package job failed")
        job["status"] = "failed"
        job["steps"].append(str(error)[:2000])
        try:
            refresh()
        finally:
            publish()
    finally:
        pending.unlink(missing_ok=True)


# Only the administrator-installed dispatcher selects a worker. Never import
# from the web tree or accept release paths or version numbers from a request.
RUNNER_VERSION = "1.4.136"
WORKER_FILES = (
    *("installation/cli/" + name + ".py" for name in (
        "package_runner", "setup", "native", "host_platform", "activation",
        "offline_rpm", "offline_https", "rpm_backend")),
    "installation/dependencies.json", "protocols/ssh/guacamole/strict-auth.patch",
    "installation/native-source/pchar-modern-cxx.patch",
)


# Only fixed release inputs may be restored. Never adopt local secrets, user
# content, RPMs, or filenames supplied by an activation request.
REPAIR_FILES = tuple(sorted(set((
    "setup.php", "installation/services/checks.php", "shared/services/backend.php",
    "protocols/ssh/browser_origin.php", "protocols/ssh/configure.py",
    "protocols/ssh/native_poll.php", "protocols/ssh/icct-nms-ssh.service.in",
    "protocols/ssh/guacamole/icct-nms-guacd.service.in",
    *activation.SERVICE_INPUTS, *WORKER_FILES,
))))


def repair_release_files(plugin):
    """Replace permission-damaged files from verified bytes on protected paths."""
    release = plugin / "installation/runner-release.json"
    activation.protected_file(release)
    manifest = json.loads(release.read_text())
    expected = manifest.get("permissions", {})
    if not isinstance(expected, dict) or set(expected) != set(REPAIR_FILES):
        raise ValueError("A protected release permission catalog is required.")
    if worker_version(manifest["version"]) < worker_version(RUNNER_VERSION):
        raise ValueError("Refusing to repair an older release.")
    replacements = {}
    for name in REPAIR_FILES:
        path = plugin / name
        require_root_path(path.parents)
        info = path.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_size > 8388608:
            raise ValueError("Expected a single regular release file: " + name)
        with path.open("rb") as source:
            data = source.read(8388609)
        if len(data) > 8388608 or hashlib.sha256(data).hexdigest() != expected[name]:
            raise ValueError("Release bytes changed, refusing permission repair: " + name)
        if info.st_uid or info.st_gid or stat.S_IMODE(info.st_mode) not in (0o644, 0o755):
            replacements[name] = data
    # All files have matched before making the first change. Use fresh inodes
    # so an existing writer or access ACL cannot modify the installed copy.
    for name, data in replacements.items():
        path = plugin / name
        with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
            temporary = Path(stream.name)
            try:
                stream.write(data)
                stream.flush()
                os.fchown(stream.fileno(), 0, 0)
                os.fchmod(stream.fileno(), 0o755 if name.endswith(".sh") else 0o644)
                os.fsync(stream.fileno())
                temporary.replace(path)
            finally:
                temporary.unlink(missing_ok=True)
    restorecon = shutil.which("restorecon")
    if restorecon:
        run([restorecon, "--", *(plugin / name for name in REPAIR_FILES)])
    for name in REPAIR_FILES:
        activation.protected_file(plugin / name)
    return list(replacements)


def worker_version(value):
    if not isinstance(value, str) or not re.fullmatch(r"[0-9]{1,6}(?:[.][0-9]{1,6}){2}", value):
        raise ValueError("Invalid runner release version.")
    return tuple(map(int, value.split(".")))


def worker_command(directory, check=False):
    # Isolated imports from the private snapshot only. The parent owns the runner lock.
    code = ("import sys; sys.path.insert(0,sys.argv[1]); import package_runner as worker; "
            "worker.worker_version(worker.RUNNER_VERSION); "
            "worker.RUNNER_VERSION == sys.argv[2] or sys.exit('Runner version mismatch'); "
            "callable(worker.work) or sys.exit('Missing worker')")
    if not check:
        code += "; worker.work(worker.os_info())"
    return [sys.executable, "-I", "-B", "-c", code, str(directory / "installation/cli"), directory.name]


def refresh_worker(plugin, current):
    release = plugin / "installation/runner-release.json"
    activation.protected_file(release)
    manifest = json.loads(release.read_text())
    version = manifest["version"]
    if worker_version(version) < worker_version(current):
        raise ValueError("Refusing to downgrade the active offline runner.")
    if version == current:
        return current
    if set(manifest["files"]) != set(WORKER_FILES):
        raise ValueError("Unexpected worker file list.")
    releases = STATE / "workers"
    releases.mkdir(mode=0o700, exist_ok=True)
    destination = releases / version
    with tempfile.TemporaryDirectory(dir=releases) as temp:
        stage = Path(temp) / version
        for name in WORKER_FILES:
            source = plugin / name
            activation.protected_file(source)
            output = stage / name
            output.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(source, output)
            if hashlib.sha256(output.read_bytes()).hexdigest() != manifest["files"][name]:
                raise ValueError("Incomplete runner update: " + name)
        subprocess.run(worker_command(stage, check=True), check=True, timeout=30)
        if destination.exists():
            # An interrupted commit can leave an unselected snapshot behind.
            shutil.rmtree(destination)
        stage.rename(destination)
    write_json(STATE / "active-worker.json", {"version": version})
    return version


def dispatch_worker(config, target):
    pointer = STATE / "active-worker.json"
    current = json.loads(pointer.read_text())["version"] if pointer.exists() else RUNNER_VERSION
    worker_version(current)
    automatic = STATE / "requests/activation.json"
    if (config.get("full_activation") and config.get("ssh") and automatic.exists()
            and not (STATE / "requests/pending.json").exists()):
        try:
            request = read_request(automatic, config["uid"], 86400)
        except (OSError, ValueError, TypeError):
            request = None  # Normal work() rejects malformed requests.
        if request and request["action"] == "activate":
            try:
                if not activation.enabled(config):
                    raise ValueError("Plugin disabled before runner update.")
                plugin = Path(config["root"]) / "plugins/icct_nms"
                repair_release_files(plugin)
                activation.validate_service_inputs(config)
                current = refresh_worker(plugin, current)
            except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as error:
                status = STATE / "public/status.json"
                data = json.loads(status.read_text()) if status.exists() else {}
                data.update(time=int(time.time()), root=config["root"], runner_version=current,
                            job=dict(request, status="failed", completed=0, total=4,
                                     steps=["Runner update stopped: " + str(error)[:500]]))
                write_json(status, data, 0o644)
                automatic.unlink(missing_ok=True)
                return
    if current == RUNNER_VERSION:
        work(target)
    else:
        subprocess.run(worker_command(STATE / "workers" / current), check=True)


def main():
    check_python_runtime()
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="action", required=True)
    install = commands.add_parser("provision")
    install.add_argument("--syslog-only", action="store_true", help="Provision receiver-port management using installed prerequisites, preserving existing RPM media.")
    install.add_argument("--media", help="Verify and copy this media into private runner storage. Defaults to using bundled plugin media directly.")
    install.add_argument("--cacti-root", required=True)
    install.add_argument("--web-user", default="apache")
    install.add_argument("--web-group")
    install.add_argument("--prepare-enable", action="store_true")
    install.add_argument("--local-mod-ssl", action="store_true")
    install.add_argument("--ssh-origin")
    install.add_argument("--ssh-service-user", default="icct-nms-ssh")
    install.add_argument("--ssh-state-directory", default="/var/lib/icct-nms-ssh")
    install.add_argument("--ssh-guacd-port", type=int, default=4823)
    install.add_argument("--no-packages", action="store_true", help="Require runner prerequisites to be installed already.")
    install.add_argument('--lock-timeout', type=float, default=60, help='Wait up to this many seconds for an existing runner operation; never interrupt it.')
    commands.add_parser("work")
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error("Run as the system administrator.")
    target = os_info()
    if target["family"] != "rhel" or not Path("/run/systemd/system").is_dir():
        parser.error("This offline RPM runner requires a RHEL-family host with systemd.")
    STATE.mkdir(mode=0o755, exist_ok=True)
    with (STATE / "lock").open("w") as lock:
        if not acquire_runner_lock(lock, args.lock_timeout if args.action == 'provision' else 0):
            if args.action == "work":
                return
            raise ValueError('The package runner is still busy after waiting. Its operation was not interrupted; retry provisioning when it finishes.')
        if args.action == "provision":
            provision(args, target)
        else:
            config = json.loads((STATE / "config.json").read_text())
            repair_request_permissions(config)
            dispatch_worker(config, target)


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        sys.exit(str(error))
