import importlib.util
from pathlib import Path
import struct
import unittest
spec = importlib.util.spec_from_file_location('local_export', Path(__file__).parents[1] / 'cli/local_export.py')
export = importlib.util.module_from_spec(spec)
spec.loader.exec_module(export)
class LocalExportTest(unittest.TestCase):
    def test_direction_does_not_guess_forwarded_traffic(self):
        local={'10.0.2.15', 'fd00::1'}
        self.assertEqual(export.direction({'src4_addr':'10.0.2.15','dst4_addr':'10.0.2.2'},local,2),(0,2))
        self.assertEqual(export.direction({'dst6_addr':'fd00::1','src6_addr':'fd00::2'},local,2),(2,0))
        self.assertEqual(export.direction({'src4_addr':'10.0.3.1','dst4_addr':'10.0.3.2'},local,2),(0,0))
        self.assertEqual(export.direction({'src4_addr':'10.0.2.15','dst4_addr':'10.0.2.15'},local,2),(0,0))
    def test_wire_fields_and_counters(self):
        r={'first':'2026-12-08T08:00:00.123','last':'2026-12-08T08:00:01.456','src4_addr':'10.0.2.15','dst4_addr':'10.0.2.2','src_port':12345,'dst_port':443,'proto':6,'tcp_flags':'....A.S.','in_bytes':1234,'in_packets':10}
        p=export.packet(r,{'10.0.2.15'},2,42,1796716802)
        self.assertEqual(struct.unpack('!HHIIII',p[:20]),(9,2,86400000,1796716802,42,4242))
        template_length=struct.unpack('!H',p[22:24])[0]
        d=p[20+template_length+4:]
        values=struct.unpack('!HHBBIIQQII',d[8:46])
        self.assertEqual(values[:8],(12345,443,6,18,0,2,1234,10))
        self.assertEqual(values[-1]-values[-2],1333)
        r['first']='2020-01-01T00:00:00'
        with self.assertRaises(ValueError): export.packet(r,{'10.0.2.15'},2,1,1796716802)
if __name__=='__main__': unittest.main()
