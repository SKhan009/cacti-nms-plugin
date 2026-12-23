"""Host detection, target catalogs and pre-deployment payload checks."""
import contextlib
import io
import json
from pathlib import Path
import struct
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

import build_release
import host_platform
import launcher
import native
import setup


class DynamicPlatform(unittest.TestCase):
    def target(self, version='9.4', arch='x86_64'):
        return dict(family='rhel', id='rhel', version=version, arch=arch)

    def test_build_target_is_detected_not_hardcoded(self):
        for observed in (self.target(), self.target('9.8', 'aarch64'),
                         dict(self.target(), id='rocky')):
            self.assertEqual(build_release.choose_target('auto', observed), observed)
            self.assertEqual(build_release.choose_target(host_platform.target_key(observed), observed), observed)
        with self.assertRaisesRegex(ValueError, 'Build host must match'):
            build_release.choose_target('rhel-9.4-x86_64', self.target('9.8', 'aarch64'))
        with self.assertRaisesRegex(ValueError, 'currently requires'):
            build_release.choose_target('auto', dict(family='debian', id='debian', version='12', arch='x86_64'))

    def test_catalog_reports_only_matching_declared_targets(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            for target in (self.target(), self.target('9.8', 'aarch64')):
                media = root / host_platform.target_key(target) / 'packages'
                media.mkdir(parents=True)
                (media / 'bundle.json').write_text(json.dumps({'target': target}))
            with patch.object(host_platform, 'detect', return_value=self.target()):
                report = host_platform.report(root)
            self.assertEqual(report['matching_media'], [str(root / 'rhel-9.4-x86_64')])
            self.assertEqual(len(report['available_media']), 2)
            self.assertFalse(report['installation_performed'])
            self.assertEqual(launcher.matching_media(root, self.target()), root / 'rhel-9.4-x86_64')

    def test_native_windows_is_detected_without_posix_or_package_operations(self):
        read_text = Path.read_text

        def read_manifest(path, *args, **kwargs):
            if str(path) == '/etc/os-release':
                raise AssertionError('no Linux release file')
            return read_text(path, *args, **kwargs)

        with patch.object(host_platform.platform, 'system', return_value='Windows'), patch.object(
                host_platform.platform, 'machine', return_value='AMD64'), patch.object(
                host_platform.platform, 'version', return_value='10.0.22631'), patch.object(
                Path, 'read_text', new=read_manifest):
            target = host_platform.detect()
            self.assertEqual(target, dict(family='windows', id='windows', version='10.0.22631', arch='x86_64'))
            with self.assertRaisesRegex(ValueError, 'Native Windows collector installation is not implemented'):
                host_platform.linux_target()
            with patch.object(sys, 'argv', ['install.py', '--platform-info']), contextlib.redirect_stdout(io.StringIO()) as out:
                launcher.main()
                report = json.loads(out.getvalue())
            self.assertFalse(report['linux_installer_supported'])
            self.assertEqual(report['target'], target)
            with patch.object(sys, 'argv', ['install.py', '--offline']):
                with self.assertRaisesRegex(ValueError, 'Native Windows collector'):
                    launcher.main()

    def test_rpm_identity_checks_actual_header_and_required_names(self):
        target = self.target()
        path = Path('untrusted-filename.x86_64.rpm')
        for result, message in [('nfdump\taarch64', 'architecture'), ('other\tx86_64', 'lacks requested')]:
            with patch.object(setup.subprocess, 'run', return_value=subprocess.CompletedProcess([], 0, result)):
                with self.assertRaisesRegex(ValueError, message):
                    setup.verify_package_headers([path], target, ['nfdump'])
        with patch.object(setup.subprocess, 'run', return_value=subprocess.CompletedProcess([], 0, 'nfdump\tx86_64')):
            self.assertEqual(setup.verify_package_headers([path], target, ['nfdump']), {('nfdump', 'x86_64')})

    def test_deb_header_uses_native_dpkg_architecture(self):
        target = dict(family='debian', id='debian', version='12', arch='aarch64')
        with patch.object(setup.subprocess, 'run', return_value=subprocess.CompletedProcess(
                [], 0, 'Package: nfdump\nArchitecture: arm64\n')):
            self.assertEqual(setup.verify_package_headers([Path('nfdump.deb')], target, ['nfdump']),
                             {('nfdump', 'arm64')})

    def test_native_payload_checks_libraries_not_just_executable(self):
        with tempfile.TemporaryDirectory() as temp:
            media = Path(temp)
            files = {'sbin/guacd': {}, 'lib/libguac-client-ssh.so': {}}
            for name, machine in zip(files, (62, 183)):
                path = media / 'payload' / name
                path.parent.mkdir(parents=True)
                header = bytearray(20)
                header[:6] = b'\x7fELF\x02\x01'
                header[18:20] = struct.pack('<H', machine)
                path.write_bytes(header)
            with self.assertRaisesRegex(ValueError, 'libguac-client-ssh.so'):
                native.verify_payload_architecture(media, {'component': 'guacamole-strict', 'files': files}, self.target())

    def test_dnf_download_is_pinned_to_detected_release_and_cpu(self):
        with tempfile.TemporaryDirectory() as temp:
            def download(command):
                self.assertIn('--releasever=9.4', command)
                self.assertIn('--forcearch=x86_64', command)
                (Path(command[command.index('--destdir') + 1]) / 'test.rpm').write_bytes(b'fixture')
            with patch.object(setup, 'run', side_effect=download):
                setup.download_bundle(Path(temp) / 'media', self.target())


if __name__ == '__main__':
    unittest.main()
