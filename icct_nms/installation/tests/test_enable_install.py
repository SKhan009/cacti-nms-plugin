"""Non-privileged tests for the Cacti Enable worker."""
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch, MagicMock
from types import SimpleNamespace

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'cli'))
import setup
import activation
import package_runner as runner
import deploy


class EnableInstall(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.ssh = setup.ssh_adapter()

    def test_inactive_copy_preserved_but_live_state_blocked(self):
        config = self.root / 'ssh.config.local.json'
        existing = {'origin': 'https://old'}
        config.write_text(json.dumps(existing))
        new = dict(origin='https://new', master_key='/var/lib/test/master.key', store_dir='/var/lib/test/secrets')
        state, units, saved = [self.root / k for k in ('state', 'units', 'saved')]
        info = config.stat()
        real = Path.lstat
        def owned(path):
            if path in (config, saved):
                return SimpleNamespace(st_uid=0, st_mode=info.st_mode)
            return real(path)
        config.chmod(0o644)
        with patch.object(Path, 'lstat', owned):
            self.ssh.reconcile_local_config(config, existing, new, state, units, saved)
            backup, = saved.iterdir()
            self.assertEqual(backup.stat().st_mode & 0o777, 0o600)
            self.assertEqual(backup.read_bytes(), config.read_bytes())
            for extra in ({'master_key': '/etc/other'}, {'unexpected': 1}):
                with self.assertRaises(ValueError):
                    self.ssh.reconcile_local_config(config, dict(existing, **extra), new, state, units, saved)
            state.mkdir()
            with self.assertRaises(ValueError):
                self.ssh.reconcile_local_config(config, existing, new, state, units, saved)
            self.ssh.write_managed(config, json.dumps(new))
            self.assertFalse(config.with_name(config.name + '.before-icct-ssh').exists())
            self.assertEqual(config.stat().st_mode & 0o777, 0o600)

    def test_only_local_repos(self):
        (self.root / 'repodata').mkdir()
        (self.root / 'repodata/repomd.xml').touch()
        (self.root / 'test.repo').write_text('[online]\nbaseurl=https://example.org\n'
            '[offline]\nbaseurl=' + self.root.as_uri() + '\n[disabled]\nenabled=0\nbaseurl=' + self.root.as_uri())
        with patch.object(activation, 'protected_file'):
            self.assertEqual(list(activation.local_repositories(self.root)), [self.root.as_uri()])

    def test_ssl_rejects_replacement_and_untrusted_packages(self):
        dnf = MagicMock()
        b = dnf.Base.return_value.__enter__.return_value
        b.sack.query.return_value.installed.return_value = []
        b.transaction.install_set = [SimpleNamespace(name='mod_ssl', localPkg=lambda: __file__)]
        b.transaction.remove_set = ['httpd']
        with patch.dict(sys.modules, dnf=dnf), patch.object(activation, 'local_repositories', return_value=['file:///mnt']), \
             patch.object(activation.subprocess, 'run', return_value=SimpleNamespace(returncode=1)):
            with self.assertRaisesRegex(ValueError, 'missing-only'):
                activation.local_mod_ssl()
            b.transaction.remove_set = []
            b.package_signature_check.return_value = (1, 'missing key')
            with self.assertRaisesRegex(ValueError, 'untrusted'):
                activation.local_mod_ssl()
            b.do_transaction.assert_not_called()

    def test_combined_profiles_preserve_receipts(self):
        actual = MagicMock(side_effect=[{'php': ['1']}, {'php': ['1'], 'guacd': ['2']}])
        receipts = {}
        with patch.object(setup, 'offline_profiles', return_value=['guacd']) as install:
            activation.install_profiles({'ssh': {'origin': 'https://host'}}, self.root, {},
                {'base': ['php'], 'guacamole': ['guacd']}, receipts, self.root / 'receipts', actual, runner.write_json)
            self.assertTrue(install.call_args.kwargs['ssh_policy'])
            self.assertEqual(receipts, {'guacd': ['2']})

    def test_prepare_only_provisions_runner(self):
        args = SimpleNamespace(prepare_enable=True, web_user=None, web_group=None, ssh_origin='https://host',
            ssh_service_user='icct-nms-ssh', ssh_state_directory='/var/lib/icct-nms-ssh',
            ssh_guacd_port=4823, local_mod_ssl=True)
        with patch.object(deploy, 'copy_source', return_value=(self.root, None)), patch.object(
                deploy.shutil, 'which', return_value=None), patch.object(deploy.subprocess, 'run') as run:
            deploy.install_release(args, self.root, self.root, self.root, {}, [], None, {})
            run.assert_called_once()
            command = run.call_args.args[0]
            self.assertIn('provision', command)
            self.assertIn('--local-mod-ssl', command)
            self.assertIn(args.ssh_origin, command)
            self.assertNotIn('--enable', command)

    def test_activation_queue_and_disabled_guard(self):
        from contextlib import ExitStack
        import os
        media = self.root / 'media'
        for name in ('public', 'requests', 'media/native/guacamole-strict'):
            (self.root / name).mkdir(parents=True)
        config = dict(uid=os.getuid(), gid=os.getgid(), root=str(self.root), media=str(media), full_activation=True)
        runner.write_json(self.root / 'config.json', config)
        target = dict(id='rhel', family='rhel', arch='x86_64', version='9.4')
        with ExitStack() as stack:
            stack.enter_context(patch.object(runner, 'STATE', self.root))
            for name in ('require_private_media', 'native_media', 'current_syslog_port', 'installed_packages',
                         'external_installations', 'package_versions', 'removable_packages'):
                stack.enter_context(patch.object(runner, name, return_value={}))
            stack.enter_context(patch.object(activation, 'validate_service_inputs'))
            enabled = stack.enter_context(patch.object(activation, 'enabled'))
            install = stack.enter_context(patch.object(activation, 'install_profiles'))
            start = stack.enter_context(patch.object(activation, 'provision_services', return_value=[]))
            native_install = stack.enter_context(patch.object(runner.native, 'install'))
            for allowed in (False, True):
                enabled.return_value = allowed
                runner.write_json(self.root / 'requests/activation.json',
                                  dict(id='a'*32, action='activate', target='all'))
                with patch.object(runner.LOGGER, 'exception'):
                    runner.work(target)
                job = json.loads((self.root / 'public/status.json').read_text())['job']
                self.assertEqual(job['status'], 'complete' if allowed else 'failed', job)
                self.assertEqual(install.call_count, int(allowed))
                self.assertEqual(native_install.call_count, 2 * int(allowed))
                self.assertEqual(start.call_count, int(allowed))

    def test_enable_uses_admin_origin(self):
        config = dict(root=str(self.root), media=str(self.root), uid=1, gid=1, ssh=dict(
            origin='https://host', service_user='icct-nms-ssh', state_directory='/var/lib/icct-nms-ssh', guacd_port=4823))
        with patch.object(activation, 'validate_service_inputs', return_value=(self.root, self.root)), patch.object(
                setup, 'run'), patch.object(setup, 'receiver_services'), patch.object(setup, 'configure_peer_discovery'), patch.object(
                setup, 'services'), patch.object(setup, 'configure_ssh') as ssh:
            activation.provision_services(config, {})
            self.assertEqual(ssh.call_args.kwargs['origin'], 'https://host')
            self.assertEqual(ssh.call_args.kwargs['bundles'], [str(self.root / 'native/guacamole-strict')])


if __name__ == '__main__':
    unittest.main()
