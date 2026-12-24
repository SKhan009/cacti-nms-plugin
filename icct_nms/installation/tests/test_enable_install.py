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

    def test_fresh_copied_config_all_owners(self):
        config = self.root / 'ssh.config.local.json'
        existing = dict(origin='https://old', master_key='/var/lib/test/master.key', store_dir='/var/lib/test/secrets')
        desired = dict(existing, origin='https://localhost')
        config.write_text(json.dumps(existing))
        state, units, saved = [self.root / k for k in ('state', 'units', 'saved')]
        real = Path.lstat
        for owner in (0, 1000, 1234):
            with self.subTest(owner=owner):
                def owned(path):
                    info = real(path)
                    if path == config:
                        return SimpleNamespace(st_uid=owner, st_mode=info.st_mode)
                    if path == saved:
                        return SimpleNamespace(st_uid=0, st_mode=info.st_mode)
                    return info
                with patch.object(Path, 'lstat', owned):
                    self.ssh.reconcile_local_config(config, existing, desired, state, units, saved)
                    self.assertEqual(json.loads(config.read_text()), existing)
        self.assertEqual(len(list(saved.iterdir())), 3)

    def test_ssh_config_replaces_even_identical_inode(self):
        config = self.root / "ssh.config.local.json"
        config.write_text('{"origin":"https://host"}')
        config.chmod(0o666)
        with config.open("r+") as stale:
            self.ssh.write_managed(config, '{"origin":"https://host"}')
            stale.seek(0)
            stale.write("changed")
            stale.flush()
        self.assertEqual(config.read_text(), '{"origin":"https://host"}')
        self.assertEqual(config.stat().st_mode & 0o777, 0o600)

    def test_select_exact_legacy_catalog(self):
        target = dict(id='rhel', family='rhel', arch='x86_64', version='9.4')
        catalog = self.root / "catalog"
        selected = catalog / 'rhel-9.4-x86_64'
        for location, spec in ((catalog, dict(target, arch='aarch64')), (selected, target)):
            (location / 'packages').mkdir(parents=True)
            (location / 'packages/bundle.json').write_text(json.dumps({'target': spec}))
        config = {'media': str(catalog)}
        with patch.object(runner, 'STATE', self.root), patch.object(runner, 'require_root_path'), \
                patch.object(runner, 'verify_available_media') as verify:
            self.assertEqual(runner.select_runner_media(config, target), selected)
            verify.assert_called_once_with(selected, target)
            self.assertEqual(json.loads((self.root / 'config.json').read_text())['media'], str(selected))
            self.assertEqual(selected.stat().st_mode & 0o777, 0o700)
            self.assertEqual(runner.select_runner_media(config, target), selected)
            verify.assert_called_once()

    def test_untrusted_media_not_promoted(self):
        target = dict(id='rhel', family='rhel', arch='x86_64', version='9.4')
        catalog = self.root / "catalog"
        catalog.mkdir()
        with patch.object(runner, 'require_root_path', side_effect=ValueError('non-root writes')), \
                patch.object(runner, 'verify_available_media') as verify:
            with self.assertRaisesRegex(ValueError, 'non-root writes'):
                runner.select_runner_media({'media': str(catalog)}, target)
            verify.assert_not_called()
            self.assertNotEqual(catalog.stat().st_mode & 0o777, 0o700)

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
        config = dict(uid=os.getuid(), gid=os.getgid(), root=str(self.root), media=str(media), full_activation=True, ssh={'origin':'https://localhost'})
        runner.write_json(self.root / 'config.json', config)
        target = dict(id='rhel', family='rhel', arch='x86_64', version='9.4')
        with ExitStack() as stack:
            stack.enter_context(patch.object(runner, 'STATE', self.root))
            for name in ('require_private_media', 'native_media', 'current_syslog_port', 'installed_packages',
                         'external_installations', 'package_versions', 'removable_packages'):
                stack.enter_context(patch.object(runner, name, return_value={}))
            stack.enter_context(patch.object(runner, 'adopt_bundled_media', return_value=media))
            stack.enter_context(patch.object(activation, 'validate_service_inputs'))
            repair = stack.enter_context(patch.object(runner, 'repair_release_files',return_value=['setup.php']))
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
                self.assertEqual(job.get('verified_setup',False),allowed)
                self.assertEqual(repair.call_count, int(allowed))
                self.assertEqual(install.call_count, int(allowed))
                self.assertEqual(native_install.call_count, 2 * int(allowed))
                self.assertEqual(start.call_count, int(allowed))

    def test_prepare_discovers_local_origin_and_preserves_it_for_receiver_updates(self):
        args = SimpleNamespace(prepare_enable=True, ssh_origin=None, ssh_service_user='icct-nms-ssh',
                               ssh_state_directory='/var/lib/icct-nms-ssh', ssh_guacd_port=4823)
        target = dict(id='rhel', version='9.4', arch='x86_64', family='rhel')
        with patch.object(setup, 'https_adapter') as factory:
            adapter = factory.return_value
            adapter.auto_origin.return_value = 'https://192.0.2.7'
            adapter.endpoint.return_value = ('192.0.2.7', 443, 'IP:192.0.2.7')
            settings = runner.activation_settings(args, target)
            adapter.local_interface.assert_called_once_with('192.0.2.7')
            self.assertTrue(settings['full_activation'])
            self.assertEqual(settings['ssh']['origin'], 'https://192.0.2.7')
            args.prepare_enable = False
            self.assertEqual(runner.activation_settings(args, target, dict(settings, media='old')), settings)
            self.assertEqual(runner.activation_settings(args, target), {})
            args.prepare_enable = True
            adapter.local_interface.side_effect = ValueError('not local')
            with self.assertRaisesRegex(ValueError, 'not local'):
                runner.activation_settings(args, target)

    def test_enable_uses_admin_origin(self):
        config = dict(root=str(self.root), media=str(self.root), uid=1, gid=1, ssh=dict(
            origin='https://host', service_user='icct-nms-ssh', state_directory='/var/lib/icct-nms-ssh', guacd_port=4823))
        with patch.object(activation, 'validate_service_inputs', return_value=(self.root, self.root)), patch.object(
                setup, 'run'), patch.object(setup, 'receiver_services'), patch.object(setup, 'configure_peer_discovery'), patch.object(
                setup, 'services'), patch.object(setup, 'configure_ssh') as ssh:
            with patch.object(setup, 'https_adapter') as factory, patch.object(activation, 'enabled', return_value=True):
                activation.provision_services(config, dict(id='rhel', version='9.4', arch='x86_64'))
                factory.return_value.configure.assert_called_once_with('https://host')
                factory.return_value.check_access.assert_called_once_with('https://host', repair=True)
            self.assertEqual(ssh.call_args.kwargs['origin'], 'https://host')
            self.assertEqual(ssh.call_args.kwargs['bundles'], [str(self.root / 'native/guacamole-strict')])


class WorkerUpdate(unittest.TestCase):
    def test_release_snapshot_and_rollback(self):
        import hashlib
        plugin = Path(__file__).resolve().parents[2]
        manifest = json.loads((plugin/'installation/runner-release.json').read_text())
        self.assertEqual(manifest['version'],runner.RUNNER_VERSION)
        self.assertEqual(manifest['files'], {name:hashlib.sha256((plugin/name).read_bytes()).hexdigest()
                                             for name in runner.WORKER_FILES})
        with tempfile.TemporaryDirectory() as tmp, patch.object(runner,'STATE',Path(tmp)):
            pointer = Path(tmp)/'active-worker.json'
            with self.assertRaises(ValueError):
                runner.refresh_worker(plugin, '1.4.100')
            with patch.object(activation,'protected_file') as protect:
                with self.assertRaises(ValueError):
                    runner.refresh_worker(plugin, '99.0.0')
                with patch.object(runner.subprocess,'run',side_effect=OSError('check failed')):
                    with self.assertRaises(OSError):
                        runner.refresh_worker(plugin, '1.4.100')
                self.assertFalse(pointer.exists())
                version = runner.refresh_worker(plugin,'1.4.100')
                self.assertEqual(version,runner.RUNNER_VERSION)
                self.assertEqual(json.loads(pointer.read_text())['version'], version)
                for name in runner.WORKER_FILES:
                    protect.assert_any_call(plugin/name)
                self.assertEqual(runner.refresh_worker(plugin,version),version)

    def test_update_requires_full_enabled_runner(self):
        import os
        with tempfile.TemporaryDirectory() as tmp, patch.object(runner,'STATE',Path(tmp)), \
                patch.object(runner,'work'), patch.object(runner,'refresh_worker') as refresh, \
                patch.object(activation,'enabled',return_value=False):
            root=Path(tmp)
            (root/'requests').mkdir()
            (root/'public').mkdir()
            job=root/'requests/activation.json'
            config=dict(uid=os.getuid(),root=tmp)
            runner.write_json(job,dict(id='1'*32,action='activate',target='all'))
            runner.dispatch_worker(config,{})
            refresh.assert_not_called()
            config.update(full_activation=True,ssh=True)
            runner.dispatch_worker(config,{})
            refresh.assert_not_called()
            self.assertFalse(job.exists())
            self.assertEqual(json.loads((root/'public/status.json').read_text())['job']['status'],'failed')

    def test_changed_candidate_preserves_active_pointer(self):
        import shutil
        plugin = Path(__file__).resolve().parents[2]
        with tempfile.TemporaryDirectory() as tmp, patch.object(runner,'STATE',Path(tmp)), \
                patch.object(activation,'protected_file'):
            copy=Path(tmp)/'plugin'
            for name in (*runner.WORKER_FILES, 'installation/runner-release.json'):
                (copy/name).parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(plugin/name,copy/name)
            pointer=Path(tmp)/'active-worker.json'
            runner.write_json(pointer,dict(version='1.4.100'))
            (copy/'installation/cli/setup.py').write_text('changed')
            with self.assertRaisesRegex(ValueError,'Incomplete runner update'):
                runner.refresh_worker(copy,'1.4.100')
            self.assertEqual(json.loads(pointer.read_text())['version'],'1.4.100')


class ReleasePermissionRepair(unittest.TestCase):
    def setUp(self):
        import shutil
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.plugin = Path(tmp.name)
        source = Path(__file__).resolve().parents[2]
        for name in (*runner.REPAIR_FILES, 'installation/runner-release.json'):
            out = self.plugin / name
            out.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(source / name, out)
        self.entry = self.plugin / 'setup.php'
        self.entry.chmod(0o666)
        self.inode = self.entry.stat().st_ino

    def test_untrusted_catalog_prevents_all_writes(self):
        with self.assertRaises(ValueError):
            runner.repair_release_files(self.plugin)
        self.assertEqual(self.entry.stat().st_ino, self.inode)

    def repair_fixture(self):
        # The CI temporary tree is unprivileged. Simulate the trusted parent
        # and ownership operations, but exercise real digests and file replacement.
        with patch.object(activation, 'protected_file'), patch.object(runner,'require_root_path'), \
                patch.object(runner.os,'fchown') as owner, patch.object(runner.shutil,'which',return_value=None):
            changed = runner.repair_release_files(self.plugin)
            self.assertTrue(owner.called)
            return changed

    def test_repair_replaces_inode_and_preserves_upload(self):
        original = self.entry.read_bytes()
        upload = self.plugin/'other.txt'
        upload.write_text('untouched')
        with self.entry.open('r+b') as old:
            self.assertIn('setup.php',self.repair_fixture())
            old.write(b'changed')
        self.assertEqual(self.entry.read_bytes(),original)
        self.assertEqual(self.entry.stat().st_mode & 0o777,0o644)
        self.assertNotEqual(self.entry.stat().st_ino,self.inode)
        self.assertEqual(upload.read_text(),'untouched')

    def test_bad_digest_or_link_stops_before_repair(self):
        last = self.plugin/runner.REPAIR_FILES[-1]
        last.write_bytes(b'bad')
        with self.assertRaisesRegex(ValueError, 'bytes changed'):
            self.repair_fixture()
        self.assertEqual(self.entry.stat().st_ino,self.inode)
        last.unlink()
        last.symlink_to(self.entry)
        with self.assertRaisesRegex(ValueError,'regular release file'):
            self.repair_fixture()
        self.assertEqual(self.entry.stat().st_ino,self.inode)


if __name__ == '__main__':
    unittest.main()
