#!/usr/bin/env python3
"""Build pinned native dependencies without root; install a verified OS-specific bundle as root."""
import argparse
from contextlib import contextmanager
import grp
import hashlib
import importlib.util
import json
import os
from pathlib import Path, PurePosixPath
import shutil
import stat
import struct
import subprocess
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location(
    "icct_native_setup", Path(__file__).with_name("setup.py")
)
setup = importlib.util.module_from_spec(spec)
spec.loader.exec_module(setup)
PROFILES = {
    "guacamole-strict": {
        "version": "1.6.0",
        "archive": "guacamole-server-1.6.0.tar.gz",
        "sha256": "8bc45675da96d7b6f39728160181e3d4ff3c08f460f6d26de5805b642bf13f2b",
        "prefix": "/opt/icct-nms/native/guacamole-1.6.0",
        "patch": "protocols/ssh/guacamole/strict-auth.patch",
        "patch_sha256": "68d40413442fd99a9d97ba8741ea806806a284147a196a94d319d1c571d91e3c",
    },
    "pathchar": {
        "version": "1.5",
        "archive": "pchar-1.5.tar.gz",
        "sha256": "7019297084f1000557a019501532ecae67772851717329cc02227f5c17e36d27",
        "prefix": "/opt/icct-nms/native/pchar-1.5",
        "patch": "installation/native-source/pchar-modern-cxx.patch",
        "patch_sha256": "0dc1829dbeb4d87292a5b30d9cbaf368080a6b36affc19fdd115800c3316812d",
    },
}


def digest(path):
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


def extract_source(archive, destination):
    with tarfile.open(archive) as source:
        for member in source.getmembers():
            parts = PurePosixPath(member.name).parts
            if (
                not parts
                or member.name.startswith("/")
                or ".." in parts
                or "\\" in member.name
                or not (member.isdir() or member.isfile())
            ):
                raise ValueError("Unsafe native source archive member.")
            target = destination / member.name
            if member.isdir():
                target.mkdir(parents=True, exist_ok=True)
            else:
                target.parent.mkdir(parents=True, exist_ok=True)
                with source.extractfile(member) as stream, target.open("wb") as output:
                    shutil.copyfileobj(stream, output)
                target.chmod(0o755 if member.mode & 0o111 else 0o644)
                os.utime(target, (member.mtime, member.mtime))


def build(component, output):
    if os.geteuid() == 0:
        raise ValueError(
            "Build as an unprivileged account, then install the finished bundle as root."
        )
    profile = PROFILES[component]
    output = Path(output).absolute()
    if output.exists():
        raise ValueError("Use a new native bundle directory.")
    archive = ROOT / "installation/native-source" / profile["archive"]
    if archive.is_symlink() or digest(archive) != profile["sha256"]:
        raise ValueError("Pinned upstream source checksum differs.")
    patch = ROOT / profile["patch"]
    expected = profile.get("patch_sha256")
    if expected and digest(patch) != expected:
        raise ValueError("Strict-auth patch checksum differs.")
    with tempfile.TemporaryDirectory(prefix="icct-native-build-") as temporary:
        work = Path(temporary)
        extract_source(archive, work)
        source = work / (
            "guacamole-server-1.6.0" if component == "guacamole-strict" else "pchar-1.5"
        )
        subprocess.run(
            ["patch", "--batch", "--forward", "-p1", "-i", str(patch)], cwd=source, check=True
        )
        flags = ["--prefix=" + profile["prefix"]]
        if component == "guacamole-strict":
            flags += [
                "--without-freerdp",
                "--without-vnc",
                "--without-telnet",
                "--without-pulse",
                "--without-avcodec",
                "--without-avformat",
                "--without-avutil",
                "--without-swscale",
                "--disable-kubernetes",
                "--disable-guacenc",
                "--disable-guaclog",
            ]
        else:
            flags += [
                "--host="
                + ("aarch64" if setup.os_info()["arch"] == "aarch64" else setup.os_info()["arch"])
                + "-unknown-linux-gnu"
            ]
        subprocess.run(["./configure", *flags], cwd=source, check=True)
        subprocess.run(["make", "-j2"], cwd=source, check=True)
        payload = work / "payload"
        payload.mkdir()
        if component == "guacamole-strict":
            stage = work / "stage"
            subprocess.run(["make", "DESTDIR=" + str(stage), "install"], cwd=source, check=True)
            installed = stage / profile["prefix"].lstrip("/")
            for item in installed.rglob("*"):
                relative = item.relative_to(installed)
                if item.is_file() and (relative.parts[0] == "sbin" or ".so" in item.name):
                    # Materialize only internal library links as regular files.
                    if installed.resolve() not in item.resolve().parents:
                        raise ValueError("Native build escaped staging directory.")
                    dest = payload / relative
                    dest.parent.mkdir(parents=True, exist_ok=True)
                    shutil.copy2(item, dest)
                    dest.chmod(0o755)
        else:
            (payload / "sbin").mkdir()
            shutil.copy2(source / "pchar", payload / "sbin/pchar")
            (payload / "sbin/pchar").chmod(0o755)
        docs = payload / "share/doc"
        docs.mkdir(parents=True)
        for name in ["LICENSE", "NOTICE", "README", "CHANGES"]:
            if (source / name).is_file():
                shutil.copy2(source / name, docs / name)
                (docs / name).chmod(0o644)
        manifest = {
            "format": 1,
            "component": component,
            "version": profile["version"],
            "target": setup.os_info(),
            "source_sha256": profile["sha256"],
            "patch_sha256": digest(patch),
            "files": {},
        }
        for item in sorted(payload.rglob("*")):
            if item.is_file():
                manifest["files"][item.relative_to(payload).as_posix()] = {
                    "sha256": digest(item),
                    "mode": item.stat().st_mode & 0o777,
                }
        # Publish only a complete successful build.
        output.parent.mkdir(parents=True, exist_ok=True)
        shutil.copytree(payload, output / "payload")
        (output / "native.json").write_text(json.dumps(manifest, indent=2) + "\n")
    return manifest


def read_manifest(directory, target):
    manifest = directory / "native.json"
    if manifest.is_symlink():
        raise ValueError("Refusing native manifest symlink: " + str(manifest))
    data = json.loads(manifest.read_text())
    component = data.get("component")
    if data.get("format") != 1 or component not in PROFILES or data.get("target") != target:
        raise ValueError("Native bundle component, OS version or CPU differs.")
    profile = PROFILES[component]
    if (
        data.get("source_sha256") != profile["sha256"]
        or data.get("version") != profile["version"]
        or data.get("patch_sha256") != digest(ROOT / profile["patch"])
    ):
        raise ValueError("Native bundle source or patch differs from this release.")
    if not data.get("files"):
        raise ValueError("Native bundle is empty.")
    for name, details in data["files"].items():
        parts = PurePosixPath(name).parts
        if (
            not parts
            or name != PurePosixPath(name).as_posix()
            or name.startswith("/")
            or ".." in parts
            or "\\" in name
            or details.get("mode") not in (0o644, 0o755)
        ):
            raise ValueError("Unsafe native payload path or mode.")
    required = "sbin/guacd" if component == "guacamole-strict" else "sbin/pchar"
    if required not in data["files"]:
        raise ValueError("Native executable missing.")
    return data


def verify_bundle(directory, target):
    directory = Path(directory).resolve()
    data = read_manifest(directory, target)
    for name, details in data["files"].items():
        path = directory / "payload" / name
        if any(p.is_symlink() for p in [path, *path.parents]):
            raise ValueError("Refusing native payload symlink: " + str(path))
        if not path.is_file():
            raise ValueError("Missing native payload file: " + str(path))
        if digest(path) != details["sha256"]:
            raise ValueError("Native payload checksum mismatch: " + str(path))
    return data


def rpm_libraries(rpm, component, wanted):
    """Read only named regular members. Never unpack RPM paths or run scriptlets."""
    converter = shutil.which("rpm2archive")
    if not converter:
        raise ValueError("Missing native libraries and rpm2archive is unavailable. "
                         "Extract a complete copy of the matching media: " + ", ".join(sorted(wanted)))
    prefix = PROFILES[component]["prefix"].lstrip("/") + "/"
    paths = {prefix + name: name for name in wanted}
    with tempfile.TemporaryFile() as output:
        subprocess.run([converter, "-"], input=rpm, stdout=output, check=True)
        output.seek(0)
        try:
            with tarfile.open(fileobj=output, mode="r|*") as archive:
                for member in archive:
                    name = paths.get(member.name.removeprefix("./"))
                    if name is None or not member.isfile():
                        continue
                    with archive.extractfile(member) as source:
                        yield name, source.read()
        except tarfile.TarError as error:
            raise ValueError("Invalid native RPM archive: " + component) from error


def package_payload(directory, target, component_directory=None):
    """Build a private, fully verified set of regular files without changing the source."""
    data = read_manifest(directory, target)
    component = data["component"]
    files = data["files"]
    verified, missing = {}, {}
    with tempfile.TemporaryDirectory(prefix="icct-payload-") as work:
        staged = Path(work)
        (staged / "native.json").write_text(json.dumps(data))
        for name, details in files.items():
            source = directory / "payload" / name
            if any(parent.is_symlink() for parent in source.parents):
                raise ValueError("Refusing native payload directory symlink: " + str(source))
            dest = staged / "payload" / name
            dest.parent.mkdir(parents=True, exist_ok=True)
            library = Path(name).parent == Path("lib") and ".so" in source.name
            if source.is_symlink():
                # Never open the link. Only a declared, byte-identical sibling is an alias.
                link = os.readlink(source)
                if (not library or Path(link).name != link or link == source.name
                        or files.get("lib/" + link) != details):
                    raise ValueError("Refusing unsafe native payload symlink: " + str(source))
                missing[name] = "link"
            elif source.is_file():
                content = source.read_bytes()
                if hashlib.sha256(content).hexdigest() == details["sha256"]:
                    dest.write_bytes(content)
                    if library:
                        verified[details["sha256"]] = dest
                elif library:
                    missing[name] = "checksum mismatch"
                else:
                    raise ValueError("Native payload checksum mismatch: " + str(source))
            elif library and not source.exists():
                missing[name] = "missing"
            else:
                raise ValueError("Missing or invalid native payload file: " + str(source))

        for name, reason in list(missing.items()):
            sibling = verified.get(files[name]["sha256"])
            if sibling:
                shutil.copyfile(sibling, staged / "payload" / name)
                print(f"Restored {name} ({reason}) from verified {sibling.name} in staging.", flush=True)
                del missing[name]
        if missing and component_directory and target["family"] == "rhel":
            # The matched component RPM is an independent copy of the strict runtime.
            packages = setup.verify_bundle(component_directory, target, component)
            catalog = json.loads((component_directory / "bundle.json").read_text())
            for package in packages:
                if not missing:
                    break
                rpm = package.read_bytes()
                if hashlib.sha256(rpm).hexdigest() != catalog["files"][package.name]:
                    raise ValueError("Changed native RPM: " + str(package))
                for name, content in rpm_libraries(rpm, component, missing):
                    if name in missing and hashlib.sha256(content).hexdigest() == files[name]["sha256"]:
                        (staged / "payload" / name).write_bytes(content)
                        reason = missing.pop(name)
                        print(f"Restored {name} ({reason}) from verified {package.name} in staging.", flush=True)
        if missing:
            raise ValueError("No verified native library copy in " + str(directory) + ": " +
                             ", ".join(f"{name} ({why})" for name, why in missing.items()))
        verify_bundle(staged, target)
        verify_payload_architecture(staged, data, target)
        return data, {name: (staged / "payload" / name).read_bytes() for name in files}


def verify_payload_architecture(directory, data, target):
    """Verify binaries AND shared libraries from ELF bytes, not filenames or manifests."""
    expected = {'x86_64': 62, 'aarch64': 183}.get(target['arch'])
    if expected is None:
        raise ValueError('Unsupported native CPU architecture: ' + target['arch'])
    for name in data['files']:
        parts = PurePosixPath(name).parts
        if parts[0] != 'sbin' and '.so' not in parts[-1]:
            continue
        path = Path(directory) / 'payload' / name
        with path.open('rb') as stream:
            header = stream.read(20)
        if (len(header) != 20 or header[:4] != b'\x7fELF' or header[4:6] != b'\x02\x01'
                or struct.unpack('<H', header[18:20])[0] != expected):
            raise ValueError('Incompatible native ELF architecture: ' + str(path))
    if data['component'] == 'guacamole-strict' and 'lib/libguac-client-ssh.so' not in data['files']:
        raise ValueError('Guacamole strict runtime requires its SSH shared library.')



@contextmanager
def frozen_bundle(directory):
    directory = Path(directory).resolve()
    target = setup.os_info()
    data = verify_bundle(directory, target)
    verify_payload_architecture(directory, data, target)
    # Root-owned private staging prevents replacement between verification and execution.
    with tempfile.TemporaryDirectory(prefix="icct-native-install-") as temporary:
        staged = Path(temporary)
        (staged / "native.json").write_text(json.dumps(data))
        for name in data["files"]:
            destination = staged / "payload" / name
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(directory / "payload" / name, destination)
        verify_bundle(staged, target)
        verify_payload_architecture(staged, data, target)
        yield staged, data


def install(directory, web_group):
    if os.geteuid() != 0:
        raise ValueError("Native installation requires root.")
    with frozen_bundle(directory) as (staged, data):
        install_verified(staged, data, web_group)


def write_verified_receipt(prefix, data):
    """Record verified installed native bytes separately from service setup."""
    receipt = prefix / "icct-verified.json"
    if receipt.exists() or receipt.is_symlink():
        info = receipt.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError("Unsafe native verification receipt: " + str(receipt))
    with tempfile.NamedTemporaryFile(mode="w", dir=prefix, prefix=".icct-verified-", delete=False) as stream:
        temporary = Path(stream.name)
        try:
            json.dump(data, stream, indent=2)
            stream.write("\n")
            stream.flush()
            os.fchmod(stream.fileno(), 0o644)
            os.replace(temporary, receipt)
        finally:
            temporary.unlink(missing_ok=True)


def install_verified(directory, data, web_group):
    profile = PROFILES[data["component"]]
    if data["component"] == "pathchar" and Path("/proc/self/status").exists():
        bounded = next(
            (
                line.split(":", 1)[1].strip()
                for line in Path("/proc/self/status").read_text().splitlines()
                if line.startswith("CapBnd:")
            ),
            "0",
        )
        if not int(bounded, 16) & (1 << 13):
            raise ValueError(
                "Pathchar requires CAP_NET_RAW on the host; this container capability boundary prevents raw-socket diagnostics."
            )
    prefix = Path(profile["prefix"])
    group_id = grp.getgrnam(web_group).gr_gid
    for parent in [prefix, *prefix.parents]:
        if parent.exists() and (
            parent.is_symlink() or parent.stat().st_uid != 0 or parent.stat().st_mode & 0o022
        ):
            raise ValueError(
                "Native destination parents must be root-owned and not group/world-writable."
            )
    # Resolve runtime libraries before changing the destination.
    environment = dict(os.environ, LD_LIBRARY_PATH=str(directory / "payload/lib"))
    for candidate in (directory / "payload").rglob("*"):
        if candidate.is_file() and (candidate.parent.name == "sbin" or ".so" in candidate.name):
            result = subprocess.run(
                ["ldd", str(candidate)],
                env=environment,
                check=True,
                text=True,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
            )
            if "not found" in result.stdout:
                raise ValueError("Native runtime libraries missing: " + result.stdout)
    # Do not overwrite an existing custom build or follow destination links.
    for name, details in data["files"].items():
        target = prefix / name
        if any(p.is_symlink() for p in [target, *target.parents]):
            raise ValueError("Refusing native destination symlink.")
        if target.exists() and (not target.is_file() or digest(target) != details["sha256"]):
            raise ValueError("Different native build already exists: " + str(target))
    for name, details in data["files"].items():
        target = prefix / name
        target.parent.mkdir(parents=True, exist_ok=True, mode=0o755)
        if not target.exists():
            shutil.copyfile(directory / "payload" / name, target)
        os.chown(target, 0, 0)
        target.chmod(details["mode"])
    if data["component"] == "pathchar":
        executable = prefix / "sbin/pchar"
        os.chown(executable, 0, group_id)
        executable.chmod(0o750)
        subprocess.run(["setcap", "cap_net_raw=ep", str(executable)], check=True)
        # Preserve any previously installed diagnostic executable.
        link = Path("/usr/local/sbin/pchar")
        if not link.exists() and not link.is_symlink():
            link.parent.mkdir(parents=True, exist_ok=True)
            link.symlink_to(executable)
    executable = prefix / (
        "sbin/guacd" if data["component"] == "guacamole-strict" else "sbin/pchar"
    )
    subprocess.run(["ldd", str(executable)], check=True, stdout=subprocess.PIPE)
    flag = "-v" if data["component"] == "guacamole-strict" else "-h"
    subprocess.run(
        [str(executable), flag], check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE
    )
    if data["component"] == "guacamole-strict":
        write_verified_receipt(prefix, data)
    if shutil.which("restorecon"):
        subprocess.run(["restorecon", "-RF", str(prefix)], check=True)
    print(
        "Native dependency installed at "
        + str(prefix)
        + ". Service configuration and HTTPS remain separate."
    )


def main():
    setup.check_python_runtime()
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["build", "install", "verify"])
    parser.add_argument("--component", choices=list(PROFILES))
    parser.add_argument("--bundle", required=True)
    parser.add_argument(
        "--web-group", default="apache" if Path("/etc/redhat-release").exists() else "www-data"
    )
    args = parser.parse_args()
    if args.action == "build":
        if not args.component:
            parser.error("build requires --component")
        result = build(args.component, args.bundle)
        print(
            json.dumps(
                {
                    "component": result["component"],
                    "files": len(result["files"]),
                    "target": result["target"],
                }
            )
        )
    elif args.action == "verify":
        target = setup.os_info()
        data = verify_bundle(args.bundle, target)
        verify_payload_architecture(args.bundle, data, target)
        print(json.dumps(data["target"]))
    else:
        install(args.bundle, args.web_group)


if __name__ == "__main__":
    try:
        main()
    except (ValueError, KeyError, OSError, subprocess.CalledProcessError) as error:
        raise SystemExit("Native setup stopped: " + str(error))

