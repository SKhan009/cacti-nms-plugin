import json
from pathlib import Path
import shutil
import ssl
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

INSTALL = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(INSTALL / "cli"))
import offline_https as tls
import setup

MEDIA = INSTALL / "bundles/media/rhel-9.4-x86_64"
TARGET = json.loads((MEDIA / "packages/bundle.json").read_text())["target"]


class OfflineHTTPS(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.tmp = Path(tmp.name)

    def test_target_and_integrity(self):
        self.assertEqual(len(tls.files(MEDIA, TARGET)), 6)
        with self.assertRaises(ValueError):
            tls.files(MEDIA, dict(TARGET, arch="aarch64"))
        shutil.copytree(MEDIA / "https", self.tmp / "https")
        next((self.tmp / "https").glob("mod_ssl*.rpm")).write_bytes(b"changed")
        with self.assertRaisesRegex(ValueError, "changed"):
            tls.files(self.tmp, TARGET)

    def test_select_exact_installed_apache(self):
        with patch.object(tls.subprocess, "run", return_value=subprocess.CompletedProcess([], 1)), patch.object(
                tls.subprocess, "check_output") as query:
            for release in ("8.el9", "11.el9_4", "11.el9_4.1"):
                query.return_value = "2.4.57-" + release + ".x86_64"
                chosen = tls.select(MEDIA, TARGET)
                self.assertEqual([p.name for p in chosen if p.name.startswith("mod_ssl")],
                                 ["mod_ssl-" + query.return_value + ".rpm"])
            query.return_value = "2.4.99-1.el9.x86_64"
            with self.assertRaisesRegex(ValueError, "No matching"):
                tls.select(MEDIA, TARGET)
        with patch.object(tls.subprocess, "run", return_value=subprocess.CompletedProcess([], 0)):
            self.assertEqual(tls.select(MEDIA, TARGET), [])

    def test_offline_transaction_includes_ssl(self):
        with patch.object(setup, "verify_bundle", return_value=[]), patch.object(
                setup, "verify_package_headers"), patch.object(tls.subprocess, "run",
                return_value=subprocess.CompletedProcess([], 1)), patch.object(
                tls.subprocess, "check_output", return_value="2.4.57-8.el9.x86_64"), patch.object(
                setup, "resolve_rpms") as solve:
            setup.offline_profiles(TARGET, MEDIA / "packages", {}, ssh_policy=True, preview=True)
            self.assertIn("mod_ssl", solve.call_args.args[1])
            self.assertTrue(solve.call_args.kwargs["preview"])
            self.assertEqual(len(solve.call_args.args[0]), 4)

    def test_auto_origin(self):
        with patch.object(tls.subprocess, "check_output", return_value="127.0.0.1 192.0.2.7 ::1"):
            self.assertEqual(tls.auto_origin(), "https://192.0.2.7")
        with patch.object(tls.subprocess, "check_output", return_value="127.0.0.1 ::1"):
            self.assertEqual(tls.auto_origin(), "https://localhost")
        with patch.object(tls.subprocess, "check_output", return_value="192.0.2.7 192.0.2.8"):
            with self.assertRaises(ValueError):
                tls.auto_origin()

    def test_real_certificate_and_reuse(self):
        with patch.object(tls, "KEYS", self.tmp), patch.object(tls, "CERTS", self.tmp), patch.object(
                tls.shutil, "which", return_value=None):
            for value in ("192.0.2.7", "nms.example.test", "localhost", "127.0.0.1"):
                host, port, san = tls.endpoint("https://" + value)
                cert, key = tls.certificate(host, san)
                self.assertEqual(key.stat().st_mode & 0o777, 0o600)
                self.assertEqual(ssl._ssl._test_decode_cert(str(cert))["subjectAltName"][0][1], host)
                before = key.read_bytes(), cert.read_bytes()
                tls.certificate(host, san)
                self.assertEqual(before, (key.read_bytes(), cert.read_bytes()))

    def test_custom_config_preserved_and_bad_config_rolled_back(self):
        config = self.tmp / "ssl.conf"
        config.write_bytes(b"existing")
        with patch.object(tls, "CONFIG", config), patch.object(tls, "probe", side_effect=ConnectionRefusedError):
            with self.assertRaisesRegex(ValueError, "retained"):
                tls.configure("https://192.0.2.7")
            self.assertEqual(config.read_bytes(), b"existing")
            previous = tls.render("old", 443, "cert", "key")
            config.write_bytes(previous)
            with patch.object(tls, "security_files"), patch.object(tls, "certificate", return_value=("newcert", "newkey")), patch.object(
                    tls.shutil, "which", return_value=None), patch.object(tls.subprocess, "run",
                    side_effect=subprocess.CalledProcessError(1, "httpd")):
                with self.assertRaises(subprocess.CalledProcessError):
                    tls.configure("https://192.0.2.7")
            self.assertEqual(config.read_bytes(), previous)

    def test_factory_ssl_running_with_default_certificate(self):
        config = self.tmp / "ssl.conf"
        factory = b"stock configuration"
        config.write_bytes(factory)
        import hashlib
        cert = self.tmp / "certificate.crt"
        cert.write_text("placeholder")
        with patch.object(tls, "CONFIG", config), patch.object(
                tls, "FACTORY", hashlib.sha256(factory).hexdigest()), patch.object(
                tls, "probe", side_effect=[ssl.SSLCertVerificationError("default certificate"), None]), patch.object(
                tls, "certificate", return_value=(cert, self.tmp / "key")), patch.object(
                tls.ssl, "PEM_cert_to_DER_cert", return_value=b"certificate"), patch.object(
                tls, "security_files"), patch.object(tls, "http_port", return_value=False), patch.object(
                tls.subprocess, "run"):
            result = tls.configure("https://192.0.2.7")
            self.assertIn("Verified https://192.0.2.7", result)
            self.assertEqual(config.with_name("ssl.conf.icct-original").read_bytes(), factory)
            self.assertTrue(config.read_bytes().startswith(b"# ICCT managed "))
        config.write_bytes(b"custom configuration")
        with patch.object(tls, "CONFIG", config), patch.object(
                tls, "probe", side_effect=ssl.SSLCertVerificationError("custom certificate")):
            with self.assertRaisesRegex(ValueError, "retained"):
                tls.configure("https://192.0.2.7")
            self.assertEqual(config.read_bytes(), b"custom configuration")
