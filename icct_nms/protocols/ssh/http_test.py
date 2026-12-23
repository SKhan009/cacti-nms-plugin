"""Enable temporary HTTP testing for the configured Cacti hostname on Linux."""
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
    if not 1 <= port <= 65535 or minutes < 1:
        raise ValueError('Invalid HTTP port or duration.')
    host = urlsplit(origin).hostname
    return dict(origin='http://' + host + ('' if port == 80 else ':' + str(port)),
                expires=now + 60 * minutes)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['enable', 'disable'])
    parser.add_argument('--minutes', type=int)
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
    if not args.minutes:
        parser.error('Supply --minutes for the temporary test window.')
    if args.config.is_symlink() or args.config.stat().st_uid or args.config.stat().st_mode & 0o022:
        parser.error('Expected a protected, root-owned SSH configuration.')
    entry = policy(json.loads(args.config.read_text())['origin'], args.port, args.minutes, int(time.time()))
    with tempfile.NamedTemporaryFile(mode='w', dir=POLICY.parent, delete=False) as stream:
        json.dump(entry, stream)
        os.fchmod(stream.fileno(), 0o644)
    os.replace(stream.name, POLICY)
    print('Warning: HTTP sends browser credentials and terminal data in cleartext.')
    print('HTTP test origin:', entry['origin'], 'until', time.ctime(entry['expires']))


if __name__ == '__main__':
    main()
