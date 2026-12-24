import hashlib
import json
import os
import subprocess
import sys
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import package_runner as runner


class RuntimeInventory(unittest.TestCase):
    def test_matching_external_rpm_requires_verified_recovery_media(self):
        actual = {'python3-websockets': ['0:14.2-2.el9.noarch:123'],
                  'php-cli': ['0:8.0-1.el9.aarch64:123']}
        versions = {'base': {name: {'installed': ['14.2-2.el9.noarch'],
                                   'bundled': ['14.2-2.el9.noarch']}
                             for name in actual}}
        with (patch.object(runner, 'require_private_media'),
              patch.object(runner, 'verified_media') as verify):
            self.assertEqual(runner.removable_packages(
                actual, {}, {'php-cli'}, versions, Path('/media'), {}), ['python3-websockets'])
            verify.assert_called_once()
            verify.side_effect = ValueError('Hash mismatch')
            self.assertEqual(runner.removable_packages(
                actual, {}, {'php-cli'}, versions, Path('/media'), {}), [])
            verify.side_effect = None
            versions['base']['python3-websockets']['installed'] = ['15.0-1.el9.noarch']
            self.assertEqual(runner.removable_packages(
                actual, {}, {'php-cli'}, versions, Path('/media'), {}), [])

    def test_request_permissions_restore_only_submission_directory(self):
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory)
            requests = state / 'requests'
            requests.mkdir(mode=0o777)
            with (patch.object(runner, 'STATE', state),
                  patch.object(runner.os, 'chown') as owner,
                  patch.object(runner.pwd, 'getpwuid') as account,
                  patch.object(runner, 'run') as run,
                  patch.object(runner.shutil, 'which', return_value='/usr/sbin/restorecon')):
                account.return_value.pw_name = 'apache'
                runner.repair_request_permissions({'uid': 48})
                owner.assert_called_once_with(requests, 0, 0)
                self.assertEqual(requests.stat().st_mode & 0o777, 0o730)
                self.assertEqual(run.call_args_list[0].args[0], [
                    '/usr/bin/setfacl', '--set', 'u::rwx,u:apache:rwx,g::---,m::rwx,o::---', requests])
                requests.rmdir()
                requests.symlink_to(state, target_is_directory=True)
                with self.assertRaisesRegex(ValueError, 'symlink'):
                    runner.repair_request_permissions({'uid': 48})

    def test_install_without_media_checks_actual_inventory_before_requiring_rpms(self):
        for present in (True, False):
            with self.subTest(present=present), tempfile.TemporaryDirectory() as directory:
                state = Path(directory)
                (state / 'public').mkdir()
                (state / 'requests').mkdir()
                (state / 'config.json').write_text(json.dumps({'root': '/cacti', 'media': None, 'uid': 48}))
                request = dict(id='b' * 32, action='install', target='rpm:iperf3')
                (state / 'requests/pending.json').write_text(json.dumps(request))
                installed = {'iperf3': ['0:3.9-1.el9.x86_64:123']} if present else {}
                with (patch.object(runner, 'STATE', state),
                      patch.object(runner, 'adopt_bundled_media', return_value=None),
                      patch.object(runner, 'package_scope', return_value=({'base': ['iperf3']}, {'iperf3': 'base'}, set())),
                      patch.object(runner, 'installed_packages', return_value=installed),
                      patch.object(runner, 'external_installations', return_value={}),
                      patch.object(runner, 'current_syslog_port', return_value=514),
                      patch.object(runner, 'read_request', return_value=request),
                      patch.object(runner, 'apply_transaction') as transaction):
                    runner.work(dict(family='rhel', id='rhel', version='9.4', arch='x86_64'))
                result = json.loads((state / 'public/status.json').read_text())['job']
                self.assertEqual(result['status'], 'complete' if present else 'failed')
                if not present:
                    self.assertIn('Required packages: iperf3', result['steps'][-1])
                transaction.assert_not_called()

    def test_provision_waits_for_the_existing_lock_without_replacing_it(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'lock'
            code = ('import fcntl,sys,time; f=open(sys.argv[1],"w"); '
                    'fcntl.flock(f,fcntl.LOCK_EX); print("locked",flush=True); time.sleep(0.3)')
            process = subprocess.Popen([sys.executable, '-c', code, str(path)], stdout=subprocess.PIPE, text=True)
            try:
                self.assertEqual(process.stdout.readline().strip(), 'locked')
                inode = path.stat().st_ino
                with path.open('a') as lock:
                    self.assertFalse(runner.acquire_runner_lock(lock, 0))
                    self.assertFalse(runner.acquire_runner_lock(lock, 0.03))
                    self.assertTrue(runner.acquire_runner_lock(lock, 2))
                self.assertEqual(path.stat().st_ino, inode)
                process.wait(timeout=2)
            finally:
                process.stdout.close()
                if process.poll() is None:
                    process.terminate()
                    process.wait()

    def test_partial_profiles_remain_verified_and_missing_profiles_are_not_invented(self):
        with tempfile.TemporaryDirectory() as directory:
            media = Path(directory)
            (media / 'packages').mkdir()
            with patch.object(runner, 'profiles', return_value={'base': [], 'websocket': []}), patch.object(runner, 'verified_media') as verify:
                self.assertEqual(runner.verify_available_media(media, {}), ['base'])
                verify.assert_called_once_with(media, {}, 'base')
                (media / 'components/websocket').mkdir(parents=True)
                def corrupt_optional(media, target, profile):
                    if profile == 'websocket':
                        raise ValueError('corrupt websocket')
                verify.side_effect = corrupt_optional
                with self.assertRaisesRegex(ValueError, 'corrupt websocket'):
                    runner.verify_available_media(media, {})

    def test_inventory_runner_adopts_only_fully_verified_media(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            media = root / 'plugins/icct_nms/installation/bundles/media'
            (media / 'packages').mkdir(parents=True)
            target = dict(family='rhel', id='rhel', version='9.8', arch='aarch64')
            (media / 'packages/bundle.json').write_text(json.dumps({'target': target}))
            (media / 'components/websocket').mkdir(parents=True)
            for component in runner.NATIVE_EXECUTABLES:
                (media / 'native' / component).mkdir(parents=True)
            config = {'root': str(root), 'media': None}
            with (patch.object(runner, 'STATE', root),
                  patch.object(runner, 'require_root_path'),
                  patch.object(runner, 'require_private_media') as private,
                  patch.object(runner, 'profiles', return_value={'base': [], 'websocket': []}),
                  patch.object(runner, 'verified_media') as verify,
                  patch.object(runner, 'native_media') as native):
                runner.adopt_bundled_media(config, target)
                private.assert_called_once_with(media)
                self.assertEqual(verify.call_count, 2)
                self.assertEqual(native.call_count, 2)
                self.assertEqual(json.loads((root / 'config.json').read_text())['media'], str(media))
                runner.adopt_bundled_media(config, target)
                self.assertEqual(private.call_count, 2)  # Recheck path safety on every use.
                self.assertEqual(verify.call_count, 2)  # Do not repeatedly import verified media.

    def test_rejected_media_never_enables_package_actions(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            media = root / 'plugins/icct_nms/installation/bundles/media'
            (media / 'packages').mkdir(parents=True)
            target = dict(family='rhel', id='rhel', version='9.8', arch='aarch64')
            (media / 'packages/bundle.json').write_text(json.dumps({'target': target}))
            (media / 'components/websocket').mkdir(parents=True)
            for component in runner.NATIVE_EXECUTABLES:
                (media / 'native' / component).mkdir(parents=True)
            config = {'root': str(root), 'media': None}
            for boundary in ('require_root_path', 'require_private_media', 'verified_media', 'native_media'):
                with (patch.object(runner, 'STATE', root),
                      patch.object(runner, 'require_root_path'),
                      patch.object(runner, 'require_private_media'),
                      patch.object(runner, 'profiles', return_value={'base': []}),
                      patch.object(runner, 'verified_media'),
                      patch.object(runner, 'native_media'),
                      patch.object(runner, boundary, side_effect=ValueError('invalid media'))):
                    with self.assertRaisesRegex(ValueError, 'invalid media'):
                        runner.adopt_bundled_media(config, target)
                    self.assertIsNone(config['media'])
                    self.assertFalse((root / 'config.json').exists())

    def test_worker_publishes_inventory_and_clears_stale_media_versions(self):
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory)
            (state / 'public').mkdir()
            (state / 'requests').mkdir()
            (state / 'config.json').write_text(json.dumps({'root': '/cacti', 'media': None}))
            (state / 'public/status.json').write_text(json.dumps({
                'time': 0, 'versions': {'stale': {}}, 'removable': ['php-cli'],
            }))
            target = dict(family='rhel', id='rhel', version='9.4', arch='x86_64')
            with (
                patch.object(runner, 'STATE', state),
                patch.object(runner, 'package_scope', return_value=({'base': ['php-cli']}, {}, set())),
                patch.object(runner, 'installed_packages', return_value={'php-cli': ['0:8.0.30-1.el9.x86_64:123']}),
                patch.object(runner, 'external_installations', return_value={}),
                patch.object(runner, 'current_syslog_port', return_value=514),
                patch.object(runner, 'package_versions', side_effect=AssertionError('No media to compare')),
            ):
                runner.work(target)
            result = json.loads((state / 'public/status.json').read_text())
            self.assertTrue(result['syslog_only'])
            self.assertEqual(result['versions']['base']['php-cli']['installed'], ['8.0.30-1.el9.x86_64'])
            self.assertEqual(result['removable'], [])
            self.assertNotIn('stale', result['versions'])
            self.assertEqual(result['target'], target)

    def test_missing_media_keeps_receipted_uninstall_review_available(self):
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory)
            (state / 'public').mkdir()
            (state / 'requests').mkdir()
            (state / 'config.json').write_text(json.dumps({'root': '/cacti', 'media': None, 'uid': 123}))
            installed = {'iperf3': ['0:3.9-1.el9.x86_64:123']}
            (state / 'receipts.json').write_text(json.dumps(installed))
            request = dict(id='a' * 32, action='preview-uninstall', target='rpm:iperf3')
            (state / 'requests/pending.json').write_text(json.dumps(request))
            with (
                patch.object(runner, 'STATE', state),
                patch.object(runner, 'adopt_bundled_media', side_effect=ValueError('Wrong CPU media')),
                patch.object(runner, 'package_scope', return_value=({'base': ['iperf3']}, {'iperf3': 'base'}, set())),
                patch.object(runner, 'installed_packages', return_value=installed),
                patch.object(runner, 'external_installations', return_value={}),
                patch.object(runner, 'current_syslog_port', return_value=514),
                patch.object(runner, 'read_request', return_value=request),
                patch.object(runner, 'removal_usage', return_value=[]),
                patch.object(runner, 'apply_transaction') as transaction,
            ):
                runner.work(dict(family='rhel', id='rhel', version='9.4', arch='x86_64'))
            result = json.loads((state / 'public/status.json').read_text())
            self.assertEqual(result['removable'], ['iperf3'])
            self.assertEqual(result['job']['status'], 'complete')
            self.assertEqual(result['job']['removal']['packages'], ['iperf3'])
            self.assertFalse(result['media_available'])
            self.assertIn('Wrong CPU', result['media_error'])
            self.assertTrue(transaction.call_args.kwargs['preview'])

    def test_initial_readiness_does_not_consume_a_queued_operation(self):
        with tempfile.TemporaryDirectory() as directory:
            state = Path(directory)
            (state / 'public').mkdir()
            (state / 'requests').mkdir()
            pending = state / 'requests/pending.json'
            queued = '{"action":"install","target":"websocket"}'
            pending.write_text(queued)
            (state / 'config.json').write_text(json.dumps({'root': '/cacti', 'media': None}))
            target = dict(family='rhel', id='rhel', version='9.8', arch='aarch64')
            with (
                patch.object(runner, 'STATE', state),
                patch.object(runner, 'package_scope', return_value=({'base': []}, {}, set())),
                patch.object(runner, 'installed_packages', return_value={}),
                patch.object(runner, 'external_installations', return_value={}),
                patch.object(runner, 'current_syslog_port', return_value=1514),
                patch.object(runner, 'read_request', side_effect=AssertionError('Setup must not consume queued operations')),
            ):
                runner.work(target, inventory_only=True)
            result = json.loads((state / 'public/status.json').read_text())
            self.assertEqual(result['syslog_port'], 1514)
            self.assertTrue(result['syslog_only'])
            self.assertEqual(result['root'], '/cacti')
            self.assertGreater(result['time'], 0)
            self.assertEqual(pending.read_text(), queued)

    def test_inventory_versions_without_media_preserves_epoch_and_multiple_arches(self):
        result = runner.inventory_versions(
            {'base': ['php-cli', 'netperf']},
            {'php-cli': ['0:8.0.30-1.el9.aarch64:123', '2:8.0.31-2.el9.aarch64:456']},
        )['base']
        self.assertEqual(result['php-cli']['installed'],
                         ['2:8.0.31-2.el9.aarch64', '8.0.30-1.el9.aarch64'])
        self.assertEqual(result['php-cli']['bundled'], [])
        self.assertEqual(result['php-cli']['status'], 'Offline media unavailable')
        self.assertEqual(result['netperf']['status'], 'Missing')
        self.assertEqual(result['netperf']['installed'], [])

    def test_discovered_pathchar_does_not_claim_rpm_ownership(self):
        target = dict(family='rhel', id='rhel', version='9.8', arch='aarch64')
        with patch.object(runner.shutil, 'which', side_effect=lambda name: '/custom/tools/pchar' if name == 'pchar' else None):
            self.assertEqual(runner.external_installations(target, {}), {'icct-nms-pathchar': 'Installed outside RPM'})
            self.assertEqual(runner.external_installations(target, {'icct-nms-pathchar': 'installed'}), {})

    def test_missing_service_never_selects_an_alternate_guacamole(self):
        target = dict(family='rhel', id='rhel', version='9.8', arch='aarch64')
        with patch.object(runner.shutil, 'which', return_value='/custom/systemctl'), patch.object(
            runner.subprocess, 'check_output', return_value=''
        ):
            result = runner.external_installations(target, {'icct-nms-pathchar': 'installed'})
            self.assertNotIn('icct-nms-guacamole-strict', result)

    @unittest.skipUnless(os.geteuid() == 0, 'Trusted native receipt fixtures require root ownership')
    def test_custom_service_prefix_is_verified_and_changed_files_fail(self):
        with tempfile.TemporaryDirectory() as directory:
            prefix = Path(directory) / 'custom-daemon-build'
            files = {}
            for name in ('sbin/guacd', 'lib/libguac-client-ssh.so'):
                path = prefix / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(b'isolated native fixture')
                path.chmod(0o644)
                files[name] = {'sha256': hashlib.sha256(path.read_bytes()).hexdigest()}
            profile = runner.native.PROFILES['guacamole-strict']
            receipt = prefix / 'icct-verified.json'
            receipt.write_text(json.dumps(dict(component='guacamole-strict', source_sha256=profile['sha256'], patch_sha256=profile['patch_sha256'], files=files)))
            receipt.chmod(0o600)
            binary = prefix / 'sbin/guacd'
            self.assertTrue(runner.strict_runtime_verified(binary))
            binary.write_bytes(b'changed')
            self.assertFalse(runner.strict_runtime_verified(binary))
