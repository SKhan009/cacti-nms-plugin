#!/usr/bin/env python3
"""Create a single-target tar.gz; identical verified RPM bytes are stored once via hard links."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

TARGET = {"family": "rhel", "id": "rhel", "version": "9.4", "arch": "x86_64"}
MEDIA = Path("icct_nms/installation/bundles/media")
SELECTED = MEDIA / "rhel-9.4-x86_64"
ROOT_NAME = "cacti-nms-plugin-rhel-9.4-x86_64"


def digest(path):
    with path.open("rb") as stream:
        sha = hashlib.sha256()
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            sha.update(block)
        return sha.hexdigest()


def verify_media(root):
    selected = root / SELECTED
    audit = json.loads((selected / "audit.json").read_text())
    if audit["target"] != TARGET or audit["repository_rpm_signatures"] != "verified":
        raise ValueError("Expected audited RHEL 9.4 x86_64 media.")
    manifest = json.loads((root / "icct_nms/installation/dependencies.json").read_text())
    expected = {"base": selected / "packages/bundle.json"}
    expected.update({name: selected / "components" / name / "bundle.json"
                     for name, spec in manifest["optional_components"].items()
                     if spec["packages"]["rhel"]})
    files = {}
    for name, path in expected.items():
        data = json.loads(path.read_text())
        if data["target"] != TARGET or len(data["files"]) != audit["profiles"][name]:
            raise ValueError("Invalid package profile: " + name)
        for filename, sha in data["files"].items():
            if Path(filename).name != filename or not filename.endswith(".rpm"):
                raise ValueError("Invalid RPM name: " + filename)
            rpm = path.parent / filename
            if rpm.is_symlink() or digest(rpm) != sha:
                raise ValueError("RPM checksum mismatch: " + str(rpm))
            files[rpm] = sha
    for component in ("guacamole-strict", "pathchar"):
        path = selected / "native" / component / "native.json"
        data = json.loads(path.read_text())
        if data["target"] != TARGET or data["component"] != component:
            raise ValueError("Invalid native bundle: " + component)
        for name, item in data["files"].items():
            rel = Path(name)
            if rel.is_absolute() or ".." in rel.parts:
                raise ValueError("Invalid native path: " + name)
            native = path.parent / "payload" / rel
            if native.is_symlink() or digest(native) != item["sha256"]:
                raise ValueError("Native checksum mismatch: " + name)
    if len(set(files.values())) != audit["unique_rpms"]:
        raise ValueError("Unique RPM count differs from the completed audit.")
    if set(files) != set(selected.rglob("*.rpm")):
        raise ValueError("Unexpected unmanifested RPMs in the target tree.")
    return files


def copy_target(repo, target):
    tracked = subprocess.check_output(["git", "-C", str(repo), "ls-files", "-z"]).split(b"\0")
    for raw in tracked:
        if not raw:
            continue
        rel = Path(os.fsdecode(raw))
        if rel.is_relative_to(MEDIA) and not rel.is_relative_to(SELECTED):
            continue
        if rel.parts[0] == ".github":
            continue
        source, dest = repo / rel, target / rel
        if source.is_symlink() or not source.is_file():
            raise ValueError("Unexpected non-regular tracked file: " + str(rel))
        dest.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(source, dest)


def deduplicate(files):
    previous = {}
    for rpm, sha in sorted(files.items()):
        if sha in previous:
            rpm.unlink()
            os.link(previous[sha], rpm)
        else:
            previous[sha] = rpm
    return len(previous)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    repo, output = args.repo.resolve(), args.output.resolve()
    if output.exists() or output.with_suffix(output.suffix + ".sha256").exists():
        raise ValueError("Choose a new output filename.")
    output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix="icct-compact-") as work:
        work = Path(work)
        target = work / ROOT_NAME
        copy_target(repo, target)
        files = verify_media(target)
        count = deduplicate(files)
        print(f"Verified {len(files)} RPM paths; {count} unique RPMs stored.", flush=True)
        # GNU tar preserves hard links without duplicating their payload bytes.
        subprocess.run(["tar", "-czf", str(output), "-C", str(work), ROOT_NAME], check=True)
        extracted = work / "verify"
        extracted.mkdir()
        subprocess.run(["tar", "-xzf", str(output), "-C", str(extracted)], check=True)
        extracted_root = extracted / ROOT_NAME
        verified = verify_media(extracted_root)
        if len(verified) != len(files):
            raise ValueError("Extracted archive lost RPM paths.")
        if len({(p.stat().st_dev, p.stat().st_ino) for p in verified}) != count:
            raise ValueError("Archive failed to preserve RPM hard links.")
        subprocess.run(["python3", str(extracted_root / "install.py"), "--platform-info"], check=True)
        if (extracted_root / MEDIA / "packages/bundle.json").exists():
            raise ValueError("Unexpected ARM bundle in compact archive.")
    output.with_suffix(output.suffix + ".sha256").write_text(digest(output) + "  " + output.name + "\n")
    print(f"Verified compact archive: {output.stat().st_size:,} bytes", flush=True)


if __name__ == "__main__":
    main()
