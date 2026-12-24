import sys
from pathlib import Path
import unittest
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'cli'))
import finish_desktop as repair


class DesktopResult(unittest.TestCase):
    def test_current_job_only(self):
        state = dict(root=str(repair.ROOT), media_available=True, https_activation=True,
                     auto_activation_supported=True, job=dict(id='old', action='activate', status='failed'))
        self.assertFalse(repair.result(state, 'new'))
        state['job'].update(id='new', steps=['Unsafe source'])
        with self.assertRaisesRegex(ValueError, 'Unsafe source'):
            repair.result(state, 'new')
        state['job'].update(status='complete')
        self.assertTrue(repair.result(state, 'new'))
        for field in ('media_available', 'https_activation', 'auto_activation_supported'):
            with self.assertRaises(ValueError):
                repair.result(dict(state, **{field: None}), 'new')
