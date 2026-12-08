import importlib.util
import ipaddress
import json
from pathlib import Path
import socket
import struct
import subprocess
import tempfile
import time
import unittest

MODULE = Path(__file__).resolve().parents[1] / 'cli/ipfix_tcp.py'
spec = importlib.util.spec_from_file_location('ipfix_tcp', MODULE)
tcp = importlib.util.module_from_spec(spec)
spec.loader.exec_module(tcp)


def msg(sets, domain=1):
    body = b''.join(struct.pack('!HH', i, len(data)+4)+data for i, data in sets)
    return struct.pack('!HHIII', 10, len(body)+16, int(time.time()), 0, domain)+body


def fixtures(ipv6=False):
    fields = [(27 if ipv6 else 8,16 if ipv6 else 4),(28 if ipv6 else 12,16 if ipv6 else 4),(7,2),(11,2),(4,1),(1,8),(2,8),(152,8),(153,8),(10,4),(14,4),(6,2)]
    template = struct.pack('!HH',256,len(fields))+b''.join(struct.pack('!HH',*field) for field in fields)
    stamp=int(time.time())*1000
    values = [ipaddress.ip_address('2001:db8::1' if ipv6 else '192.0.2.1').packed,ipaddress.ip_address('2001:db8::2' if ipv6 else '192.0.2.2').packed]+[n.to_bytes(size,'big') for n,size in [(12345,2),(443,2),(6,1),(5000,8),(10,8),(stamp-1000,8),(stamp,8),(2,4),(3,4),(18,2)]]
    return msg([(2,template)]),msg([(256,b''.join(values))])


class DecoderTest(unittest.TestCase):
    def test_ipv4_ipv6_flags_and_counters(self):
        for v6 in (False,True):
            d=tcp.Decoder();template,data=fixtures(v6)
            self.assertEqual(d.message(template),[])
            r=d.message(data)[0]
            self.assertEqual((r['in_bytes'],r['in_packets'],r['input_snmp'],r['output_snmp']),(5000,10,2,3))
            self.assertIn('S',r['tcp_flags']);self.assertIn('A',r['tcp_flags'])

    def test_templates_are_session_and_domain_local(self):
        template,data=fixtures();d=tcp.Decoder();d.message(template)
        with self.assertRaises(tcp.DecodeError):tcp.Decoder().message(data)
        with self.assertRaises(tcp.DecodeError):d.message(data[:12]+struct.pack('!I',2)+data[16:])
        d.message(msg([(2,struct.pack('!HH',256,0))]))
        with self.assertRaises(tcp.DecodeError):d.message(data)

    def test_malformed_and_variable_enterprise(self):
        d=tcp.Decoder()
        for message in [b'',struct.pack('!HHIII',9,16,0,0,0),msg([(256,b'a')])]:
            with self.assertRaises(tcp.DecodeError):d.message(message)
        template=struct.pack('!HHHHI',300,1,0x8001,65535,1234)
        self.assertEqual(d.message(msg([(2,template)])),[])
        self.assertEqual(d.message(msg([(300,b'\x03abc')])),[])
        with self.assertRaises(tcp.DecodeError):d.message(msg([(300,b'\xff\x01')]))

    def test_maximum_message(self):
        # 65535-byte TCP message, including a variable-length enterprise metadata field.
        d=tcp.Decoder();d.message(msg([(2,struct.pack('!HHHHI',300,1,0x8001,65535,1234))]))
        data=msg([(300,b'\xff'+struct.pack('!H',65512)+b'a'*65512)])
        self.assertEqual(len(data),65535);self.assertEqual(d.message(data),[])

    def test_real_tcp_fragmentation_coalescing_reconnect_and_spool(self):
        with tempfile.TemporaryDirectory() as folder:
            probe=socket.socket();probe.bind(('127.0.0.1',0));port=probe.getsockname()[1];probe.close()
            process=subprocess.Popen(['python3',str(MODULE),'--bind','127.0.0.1','--port',str(port),'--sources',json.dumps([[7,'127.0.0.1',folder]])],stderr=subprocess.PIPE)
            try:
                for _ in range(50):
                    try: connection=socket.create_connection(('127.0.0.1',port),timeout=1);break
                    except OSError:time.sleep(.05)
                else:self.fail('Listener did not start')
                template,data=fixtures()
                connection.sendall(template[:3]);connection.sendall(template[3:]+data+data);connection.close()
                for _ in range(50):
                    files=list(Path(folder).glob('ipfix.*.json'))
                    if len(files)==3:break
                    time.sleep(.05)
                self.assertEqual(len(files),3)
                records=[r for p in files for r in json.loads(p.read_text())['records']]
                self.assertEqual(len(records),2)
                self.assertTrue(all(r['in_bytes']==5000 for r in records))
                time.sleep(.05)
                connection=socket.create_connection(('127.0.0.1',port));connection.sendall(data);connection.close()
                time.sleep(.1)
                self.assertEqual(len(list(Path(folder).glob('ipfix.*.json'))),3)
            finally:
                process.terminate();process.wait(timeout=3)
                process.stderr.close()

if __name__=='__main__':unittest.main()
