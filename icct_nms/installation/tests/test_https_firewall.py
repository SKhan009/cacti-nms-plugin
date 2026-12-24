"""Exercise firewalld and SELinux policy decisions without changing host state."""
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch, MagicMock

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "cli"))
import offline_https as tls
import activation


class FirewallTests(unittest.TestCase):
    def setUp(self):
        self.rules = set()
        self.calls = []

    def command(self, *args, query=False):
        self.calls.append(args)
        op = args[-1]
        if op == "--state":
            return "running"
        if op.startswith("--get-zone-of-interface="):
            return "work"
        if op.startswith("--query-service") or op.startswith("--query-port"):
            return False
        self.assertIn("--zone=work", args)
        item = ("--permanent" in args, op.split("=", 1)[1])
        if query:
            return item in self.rules
        if op.startswith("--add-rich-rule="):
            self.rules.add(item)
        else:
            self.rules.remove(item)
        return ""

    @patch.object(tls.shutil, "which", return_value="firewall-cmd")
    def test_persistent_scoped_rule_and_repeat(self, _):
        with patch.object(tls, "firewall", self.command):
            for repair in (True, True, False):
                tls.allow_https("eth1", "192.0.2.7", 8443, repair)
        self.assertEqual(len(self.rules), 2)
        self.assertEqual(sum("--add-rich-rule=" in c[-1] for c in self.calls), 2)
        for _, rule in self.rules:
            self.assertIn('destination address="192.0.2.7"', rule)
            self.assertIn('port="8443" protocol="tcp"', rule)

    @patch.object(tls.shutil, "which", return_value="firewall-cmd")
    def test_runtime_failure_rolls_back_only_new_rule(self, _):
        def fail(*args, **kwargs):
            if "--permanent" not in args and args[-1].startswith("--add-rich-rule="):
                raise ValueError("runtime error")
            return self.command(*args, **kwargs)
        with patch.object(tls, "firewall", fail), self.assertRaisesRegex(ValueError, "runtime error"):
            tls.allow_https("eth1", "192.0.2.7", 443, True)
        self.assertFalse(self.rules)

    @patch.object(tls.shutil, "which", return_value="firewall-cmd")
    def test_existing_service_and_read_only(self, _):
        def existing(*args, **kwargs):
            return args[-1] == "--query-service=https" or self.command(*args, **kwargs)
        with patch.object(tls, "firewall", existing):
            tls.allow_https("eth1", "192.0.2.7", 443, True)
            with self.assertRaisesRegex(ValueError, "Missing permanent"):
                tls.allow_https("eth1", "192.0.2.7", 8443)
        self.assertFalse(self.rules)

    def test_interface_must_match(self):
        rows = [{"ifname": device, "addr_info": [{"scope": "global", "local": ip}]}
                for device, ip in (("eth0", "192.0.2.1"), ("eth1", "192.0.2.7"))]
        with patch.object(tls.subprocess, "check_output", return_value=json.dumps(rows)):
            self.assertEqual(tls.local_interface("192.0.2.7"), ("eth1", "192.0.2.7"))
            with self.assertRaises(ValueError):
                tls.local_interface("203.0.113.1")

    def test_localhost_uses_loopback_and_skips_firewall(self):
        rows = [{"ifname": "lo", "flags": ["LOOPBACK", "UP"],
                 "addr_info": [{"scope": "host", "local": "127.0.0.1"}]}]
        with patch.object(tls.socket, "getaddrinfo", return_value=[(None, None, None, None, ("127.0.0.1", 0))]), \
                patch.object(tls.subprocess, "check_output", return_value=json.dumps(rows)):
            self.assertEqual(tls.local_interface("localhost"), ("lo", "127.0.0.1"))
        for host in ("localhost", "127.0.0.1"):
            rendered = tls.render(host, 443, "cert", "key")
            self.assertIn(b"Listen 127.0.0.1:443 https", rendered)
            self.assertIn(b"<VirtualHost 127.0.0.1:443>", rendered)
            with patch.object(tls, "local_interface", return_value=("lo", "127.0.0.1")), \
                    patch.object(tls, "security_files"), patch.object(tls, "http_port"), \
                    patch.object(tls.subprocess, "check_output", return_value='users:(("httpd",pid=1))'), \
                    patch.object(tls, "probe") as probe, patch.object(tls, "allow_https") as allow:
                self.assertIn("No network firewall changes", tls.check_access("https://" + host, True))
                self.assertEqual(probe.call_args.kwargs["address"], "127.0.0.1")
                allow.assert_not_called()

    def test_tls_failure_never_opens_port(self):
        with patch.object(tls, "local_interface", return_value=("eth1","192.0.2.7")), patch.object(
                tls, "security_files"), patch.object(tls, "http_port"), patch.object(
                tls.subprocess, "check_output", return_value='users:(("httpd",pid=1))'), patch.object(
                tls, "probe", side_effect=OSError("no TLS")), patch.object(tls, "allow_https") as allow:
            with self.assertRaisesRegex(OSError, "no TLS"):
                tls.check_access("https://192.0.2.7", True)
            allow.assert_not_called()

    def test_selinux_port_ownership(self):
        rules = "http_port_t tcp 80, 443, 8443\nssh_port_t tcp 22, 2200-2205\nunreserved_port_t tcp 1024-65535"
        with patch.object(tls, "selinux_active", return_value=True), patch.object(
                tls.subprocess, "check_output", return_value=rules), patch.object(tls.subprocess, "run") as run:
            tls.http_port(443, True)
            with self.assertRaisesRegex(ValueError, "ssh_port_t"):
                tls.http_port(2203, True)
            run.assert_not_called()
            self.assertTrue(tls.http_port(9443, True))
            run.assert_called_once_with(["semanage","port","-a","-t","http_port_t","-p","tcp","9443"], check=True)

    def test_unsafe_config_is_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "ssl.conf"
            path.write_text("test")
            path.chmod(0o666)
            with patch.object(tls, "CONFIG", path), self.assertRaisesRegex(ValueError, "permissions"):
                tls.security_files("192.0.2.7", True)

    def test_check_enablement_before_access(self):
        config = dict(root="/usr/share/cacti", media="/admin", uid=1, gid=1, ssh={"origin":"https://192.0.2.7"})
        adapter = MagicMock()
        with patch.object(activation, "setup") as setup, patch.object(
                activation, "validate_service_inputs", return_value=(Path("/cacti"), Path("/plugin"))), patch.object(
                activation, "enabled", side_effect=[False, True]):
            setup.https_adapter.return_value = adapter
            with self.assertRaisesRegex(ValueError, "disabled"):
                activation.provision_services(config, {})
            adapter.check_access.assert_not_called()
            activation.provision_services(config, {})
            adapter.check_access.assert_called_once_with("https://192.0.2.7", repair=True)
