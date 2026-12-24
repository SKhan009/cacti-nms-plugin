#!/usr/bin/env python3
"""Read-only checks for a full offline ICCT NMS installation on RHEL."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parent
SOURCE = ROOT / 'icct_nms'
sys.path.insert(0, str(SOURCE / 'installation/cli'))
import host_platform
import native
import setup

failures = []


def check(label, ok, detail=''):
    print(('PASS  ' if ok else 'FAIL  ') + label + ('  ' + str(detail) if detail else ''), flush=True)
    if not ok:
        failures.append(label)
    return ok


def run(*args, timeout=30):
    try:
        r = subprocess.run(list(map(str, args)), text=True, capture_output=True, timeout=timeout)
        return r.returncode == 0, (r.stdout if r.returncode == 0 else r.stderr or r.stdout).strip()
    except (OSError, subprocess.TimeoutExpired) as error:
        return False, str(error)


def command(label, *args):
    ok, detail = run(*args)
    return check(label, ok, detail[-350:])


def package_check(args):
    cmd = [sys.executable, '-B', ROOT / 'install.py', '--offline', '--plan',
           '--cacti-root', args.cacti_root, '--ssh-origin', args.ssh_origin]
    print('Checking the full bundle and the local DNF database. This may take several minutes.', flush=True)
    ok, output = run(*cmd, timeout=1800)
    if not ok:
        check('Offline installation plan', False, output[-1800:])
        return
    for line in output.splitlines():
        if line.startswith(('Restored ', 'Offline RPM profiles:', 'Using matching offline media:')):
            print(line)
    # The deploy command prints its final plan after launcher and DNF progress.
    try:
        plan = json.loads(output[output.rindex('\n{') + 1:])
        check('Complete offline media and native validation',
              plan['offline'] and not plan['partial_media'] and plan['offline_packages_runner']
              and set(plan['native_components']) == set(native.PROFILES), plan['target'])
        missing = plan['missing_rpms']
        check('All required packages already installed', not missing, ', '.join(missing))
    except (ValueError, KeyError, TypeError) as error:
        check('Read installer plan', False, error)


def installed_native(media, target, web_user):
    for component, profile in native.PROFILES.items():
        try:
            data = native.read_manifest(media / 'native' / component, target)
            prefix = Path(profile['prefix'])
            for name, details in data['files'].items():
                path = prefix / name
                if not check(str(path), not any(p.is_symlink() for p in [path, *path.parents])
                             and path.is_file() and path.stat().st_uid == 0
                             and not path.stat().st_mode & 0o022 and native.digest(path) == details['sha256']):
                    continue
                if name.startswith('sbin/') or '.so' in name:
                    account = 'icct-nms-guacd' if component == 'guacamole-strict' else web_user
                    ok, out = run('runuser', '-u', account, '--', 'ldd', path)
                    if not ok or 'not found' in out:
                        check('Runtime dependencies of ' + name, False, out)
            if component == 'guacamole-strict':
                receipt = json.loads((prefix / 'icct-verified.json').read_text())
                check('Installed Guacamole receipt', receipt == data)
        except (ValueError, KeyError, OSError) as error:
            check(component, False, error)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cacti-root', type=Path, default=Path('/usr/share/cacti'))
    parser.add_argument('--ssh-origin', required=True)
    parser.add_argument('--url-path', default='/cacti/')
    parser.add_argument('--web-user', default='apache')
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Use sudo /usr/bin/python3 -B verify-install.py for access to the RPM database and private file metadata.')
    adapter = setup.ssh_adapter()
    if args.ssh_origin == "auto":
        args.ssh_origin = setup.https_adapter().auto_origin()
    adapter.validate_origin(args.ssh_origin)
    target = host_platform.linux_target()
    print('Host', target)
    media = host_platform.matching_media(SOURCE / 'installation/bundles/media', target)
    if check('Matching offline media', media is not None, media):
        package_check(args)
        installed_native(media, target, args.web_user)
    plugin = args.cacti_root / 'plugins/icct_nms'
    user = args.web_user
    info = plugin / 'INFO'
    check('Installed INFO matches source', info.is_file() and info.read_bytes() == (SOURCE / 'INFO').read_bytes())
    for relative in ['setup.php', 'protocols/ssh/gateway.php', 'protocols/ssh/native_poll.php']:
        path = plugin / relative
        command('Web account can read ' + relative, 'runuser', '-u', user, '--', 'test', '-r', path)
        if path.is_file():
            check('Protected code ' + relative, all(
                not p.is_symlink() and p.stat().st_uid == 0 and not p.stat().st_mode & 0o022
                for p in [path, *path.parents]))
    for path in [plugin / 'protocols/snmp/mibs/storage', plugin / 'shared/assets/images/device-types/uploads',
                 args.cacti_root / 'resource/snmp_queries/icct_nms']:
        command('Web account can write ' + str(path), 'runuser', '-u', user, '--', 'test', '-w', path)
    command('SSH sudoers syntax', 'visudo', '-cf', '/etc/sudoers.d/icct-nms-ssh-input')
    for service in ['httpd', 'icct-nms-ssh', 'icct-nms-guacd']:
        command(service + ' active', 'systemctl', 'is-active', service)
        command(service + ' enabled', 'systemctl', 'is-enabled', service)
    sock = Path('/run/icct-nms-ssh/control.sock')
    command('Web account connects to SSH broker', 'runuser', '-u', user, '--', sys.executable,
            '-I', '-c', 'import socket,sys; s=socket.socket(socket.AF_UNIX); s.settimeout(3); s.connect(sys.argv[1]); s.close()', sock)
    config = plugin / 'ssh.config.local.json'
    if not config.exists():
        config = Path('/etc/icct-nms/ssh.config.local.json')
    try:
        if config.is_symlink() or not config.is_file():
            raise ValueError('Missing or unsafe configuration file')
        conf = json.loads(config.read_text())
        check('Configured HTTPS origin', conf['origin'] == args.ssh_origin)
        key = Path(conf['master_key'])
        for path, mode, owner in [(config, '640', 'root'), (key, '600', 'icct-nms-ssh'),
                                  (key.parent, '700', 'icct-nms-ssh'), (sock, '660', 'icct-nms-ssh')]:
            ok, actual = run('stat', '-c', '%a %U %G', path)
            check(str(path), ok and not path.is_symlink() and actual.split()[:2] == [mode, owner], actual)
        command('Web account reads SSH configuration', 'runuser', '-u', user, '--', 'test', '-r', config)
        address, port = conf['guacd_listen'].rsplit(':', 1)
        if address != '127.0.0.1' or not 1024 <= int(port) <= 65535:
            raise ValueError('Invalid guacd listener')
        adapter.check_guacd(user, int(port))
        check('Guacamole accepted SSH protocol selection', True)
    except (KeyError, ValueError, OSError, RuntimeError, subprocess.SubprocessError) as error:
        check('SSH configuration and Guacamole handshake', False, error)
    ok, state = run('getenforce')
    check('SELinux enforcing', ok and state == 'Enforcing', state)
    if ok and state in ('Enforcing', 'Permissive'):
        ok, modules = run('semodule', '-l', timeout=90)
        check('SELinux SSH module', ok and re.search(r'^icct_backend_ssh(?:\s|$)', modules, re.M))
        if setup.bundled_ssh_policy(target):
            try:
                adapter.verified_policy(plugin)
                check('Installed SSH policy files match pinned checksums', True)
            except (ValueError, OSError) as error:
                check('Installed SSH policy files', False, error)
        for path in [plugin / 'setup.php', sock, config, plugin / 'protocols/snmp/mibs/storage',
                     plugin / 'shared/assets/images/device-types/uploads', args.cacti_root / 'resource/snmp_queries/icct_nms']:
            command('SELinux label ' + str(path), 'matchpathcon', '-V', path.resolve())
        ok, label = run('stat', '-c', '%C', sock)
        check('Broker socket type', ok and ':icct_backend_ssh_runtime_t:' in label, label)
    command('Apache configuration', 'httpd', '-t')
    ok, modules = run('httpd', '-M')
    print('Apache mod_ssl loaded:', ok and 'ssl_module' in modules)
    port = urlsplit(args.ssh_origin).port or 443
    ok, listeners = run('ss', '-H', '-lnt', 'sport = :' + str(port))
    check('Local HTTPS listener (direct hosting)', ok and bool(listeners), listeners)
    if setup.bundled_ssh_policy(target):
        try:
            detail = setup.https_adapter().check_access(args.ssh_origin)
            check('HTTPS permissions, SELinux port, TLS and firewall', True, detail)
        except (OSError, ValueError, subprocess.SubprocessError) as error:
            check('HTTPS permissions, SELinux port, TLS and firewall', False, error)
    url = args.ssh_origin + '/' + (args.url_path.strip('/') + '/' if args.url_path.strip('/') else '')
    command_line = ['curl', '--noproxy', '*', '--max-time', '15', '-sS', '-o', '/dev/null', '-w', '%{http_code}']
    ok, code = run(*command_line, url)
    label = 'System-trusted TLS and Cacti URL response'
    host = urlsplit(args.ssh_origin).hostname
    cert = Path('/etc/pki/tls/certs') / ('icct-' + hashlib.sha256(host.encode()).hexdigest()[:20] + '.crt')
    if not ok and cert.is_file() and not cert.is_symlink() and cert.stat().st_uid == 0 and not cert.stat().st_mode & 0o022:
        ok, code = run(*command_line, '--cacert', cert, url)
        label = 'TLS and Cacti URL using local certificate (client trust still required)'
    check(label, ok and code in ('200', '301', '302', '303', '307', '308'), code)
    print('Failed checks:', len(failures))
    return int(bool(failures))


if __name__ == '__main__':
    sys.exit(main())
