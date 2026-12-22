#!/usr/bin/env python3
"""Export local nfpcapd records as v9 with the captured NIC's real IF-MIB index.

Only local endpoint ownership establishes direction. Forwarded/ambiguous traffic
retains zero indexes. No packet payloads or invented application labels are used.
Wire layout: RFC 3954, sections 5 and 8.
"""
import argparse
import datetime
import ipaddress
import json
import socket
import struct
import subprocess
import time
from pathlib import Path


def direction(record, addresses, index):
    src = record.get('src4_addr', record.get('src6_addr', ''))
    dst = record.get('dst4_addr', record.get('dst6_addr', ''))
    local_src, local_dst = src in addresses, dst in addresses
    if local_src and not local_dst:
        return 0, index
    if local_dst and not local_src:
        return index, 0
    return 0, 0


def packet(record, addresses, index, sequence, now):
    src = ipaddress.ip_address(record.get('src4_addr', record.get('src6_addr', '')))
    dst = ipaddress.ip_address(record.get('dst4_addr', record.get('dst6_addr', '')))
    if src.version != dst.version:
        raise ValueError('Mixed address families')
    def millis(key):
        # nfdump is run with TZ=UTC by the service.
        value = datetime.datetime.fromisoformat(record[key])
        if value.tzinfo is None:
            value = value.replace(tzinfo=datetime.timezone.utc)
        return int(value.timestamp() * 1000)
    first, last = millis('first'), millis('last')
    base = now * 1000 - 86400000
    if not base <= first <= last <= now * 1000 + 1000:
        raise ValueError('Capture timestamps outside live export window')
    incoming, outgoing = direction(record, addresses, index)
    flags = sum(bit for flag, bit in zip('FSRPAUEC', [1,2,4,8,16,32,64,128]) if flag in record.get('tcp_flags', ''))
    fields = [(8 if src.version == 4 else 27, len(src.packed)), (12 if src.version == 4 else 28, len(dst.packed)),
              (7,2),(11,2),(4,1),(6,1),(10,4),(14,4),(1,8),(2,8),(22,4),(21,4)]
    template_id = 256 if src.version == 4 else 257
    template = struct.pack('!HH', template_id, len(fields)) + b''.join(struct.pack('!HH', *f) for f in fields)
    data = src.packed + dst.packed + struct.pack('!HHBBIIQQII', int(record.get('src_port',0)), int(record.get('dst_port',0)),
        int(record['proto']), flags, incoming, outgoing, int(record['in_bytes']), int(record['in_packets']), first-base, last-base)
    def flowset(identifier, body):
        body += b'\0' * (-len(body) % 4)
        return struct.pack('!HH', identifier, len(body)+4) + body
    return struct.pack('!HHIIII', 9, 2, 86400000, now, sequence, 4242) + flowset(0, template) + flowset(template_id, data)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--interface', required=True)
    parser.add_argument('--destination', default='127.0.0.1')
    parser.add_argument('--source', default='127.0.0.1')
    parser.add_argument('--port', type=int, required=True)
    parser.add_argument('capture')
    args = parser.parse_args()
    # Avoid spawning ip under NoNewPrivileges when psutil is available.
    # Keep the original lookup for offline installations without psutil.
    index = socket.if_nametoindex(args.interface)
    try:
        import psutil
    except ImportError:
        interface = json.loads(subprocess.check_output(['/usr/sbin/ip','-j','address','show','dev',args.interface]))[0]
        current_index = interface['ifindex']
        addresses = {a['local'] for a in interface['addr_info']}
    else:
        addresses = {a.address.split('%', 1)[0] for a in psutil.net_if_addrs()[args.interface]
                     if a.family in (socket.AF_INET, socket.AF_INET6)}
        current_index = socket.if_nametoindex(args.interface)
    if index != current_index:
        raise RuntimeError('Interface identity changed')
    decoded = subprocess.check_output(['/usr/bin/nfdump','-r',args.capture,'-o','json'], env={'TZ':'UTC','PATH':'/usr/bin:/usr/sbin:/bin'})
    if b'No matching flows' in decoded:
        return
    records = json.loads(decoded)
    state = Path('/run/icct-nms-local-exporter/sequence')
    sequence = int(state.read_text()) if state.exists() else 0
    now = int(time.time())
    # Validate the full capture before sending any datagrams.
    packets = [packet(r, addresses, index, (sequence+i) & 0xffffffff, now) for i,r in enumerate(records) if r.get('type') == 'FLOW']
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sock:
        sock.bind((args.source, 0))
        for payload in packets:
            sock.sendto(payload, (args.destination, args.port))
            time.sleep(0.001)
    state.write_text(str((sequence+len(packets)) & 0xffffffff))

if __name__ == '__main__':
    main()
