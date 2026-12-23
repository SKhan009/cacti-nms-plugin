"""Offline Linux startup regression tests. No service or device changes."""
import pathlib
import socket
import subprocess
import sys
import tempfile
import threading
import unittest
from unittest.mock import patch

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import configure


class Startup(unittest.TestCase):
    def test_directory_alias(self):
        with patch.object(pathlib.Path, "resolve", return_value=pathlib.Path("/var/log/cacti")), \
             patch.object(pathlib.Path, "is_dir", return_value=True), \
             patch.object(pathlib.Path, "is_symlink", return_value=False):
            self.assertEqual(configure.log_access(pathlib.Path("/usr/share/cacti"), ""),
                             ("/var/log/cacti/cacti.log", "/var/log/cacti"))

    def test_shared_parent_and_symlink(self):
        with tempfile.TemporaryDirectory() as folder:
            root = pathlib.Path(folder).resolve()
            path = root / "cacti.log"
            self.assertEqual(configure.log_access(root, path), (str(path), str(path)))
            path.symlink_to(root / "other.log")
            with self.assertRaises(ValueError):
                configure.log_access(root, path)

    def test_php_early_exit(self):
        with self.assertRaises(RuntimeError):
            configure.wait_for_broker([sys.executable, "-c", "print('Log not writable')"])
        configure.wait_for_broker([sys.executable, "-c", "print('BROKER_CONNECTED')"])

    def exchange(self, response):
        run = subprocess.run
        with socket.socket() as server:
            server.bind(("127.0.0.1", 0))
            server.listen()
            server.settimeout(5)
            def respond():
                conn, _ = server.accept()
                with conn:
                    if conn.makefile("rb").read(15) == b"6.select,3.ssh;":
                        conn.sendall(response)
            worker = threading.Thread(target=respond, daemon=True)
            worker.start()
            try:
                with patch.object(subprocess, "run", side_effect=lambda cmd, **kw: run(cmd[4:], **kw)):
                    configure.check_guacd("apache", server.getsockname()[1])
            finally:
                worker.join(6)

    def test_protocol(self):
        self.exchange(b"4.args,8.hostname;")
        with self.assertRaises(RuntimeError):
            self.exchange(b"5.error,3.bad;")


if __name__ == "__main__":
    unittest.main()
