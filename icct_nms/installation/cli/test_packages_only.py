import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch
import zipfile

import package
import packages_only as installer


class StandalonePackages(unittest.TestCase):
    target = dict(family='rhel', id='rhel', version='9.4', arch='x86_64')

    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.media = Path(self.temporary.name) / 'media'
        for profile in installer.profiles():
            component = None if profile == 'base' else profile
            directory = self.media / ('packages' if component is None else 'components/' + profile)
            directory.mkdir(parents=True)
            # Deliberately share one closure RPM across every profile.
            payload = directory / 'fixture.rpm'
            payload.write_bytes(b'test fixture; never installed')
            (directory / 'bundle.json').write_text(json.dumps(dict(
                format=1, target=self.target, component=component,
                packages=installer.setup.component_packages(self.target, component),
                files={payload.name: hashlib.sha256(payload.read_bytes()).hexdigest()})))

    def test_compact_archive_reuses_verified_base_without_duplicate_members(self):
        for copy in (self.media / 'components').glob('*/fixture.rpm'):
            copy.unlink()
        files, _ = installer.verified_packages(self.media, self.target, installer.profiles())
        self.assertEqual(files, [self.media / 'packages/fixture.rpm'])
        output = self.media.parent / 'compact.zip'
        package.build_dependencies_archive(package.ROOT, output, self.media)
        with zipfile.ZipFile(output) as archive:
            self.assertEqual(len([n for n in archive.namelist() if n.endswith('.rpm')]), 1)
            archive.extractall(self.media.parent / 'expanded')
        restored = self.media.parent / 'expanded' / package.MEDIA_PREFIX
        self.assertEqual(len(installer.verified_packages(restored, self.target, installer.profiles())[0]), 1)

    def test_compact_media_rejects_mismatched_or_unsafe_base(self):
        component = self.media / 'components/transfer'
        copy = component / 'fixture.rpm'
        copy.unlink()
        manifest = self.media / 'packages/bundle.json'
        original = json.loads(manifest.read_text())
        for edit in (dict(target=dict(self.target, arch='aarch64')), dict(files={}),
                     dict(files={'fixture.rpm': '0' * 64})):
            manifest.write_text(json.dumps(dict(original, **edit)))
            with self.assertRaises(ValueError):
                installer.setup.verify_bundle(component, self.target, 'transfer')
        manifest.write_text(json.dumps(original))
        copy.symlink_to(self.media / 'missing')
        with self.assertRaises(ValueError):
            installer.setup.verify_bundle(component, self.target, 'transfer')
        copy.unlink()
        (self.media / 'packages/fixture.rpm').write_bytes(b'corrupt')
        with self.assertRaises(ValueError):
            installer.setup.verify_bundle(component, self.target, 'transfer')

    def test_all_is_default_and_shared_packages_are_deduplicated(self):
        selected = installer.selected_profiles(None)
        self.assertEqual(selected, installer.profiles())
        files, names = installer.verified_packages(self.media, self.target, selected)
        self.assertEqual(len(files), 1)
        self.assertIn('nfdump', names)
        self.assertIn('icct-nms-pathchar', names)
        self.assertIn('icct-nms-guacamole-strict', names)
        self.assertEqual(installer.selected_profiles(['ntp', 'ntp']), ['ntp'])
        with self.assertRaises(ValueError):
            installer.selected_profiles(['all', 'ntp'])

    def test_wrong_platform_and_missing_or_corrupt_last_profile_stop_before_transaction(self):
        last = self.media / 'components/transfer/fixture.rpm'
        for target in [dict(self.target, arch='aarch64'), self.target]:
            if target == self.target:
                last.write_bytes(b'corrupt')
            with patch.object(installer.setup, 'os_info', return_value=target), patch.object(
                    installer.offline_rpm, 'install_missing') as install:
                with self.assertRaises(ValueError):
                    installer.execute(self.media, None, preview=False)
                install.assert_not_called()
        (last.parent / 'bundle.json').unlink()
        with self.assertRaisesRegex(ValueError, 'Missing offline profile transfer'):
            installer.verified_packages(self.media, self.target, installer.profiles())

    def test_plan_and_install_use_one_transaction_without_application_setup(self):
        for preview in (True, False):
            with (patch.object(installer.setup, 'os_info', return_value=self.target),
                  patch.object(installer.os, 'geteuid', return_value=0),
                  patch.object(installer, 'validate_rpms'),
                  patch.object(installer, 'preserve_unmanaged_runtimes'),
                  patch.object(installer.setup, 'run') as configure,
                  patch.object(installer.offline_rpm, 'install_missing') as install):
                installer.execute(self.media, ['ntp'], preview=preview)
                install.assert_called_once()
                self.assertEqual(install.call_args.args[1], ['chrony'])
                self.assertEqual(install.call_args.kwargs, {'preview': preview})
                configure.assert_not_called()

    def test_rpm_headers_reject_wrong_architecture_and_conflicting_versions(self):
        for headers in [('test\taarch64\ttest-1.aarch64',),
                        ('test\tx86_64\ttest-1.x86_64', 'test\tx86_64\ttest-2.x86_64')]:
            with patch.object(installer.subprocess, 'run', side_effect=[
                    SimpleNamespace(stdout=header) for header in headers]):
                with self.assertRaises(ValueError):
                    installer.validate_rpms([Path(str(i) + '.rpm') for i in range(len(headers))], self.target)

    def test_existing_unmanaged_native_runtime_is_preserved(self):
        with patch.object(installer.Path, 'exists', return_value=True), patch.object(
                installer.subprocess, 'run', return_value=SimpleNamespace(returncode=1)):
            with self.assertRaisesRegex(ValueError, 'managed outside RPM'):
                installer.preserve_unmanaged_runtimes(['pathchar'])

    def test_tools_archive_has_no_application_and_runs_without_cacti(self):
        output = Path(self.temporary.name) / 'tools.zip'
        result = package.build_dependencies_archive(package.ROOT, output)
        self.assertFalse(result['complete_package_media'])
        self.assertIsNone(result['target'])
        with zipfile.ZipFile(output) as archive:
            self.assertIsNone(archive.testzip())
            self.assertNotIn('icct_nms/setup.php', archive.namelist())
            self.assertFalse(any(name.endswith('.rpm') for name in archive.namelist()))
            self.assertIn('TOOLS ONLY', archive.read('INSTALL-PACKAGES.txt').decode())
            archive.extractall(Path(self.temporary.name) / 'unpacked')
        executed = subprocess.run([sys.executable, str(Path(self.temporary.name) /
                                  'unpacked/install-packages.py'), 'list'], capture_output=True, text=True)
        self.assertEqual(executed.returncode, 0, executed.stderr)
        self.assertEqual(executed.stdout.splitlines(), installer.profiles())

    def test_media_archive_includes_all_verified_profiles(self):
        output = Path(self.temporary.name) / 'packages.zip'
        result = package.build_dependencies_archive(package.ROOT, output, self.media)
        self.assertTrue(result['complete_package_media'])
        self.assertEqual(result['target'], self.target)
        with zipfile.ZipFile(output) as archive:
            for name, expected in result['files'].items():
                self.assertEqual(hashlib.sha256(archive.read(name)).hexdigest(), expected)
            self.assertEqual(sum(name.endswith('/bundle.json') for name in archive.namelist()), len(installer.profiles()))
        with self.assertRaises(ValueError):
            package.build_dependencies_archive(package.ROOT, output, self.media)


if __name__ == '__main__':
    unittest.main()
