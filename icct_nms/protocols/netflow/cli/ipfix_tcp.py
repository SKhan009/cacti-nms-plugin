#!/usr/bin/env python3
"""IPFIX TCP collector. Templates are isolated by connection and observation domain.
Decoded records are durably spooled for the existing transactional PHP importer.
No UDP relay, third-party modules, or network-device configuration is involved.
"""
import argparse
import asyncio
import datetime
import ipaddress
import json
import os
from pathlib import Path
import signal
import struct
import sys
import time
import uuid


class DecodeError(ValueError):
    pass


class Decoder:
    def __init__(self):
        self.templates = {}
        self.options = {}
        self.sampling = set()

    def message(self, data):
        if len(data) < 16:
            raise DecodeError('Truncated IPFIX header')
        version, length, exported, sequence, domain = struct.unpack('!HHIII', data[:16])
        if version != 10 or length != len(data):
            raise DecodeError('TCP reception requires a valid IPFIX message')
        records = []
        pos = 16
        while pos < length:
            if length - pos < 4:
                raise DecodeError('Truncated set header')
            setid, size = struct.unpack_from('!HH', data, pos)
            if size < 4 or pos + size > length:
                raise DecodeError('Invalid set length')
            body = data[pos + 4:pos + size]
            pos += size
            if setid in (2, 3):
                self.template(domain, setid, body)
            elif setid >= 256:
                template = self.templates.get((domain, setid))
                if template is None:
                    raise DecodeError('Data received without a session template')
                fields, scopes = template
                offset = 0
                minimum = sum(1 if n == 65535 else n for _, _, n in fields)
                while len(body) - offset >= minimum:
                    values = {}
                    for pen, ie, n in fields:
                        if n == 65535:
                            if offset >= len(body):
                                raise DecodeError('Missing variable field length')
                            n = body[offset]
                            offset += 1
                            if n == 255:
                                if offset + 2 > len(body):
                                    raise DecodeError('Truncated variable field length')
                                n = int.from_bytes(body[offset:offset+2], 'big')
                                offset += 2
                        if offset + n > len(body):
                            raise DecodeError('Truncated data record')
                        values[(pen, ie)] = body[offset:offset+n]
                        offset += n
                    interval = values.get((0, 34))
                    if interval is not None and 0 < len(interval) <= 8:
                        rate = int.from_bytes(interval, 'big')
                        if rate > 0:
                            self.sampling.add(rate)
                    if scopes:
                        # Retain scoped metadata only; never apply an ambiguous sampling factor.
                        key = (domain, tuple((pen, ie, values[(pen, ie)]) for pen, ie, _ in fields[:scopes]))
                        if len(self.options) >= 4096 and key not in self.options:
                            raise DecodeError('Options limit exceeded')
                        self.options[key] = values
                    else:
                        record = self.flow(values, exported)
                        if record is not None:
                            records.append(record)
                if any(body[offset:]):
                    raise DecodeError('Nonzero set padding or incomplete record')
            elif setid not in (0, 1):
                raise DecodeError('Reserved set identifier')
        return records

    def template(self, domain, setid, body):
        p = 0
        while len(body) - p >= 4:
            tid, count = struct.unpack_from('!HH', body, p)
            p += 4
            if count == 0:
                if tid == setid:
                    self.templates = {k: v for k, v in self.templates.items() if k[0] != domain or bool(v[1]) != (setid == 3)}
                elif tid >= 256:
                    self.templates.pop((domain, tid), None)
                else:
                    raise DecodeError('Invalid template withdrawal')
                continue
            if tid < 256 or count > 1024:
                raise DecodeError('Invalid template definition')
            scopes = 0
            if setid == 3:
                if p + 2 > len(body):
                    raise DecodeError('Truncated options template')
                scopes = int.from_bytes(body[p:p+2], 'big')
                p += 2
                if not 0 < scopes <= count:
                    raise DecodeError('Invalid option scope count')
            fields = []
            for _ in range(count):
                if p + 4 > len(body):
                    raise DecodeError('Truncated template field')
                ie, n = struct.unpack_from('!HH', body, p)
                p += 4
                pen = 0
                if ie & 32768:
                    if p + 4 > len(body):
                        raise DecodeError('Truncated enterprise number')
                    pen = int.from_bytes(body[p:p+4], 'big')
                    p += 4
                if n == 0:
                    raise DecodeError('Zero length template field')
                fields.append((pen, ie & 32767, n))
            if len(self.templates) >= 4096 and (domain, tid) not in self.templates:
                raise DecodeError('Template limit exceeded')
            self.templates[(domain, tid)] = (fields, scopes)
        if any(body[p:]):
            raise DecodeError('Invalid template padding')

    @staticmethod
    def flow(values, exported):
        def number(ie, default=None):
            value = values.get((0, ie))
            if value is None:
                return default
            if not 0 < len(value) <= 8:
                raise DecodeError('Invalid integer element length')
            return int.from_bytes(value, 'big')

        def stamp(start):
            for ie, scale in ((152 if start else 153, 1000), (150 if start else 151, 1)):
                n = number(ie)
                if n is not None:
                    return n / scale
            for ie in ((154, 156) if start else (155, 157)):
                value = values.get((0, ie))
                if value is not None:
                    if len(value) != 8:
                        raise DecodeError('Invalid NTP timestamp')
                    sec, fraction = struct.unpack('!II', value)
                    return sec - 2208988800 + fraction / 2**32
            delta = number(158 if start else 159)
            if delta is not None:
                return exported - delta / 1000000
            uptime = number(22 if start else 21)
            boot = number(160)
            if uptime is not None and boot is not None:
                return (boot + uptime) / 1000
            raise DecodeError('Flow timestamps not reported in a supported form')

        src = values.get((0, 8), values.get((0, 27)))
        dst = values.get((0, 12), values.get((0, 28)))
        if src is None and dst is None:
            return None  # Non-flow metadata data template.
        if src is None or dst is None or len(src) not in (4, 16) or len(dst) != len(src):
            raise DecodeError('Invalid flow addresses')
        octets = number(1)
        packets = number(2)
        if octets is None or packets is None:
            raise DecodeError('Flow requires delta byte and packet counters')
        first, last = stamp(True), stamp(False)
        if first <= 0 or last < first:
            raise DecodeError('Invalid flow timestamp range')
        flags = number(6, 0)
        # Preserve observed counters; sampling metadata is reported but not guessed/scaled.
        record = {'type': 'FLOW', 'export_sysid': 1,
                  'src4_addr' if len(src) == 4 else 'src6_addr': str(ipaddress.ip_address(src)),
                  'dst4_addr' if len(dst) == 4 else 'dst6_addr': str(ipaddress.ip_address(dst)),
                  'src_port': number(7, 0), 'dst_port': number(11, 0), 'proto': number(4, 0),
                  'input_snmp': number(10, 0), 'output_snmp': number(14, 0),
                  'in_bytes': octets, 'in_packets': packets,
                  'tcp_flags': ''.join(c if flags & bit else '.' for bit, c in [(32,'U'),(16,'A'),(8,'P'),(4,'R'),(2,'S'),(1,'F')]),
                  'first': datetime.datetime.fromtimestamp(first, datetime.timezone.utc).isoformat(),
                  'last': datetime.datetime.fromtimestamp(last, datetime.timezone.utc).isoformat()}
        if (0, 95) in values:
            record['application_id'] = values[(0, 95)].hex()
        if (0, 96) in values:
            record['application_name'] = values[(0, 96)].decode('utf-8', 'replace').strip('\0')[:120]
        return record


def write_json(directory, name, payload):
    path = directory / name
    temp = directory / ('.' + uuid.uuid4().hex + '.tmp')
    with temp.open('x') as stream:
        json.dump(payload, stream, separators=(',', ':'))
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(temp, path)
    fd = os.open(directory, os.O_RDONLY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


async def serve(args):
    sources = {str(ipaddress.ip_address(ip)): (host, Path(directory)) for host, ip, directory in json.loads(args.sources)}
    active = set()

    async def connection(reader, writer):
        peer = ipaddress.ip_address(writer.get_extra_info('peername')[0])
        peer = str(peer.ipv4_mapped if getattr(peer, 'ipv4_mapped', None) else peer)
        source = sources.get(peer)
        if source is None or len(active) >= 64 or peer in active:
            writer.close()
            await writer.wait_closed()
            return
        active.add(peer)
        host, directory = source
        decoder = Decoder()
        try:
            while True:
                header = await asyncio.wait_for(reader.readexactly(4), 300)
                version, size = struct.unpack('!HH', header)
                if version != 10 or size < 16:
                    raise DecodeError('TCP supports IPFIX v10 only')
                data = header + await asyncio.wait_for(reader.readexactly(size-4), 30)
                if sum(p.stat().st_size for p in directory.glob('ipfix.*.json')) > 256 * 1024 * 1024:
                    raise DecodeError('TCP spool full; importer must catch up')
                records = decoder.message(data)
                payload = {'source': peer, 'host_id': host, 'transport': 'tcp',
                           'exporters': {'1': {'version': 10, 'packets': 1, 'sampling_rates': sorted(decoder.sampling)}}, 'records': records}
                write_json(directory, 'ipfix.' + uuid.uuid4().hex + '.json', payload)
                write_json(directory, 'tcp-status.json', {'error': '', 'time': int(time.time())})
        except asyncio.IncompleteReadError as error:
            if error.partial:
                print('Incomplete IPFIX TCP message from ' + peer, file=sys.stderr, flush=True)
        except (ValueError, OverflowError, OSError, asyncio.TimeoutError) as error:
            try:
                write_json(directory, 'tcp-status.json', {'error': str(error) or 'TCP session timed out', 'time': int(time.time())})
            except OSError:
                pass
            print('IPFIX TCP ' + peer + ': ' + str(error), file=sys.stderr, flush=True)
        finally:
            active.discard(peer)
            writer.close()
            await writer.wait_closed()

    server = await asyncio.start_server(connection, args.bind, args.port, limit=131072)
    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGTERM, signal.SIGINT):
        loop.add_signal_handler(sig, stop.set)
    async with server:
        await stop.wait()


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser()
    parser.add_argument('--bind', required=True)
    parser.add_argument('--port', type=int, required=True)
    parser.add_argument('--sources', required=True)
    asyncio.run(serve(parser.parse_args()))
