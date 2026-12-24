"""Run with python3 -m unittest discover -s icct_nms/installation/tests."""
import hashlib
import json
from pathlib import Path
import shutil
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import MagicMock, patch
import zipfile

INSTALL = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(INSTALL / "cli"))
import deploy
import host_platform
import native
import offline_rpm
import package

MEDIA = INSTALL / "bundles/media/rhel-9.4-x86_64"
STRICT = "guacamole-strict"
LIBRARY = "lib/libguac-client-ssh.so"
TARGET = dict(family="rhel", id="rhel", version="9.4", arch="x86_64")


class NativeRecovery(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.work = Path(tmp.name)
        self.bundle = self.work / "native" / STRICT
        shutil.copytree(MEDIA / "native" / STRICT, self.bundle)
        self.library = self.bundle / "payload" / LIBRARY
        self.original = self.library.read_bytes()

    def test_intact_and_missing_and_damaged(self):
        self.assertEqual(host_platform.matching_media(MEDIA.parent, TARGET), MEDIA)
        self.assertEqual(native.package_payload(self.bundle, TARGET)[1][LIBRARY], self.original)
        self.library.unlink()
        with self.assertRaisesRegex(ValueError, "Missing native payload"):
            native.verify_bundle(self.bundle, TARGET)
        self.assertEqual(native.package_payload(self.bundle, TARGET)[1][LIBRARY], self.original)
        self.assertFalse(self.library.exists())
        self.library.write_bytes(b"truncated")
        self.assertEqual(native.package_payload(self.bundle, TARGET)[1][LIBRARY], self.original)
        self.assertEqual(self.library.read_bytes(), b"truncated")

    def test_only_declared_identical_links(self):
        self.library.unlink()
        self.library.symlink_to(self.library.name + ".0")
        self.assertEqual(native.package_payload(self.bundle, TARGET)[1][LIBRARY], self.original)
        with self.assertRaisesRegex(ValueError, "symlink"):
            native.verify_bundle(self.bundle, TARGET)
        for target in ["../../outside", "/tmp/library", "libguac.so", "unknown.so"]:
            self.library.unlink()
            self.library.symlink_to(target)
            with self.assertRaisesRegex(ValueError, "symlink"):
                native.package_payload(self.bundle, TARGET)

    def test_no_verified_copy_and_wrong_architecture(self):
        with self.assertRaisesRegex(ValueError, "CPU differs"):
            native.package_payload(self.bundle, dict(TARGET, arch="aarch64"))
        for path in self.library.parent.glob(self.library.name + "*"):
            path.unlink()
        with self.assertRaisesRegex(ValueError, "No verified native library copy"):
            native.package_payload(self.bundle, TARGET)
        # A matching digest cannot make an ARM binary valid for x86_64.
        wrong = self.original[:18] + b"\xb7\x00" + self.original[20:]
        self.library.write_bytes(wrong)
        spec = self.bundle / "native.json"
        data = json.loads(spec.read_text())
        for name, details in data["files"].items():
            if name.startswith(LIBRARY):
                details["sha256"] = hashlib.sha256(wrong).hexdigest()
        spec.write_text(json.dumps(data))
        with self.assertRaisesRegex(ValueError, "ELF architecture"):
            native.package_payload(self.bundle, TARGET)

    def test_modified_rpm_rejected_before_extraction(self):
        shutil.rmtree(self.library.parent)
        rpm = self.work / "components" / STRICT
        shutil.copytree(MEDIA / "components" / STRICT, rpm)
        next(rpm.glob("*.rpm")).write_bytes(b"truncated")
        with self.assertRaisesRegex(ValueError, "changed offline package"):
            native.package_payload(self.bundle, TARGET, rpm)

    @unittest.skipUnless(shutil.which("rpm2archive"), "requires rpm2archive")
    def test_restore_all_libraries_from_real_rpm(self):
        shutil.rmtree(self.library.parent)
        data, payload = native.package_payload(self.bundle, TARGET, MEDIA / "components" / STRICT)
        self.assertEqual(payload[LIBRARY], self.original)
        self.assertEqual(set(payload), set(data["files"]))
        self.assertFalse(self.library.parent.exists())

    def test_reinstall_repairs_code_traversal_only(self):
        root = self.work / "cacti"
        (root / "include").mkdir(parents=True)
        (root / "include/cli_check.php").touch()
        plugin = root / "plugins/icct_nms"
        code = plugin / "installation/cli"
        private = plugin / "protocols/snmp/mibs/storage"
        code.mkdir(parents=True)
        private.mkdir(parents=True)
        for path in (plugin, code.parent, code, private):
            path.chmod(0o700)
        manifest = {"files": ["icct_nms/installation/cli/deploy.py"]}
        deploy.copy_source(INSTALL.parent.parent, root, manifest, self.work / "backup")
        for path in (plugin, code.parent, code):
            self.assertEqual(path.stat().st_mode & 0o777, 0o711)
        self.assertEqual(private.stat().st_mode & 0o777, 0o700)

    def test_release_and_staging_preserve_shared_packages(self):
        # Exercise real manifests and native bytes, using small stand-ins for the OS RPMs.
        shutil.copytree(MEDIA / "native/pathchar", self.work / "native/pathchar")
        self.library.unlink()
        catalog = {}
        profiles = [None] + [k for k, v in package.setup.MANIFEST["optional_components"].items()
                             if v["packages"]["rhel"]]
        for profile in profiles:
            rel = "components/" + profile if profile else "packages"
            directory = self.work / rel
            directory.mkdir(parents=True)
            data = json.loads((MEDIA / rel / "bundle.json").read_text())
            for name in data["files"]:
                if not (self.work / "packages" / name).is_file():
                    (directory / name).write_bytes(name.encode())
                catalog[name] = data["files"][name] = hashlib.sha256(name.encode()).hexdigest()
            (directory / "bundle.json").write_text(json.dumps(data))
        shutil.copytree(MEDIA / "https", self.work / "https")
        archive = self.work / "release.zip"
        manifest = package.build_archive(INSTALL.parent, archive, media=self.work)
        self.assertTrue(manifest["complete_media"])
        self.assertEqual(len(catalog) + 6, sum(k.endswith(".rpm") for k in manifest["files"]))
        release = self.work / "release"
        with zipfile.ZipFile(archive) as stream:
            stream.extractall(release)
        deploy.verify_release(release)
        media = deploy.stage_offline_media(release, self.work / "staged", manifest, package.MEDIA_PREFIX)
        native.verify_bundle(media / "native" / STRICT, TARGET)
        self.assertEqual(len(package.setup.https_adapter().files(media, TARGET)), 6)
        components = {name: media / "components" / name for name in profiles if name}
        with patch.object(package.setup, "resolve_rpms") as resolve, patch.object(
                package.setup, "unmanaged_runtime", return_value=False):
            package.setup.offline_profiles(TARGET, media / "packages", components, preview=True)
        resolve.assert_called_once()
        files, names, target = resolve.call_args.args
        self.assertEqual({path.name for path in files}, set(catalog))
        self.assertEqual(target, TARGET)
        self.assertTrue(resolve.call_args.kwargs["preview"])
        self.assertIn("libwebp", names)
        for profile in profiles:
            self.assertTrue(set(package.setup.runtime_packages(TARGET, profile)) <= set(names))


class OfflineTransaction(unittest.TestCase):
    def run_transaction(self, preview, installed, added, after, removed=()):
        def packages(names):
            return [SimpleNamespace(name=name, arch="x86_64") for name in names]

        dnf = MagicMock()
        before, check = MagicMock(), MagicMock()
        dnf.Base.return_value.__enter__.side_effect = [before, check]
        before.sack.query.return_value.installed.return_value = packages(installed)
        before.add_remote_rpms.return_value = packages(["php-cli", "libwebp"])
        before.transaction.install_set = packages(added)
        before.transaction.remove_set = packages(removed)
        check.sack.query.return_value.installed.return_value = packages(after)
        rpm = next((MEDIA / "components" / STRICT).glob("*.rpm"))
        with patch.dict(sys.modules, dnf=dnf):
            planned = offline_rpm.install_missing([rpm], ["php-cli", "libwebp"], TARGET, preview)
        before.fill_sack.assert_called_once_with(load_system_repo=True, load_available_repos=False)
        return planned, before

    def test_fresh_preview_and_reinstall(self):
        names = ["php-cli", "libwebp"]
        planned, base = self.run_transaction(True, [], names, [])
        self.assertEqual(planned, sorted(names))
        base.do_transaction.assert_not_called()
        planned, base = self.run_transaction(False, ["php-cli"], ["libwebp"], names)
        self.assertEqual(planned, ["libwebp"])
        base.do_transaction.assert_called_once()
        planned, base = self.run_transaction(False, names, [], names)
        self.assertEqual(planned, [])
        base.do_transaction.assert_not_called()

    def test_replacement_and_incomplete_install_rejected(self):
        with self.assertRaisesRegex(ValueError, "replace installed"):
            self.run_transaction(False, ["php-cli"], ["libwebp"], [], ["php-cli"])
        with self.assertRaisesRegex(ValueError, "missing after"):
            self.run_transaction(False, ["php-cli"], ["libwebp"], ["php-cli"])


if __name__ == "__main__":
    unittest.main()
