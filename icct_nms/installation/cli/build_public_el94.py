#!/usr/bin/env python3
"""Build an explicitly labeled EL9.4-compatible candidate using public Alma/EPEL RPMs."""
import argparse
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

import build_release
import host_platform
import setup

SOURCE = dict(family="rhel", id="almalinux", version="9.4", arch="x86_64")
DESTINATION = dict(family="rhel", id="rhel", version="9.4", arch="x86_64")
REPOS = ["AlmaLinux 9.4 vault BaseOS", "AlmaLinux 9.4 vault AppStream",
         "AlmaLinux 9.4 vault CRB", "Fedora EPEL 9.4 archive 2024-11-12"]


def reject_or_remove_multilib(media):
    """The public build supports only x86_64/noarch; audit closure after pruning extras."""
    for profile in [None] + setup.repository_components(SOURCE):
        directory = build_release.profile_directory(media, profile)
        path = directory / "bundle.json"
        data = json.loads(path.read_text())
        for file in setup.verify_bundle(directory, SOURCE, profile):
            _, arch, _ = build_release.rpm_identity(file)
            if arch in ("i686", "i386", "i586"):
                print("Removing unnecessary multilib RPM:", file.name, flush=True)
                del data["files"][file.name]
                file.unlink()
            elif arch not in ("x86_64", "noarch"):
                raise ValueError("Unexpected RPM architecture: " + str(file))
        path.write_text(json.dumps(data, indent=2) + "\n")


def verify_repository_signatures(media):
    """Verify third-party RPM signatures against the imported public distributor keys."""
    for profile in [None] + setup.repository_components(SOURCE):
        files = setup.verify_bundle(build_release.profile_directory(media, profile), SOURCE, profile)
        for file in files:
            check = subprocess.run(["rpmkeys", "--checksig", "--verbose", str(file)],
                                   capture_output=True, text=True, check=True)
            lines = check.stdout.splitlines()
            if not any("Signature" in line and line.rstrip().endswith(": OK") for line in lines):
                raise ValueError("Repository RPM has no verified signature: " + str(file))


def destination_manifests(media):
    """Record intended destination separately from actual build and package provenance."""
    for path in sorted([*media.rglob("bundle.json"), *media.rglob("native.json")]):
        data = json.loads(path.read_text())
        if data["target"] != SOURCE:
            raise ValueError("Unexpected actual package build platform: " + str(path))
        data.update(target=DESTINATION, source_target=SOURCE, repository_sources=REPOS,
                    compatibility="EL9.4 public repository candidate; RHEL runtime not validated")
        path.write_text(json.dumps(data, indent=2) + "\n")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output-media", type=Path, required=True)
    args = parser.parse_args()
    destination = args.output_media.resolve()
    if setup.os_info() != SOURCE:
        raise ValueError("Use AlmaLinux 9.4 x86_64; do not spoof /etc/os-release.")
    if destination.exists():
        raise ValueError("Output must not already exist.")
    destination.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix=".icct-el94-", dir=destination.parent) as temp:
        media = Path(temp) / "media"
        build_release.prepare_media(media, SOURCE)
        reject_or_remove_multilib(media)
        verify_repository_signatures(media)
        source_report = build_release.audit(media, SOURCE)
        destination_manifests(media)
        report = build_release.audit(media, DESTINATION)
        report.update(source_target=SOURCE, repository_sources=REPOS,
                      source_dependency_audit=source_report,
                      compatibility="EL9.4 candidate; no live RHEL runtime validation",
                      runtime_tested=False, repository_rpm_signatures="verified")
        (media / "audit.json").write_text(json.dumps(report, indent=2) + "\n")
        # Publish only a fully audited candidate and never overwrite existing media.
        shutil.move(str(media), str(destination))
        print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
