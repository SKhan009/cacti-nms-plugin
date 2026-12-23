"""Enable optional HTTP testing for the configured Cacti hostname on Linux."""
import argparse
import json
import os
from pathlib import Path
import re
import tempfile
import time
from urllib.parse import urlsplit

POLICY = Path('/etc/icct-nms-ssh-http-test.json')


def policy(origin, port, minutes, now):
    if not re.fullmatch(r'https://[a-zA-Z0-9.-]+(?::[0-9]+)?', origin):
        raise ValueError('An existing HTTPS origin is required.')
    if not 1 <= port <= 65535 or (minutes is not None and minutes < 1):
        raise ValueError('Invalid HTTP port or duration.')
    host = urlsplit(origin).hostname
    entry = dict(origin='http://' + host + ('' if port == 80 else ':' + str(port)))
    if minutes is None:
        entry['persistent'] = True
    else:
        entry['expires'] = now + 60 * minutes
    return entry


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['enable', 'disable'])
    window = parser.add_mutually_exclusive_group()
    window.add_argument('--persistent', action='store_true')
    window.add_argument('--minutes', type=int)
    parser.add_argument('--port', type=int, default=80)
    parser.add_argument('--config', type=Path,
                        default=Path(__file__).resolve().parents[2] / 'ssh.config.local.json')
    args = parser.parse_args()
    if os.geteuid():
        parser.error('Run as root.')
    if args.action == 'disable':
        POLICY.unlink(missing_ok=True)
        print('SSH browser access requires HTTPS.')
        return
    if not args.persistent and not args.minutes:
        parser.error('Supply --minutes or --persistent.')
    if args.config.is_symlink() or args.config.stat().st_uid or args.config.stat().st_mode & 0o022:
        parser.error('Expected a protected, root-owned SSH configuration.')
    entry = policy(json.loads(args.config.read_text())['origin'], args.port, args.minutes, int(time.time()))
    with tempfile.NamedTemporaryFile(mode='w', dir=POLICY.parent, delete=False) as stream:
        json.dump(entry, stream)
        os.fchmod(stream.fileno(), 0o644)
    os.replace(stream.name, POLICY)
    print('Warning: HTTP sends browser credentials and terminal data in cleartext.')
    print('HTTP test origin:', entry['origin'], 'until disabled' if args.persistent else time.ctime(entry['expires']))


if __name__ == '__main__':
    main()
