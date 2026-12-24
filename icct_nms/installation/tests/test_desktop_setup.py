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
