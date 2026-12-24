from types import SimpleNamespace
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('desktop', ROOT / 'cli/desktop_setup.py')
desktop = importlib.util.module_from_spec(spec)
spec.loader.exec_module(desktop)


class DesktopTest(unittest.TestCase):
    def test_untrusted_copy(self):
        with tempfile.TemporaryDirectory() as tmp:
            plugin = Path(tmp)
            file = plugin / 'install.py'
            file.touch(mode=0o644)
            desktop.check_copy(plugin, os.getuid())
            with self.assertRaises(ValueError):
                desktop.check_copy(plugin, os.getuid() + 1)
            file.chmod(0o666)
            with self.assertRaises(ValueError):
                desktop.check_copy(plugin, os.getuid())
            file.unlink()
            file.symlink_to('/etc/passwd')
            with self.assertRaises(ValueError):
                desktop.check_copy(plugin, os.getuid())

    def test_no_browser_execution(self):
        with patch.object(desktop.sys.stdin, 'isatty', return_value=False), patch.object(desktop.subprocess, 'run') as run:
            with self.assertRaises(ValueError):
                desktop.prepare()
            run.assert_not_called()

    def test_local_install_excludes_runtime_and_config(self):
        with tempfile.TemporaryDirectory() as tmp:
            plugin = Path(tmp) / 'plugins/icct_nms'
            media = plugin / desktop.MEDIA
            (media / 'rhel-9.4-x86_64/packages').mkdir(parents=True)
            (media / 'rhel-9.4-x86_64/packages/bundle.json').touch()
            (plugin / 'install.py').touch()
            for rel in desktop.LOCAL:
                (plugin / rel).touch()
            for rel in desktop.RUNTIME:
                (plugin / rel).mkdir(parents=True)
                (plugin / rel).chmod(0o777)
                (plugin / rel / '.htaccess').touch()
            desktop.check_copy(plugin, os.getuid())

            def verify(command, cwd):
                self.assertEqual(cwd, '/')
                self.assertIn('--offline', command)
                self.assertNotIn('--prepare-enable', command)
                self.assertEqual(command[-2:], ['--ssh-origin', 'auto'])
                source = Path(command[3]).parent
                self.assertEqual([p for p in source.rglob('*') if p.is_file()], [source / 'install.py'])
                self.assertEqual(media.stat().st_mode & 0o777, 0o700)
                return desktop.subprocess.CompletedProcess(command, 0)
            with patch.object(desktop.subprocess, 'run', side_effect=verify):
                self.assertEqual(desktop.install(plugin), 0)

    def test_local_prompt_cancel_does_not_install(self):
        with patch.object(desktop.sys.stdin, 'isatty', return_value=True), patch.object(
                desktop, '__file__', str(desktop.PLUGIN / 'installation/cli/desktop_setup.py')), patch.object(
                Path, 'lstat', return_value=SimpleNamespace(st_uid=0, st_mode=0o40755)), patch.object(desktop, 'check_copy'), patch.object(
                desktop.os, 'geteuid', return_value=1000), patch.dict(os.environ, {'DISPLAY': ':0'}), patch.object(
                desktop, 'install') as install, patch.object(desktop.subprocess, 'run') as run:
            run.return_value.returncode = 126
            self.assertEqual(desktop.prepare(), 126)
            self.assertEqual(run.call_args.args[0][:2], ['/usr/bin/pkexec', '--disable-internal-agent'])
            install.assert_not_called()

    def test_transfer(self):
        profile = json.loads((ROOT / 'dependencies.json').read_text())['optional_components']['transfer']
        self.assertEqual(profile['binaries'], ['lftp', 'tftp', 'sftp'])
        self.assertEqual(profile['packages']['debian'], ['lftp', 'tftp-hpa', 'openssh-client'])
        self.assertEqual(profile['packages']['rhel'], ['lftp', 'tftp', 'openssh-clients'])
        media = ROOT / 'bundles/media/rhel-9.4-x86_64'
        if (media / 'audit.json').is_file():
            audit = json.loads((media / 'audit.json').read_text())
            bundle = json.loads((media / 'components/transfer/bundle.json').read_text())
            self.assertEqual(bundle['packages'], profile['packages']['rhel'])
            self.assertEqual(len(bundle['files']), audit['profiles']['transfer'])
            self.assertEqual(len(set(p.name for p in media.rglob('*.rpm'))), audit['unique_rpms'])
