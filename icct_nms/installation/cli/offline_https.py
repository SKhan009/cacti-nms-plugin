"""Verified EL9.4 HTTPS dependencies and local Apache provisioning."""
import hashlib
import ipaddress
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import tempfile
import time
from urllib.parse import urlsplit

# AlmaLinux 9.4 vault AppStream (mod_ssl, sscg) and BaseOS. RPM headers signed
# by BF18AC2876178908D6E71267D36CB86CB86B3716, payload digests verified at build.
PACKAGES = {
    "hostname-3.23-6.el9.x86_64.rpm": "2cb4db37e0c8f27b4bb23dee49d3af66d91f1cedf02242d343251ed45b81b853",
    "libpath_utils-0.2.1-53.el9.x86_64.rpm": "b917ba7f30cf6938d877674afce1226bea99be8ff3bcbef2abc77ebe547e7b1e",
    "mod_ssl-2.4.57-11.el9_4.1.x86_64.rpm": "ce073846abdf36a20ea6b69138f0798aaa696659ed50d8851e36939d0e66d25a",
    "mod_ssl-2.4.57-11.el9_4.x86_64.rpm": "a6f800a601d5d54de8163301c166769cec6791158e6b42a8f402c7e020af1f8f",
    "mod_ssl-2.4.57-8.el9.x86_64.rpm": "834a10af69879063677936dc1dbc8ea8eca0baaf82159e57a37b7b64bcea3b93",
    "sscg-3.0.0-7.el9.x86_64.rpm": "f0ffdac0f79420edc374c4b7282e031a7261187e65f166d8e3770336651b334c",
}
FACTORY = "c12f09eda85f55cc678d02b74d448b3768d3492c79fe7c93130b36da3c525e11"
CONFIG = Path("/etc/httpd/conf.d/ssl.conf")
CERTS = Path("/etc/pki/tls/certs")
KEYS = Path("/etc/pki/tls/private")


def files(media, target):
    root = Path(media) / "https"
    if (target.get("id"), target.get("version"), target.get("arch")) != ("rhel", "9.4", "x86_64"):
        raise ValueError("No matching embedded HTTPS media for this host.")
    if root.is_symlink():
        raise ValueError("Unsafe HTTPS media directory.")
    result = []
    for name, expected in PACKAGES.items():
        path = root / name
        if path.is_symlink() or not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != expected:
            raise ValueError("Missing or changed HTTPS package: " + str(path))
        result.append(path)
    return result


def select(media, target):
    if subprocess.run(["rpm", "-q", "mod_ssl"], capture_output=True).returncode == 0:
        return []
    version = subprocess.check_output(
        ["rpm", "-q", "--qf", "%{VERSION}-%{RELEASE}.%{ARCH}", "httpd-core"], text=True).strip()
    paths = files(media, target)
    required = "mod_ssl-" + version + ".rpm"
    if required not in PACKAGES:
        raise ValueError("No matching bundled " + required + ". Existing Apache packages were preserved.")
    print("Selected embedded " + required, flush=True)
    return [p for p in paths if not p.name.startswith("mod_ssl-") or p.name == required]


def auto_origin():
    candidates = set()
    for value in subprocess.check_output(["hostname", "-I"], text=True).split():
        addr = ipaddress.ip_address(value)
        if addr.version == 4 and not (addr.is_loopback or addr.is_link_local or addr.is_unspecified):
            candidates.add(str(addr))
    if len(candidates) != 1:
        raise ValueError("Specify --ssh-origin https://HOST for this collector with multiple or no IPv4 addresses.")
    return "https://" + candidates.pop()


def endpoint(origin):
    parsed = urlsplit(origin)
    host, port = parsed.hostname or "", parsed.port if parsed.port is not None else 443
    if (parsed.scheme != "https" or not 1 <= port <= 65535 or not re.fullmatch(
            r"[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?", host) or len(host) > 253):
        raise ValueError("Invalid HTTPS host or port.")
    try:
        address = ipaddress.IPv4Address(host)
    except ValueError:
        if re.fullmatch(r"[0-9.]+", host) or any(not label or len(label) > 63 for label in host.split(".")):
            raise ValueError("Invalid DNS name or IP address.")
        return host, port, "DNS:" + host
    return host, port, "IP:" + str(address)


def replace_file(path, data, mode):
    if path.is_symlink():
        raise ValueError("Refusing symlink: " + str(path))
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as stream:
        tmp = Path(stream.name)
        try:
            stream.write(data)
            stream.flush()
            os.fchmod(stream.fileno(), mode)
            os.replace(tmp, path)
        finally:
            tmp.unlink(missing_ok=True)
    if shutil.which("restorecon"):
        subprocess.run(["restorecon", str(path)], check=True)


def certificate(host, san):
    suffix = hashlib.sha256(host.encode()).hexdigest()[:20]
    key = KEYS / ("icct-" + suffix + ".key")
    cert = CERTS / ("icct-" + suffix + ".crt")
    if any(p.is_symlink() or (p.exists() and (not p.is_file() or p.stat().st_uid != os.geteuid()
            or p.stat().st_mode & (0o077 if p == key else 0o022))) for p in (key, cert)):
        raise ValueError("Unsafe HTTPS certificate or key permissions.")
    if cert.exists() and not key.exists():
        raise ValueError("Managed HTTPS private key missing. Restore it before retrying.")
    if not cert.exists() or subprocess.run(["openssl", "x509", "-in", str(cert), "-noout",
                                             "-checkend", "2592000"], capture_output=True).returncode:
        with tempfile.TemporaryDirectory() as temp:
            private = Path(temp) / "private.key"
            public = Path(temp) / "public.crt"
            flags = ["-key", key] if key.exists() else ["-newkey", "rsa:3072", "-nodes", "-keyout", private]
            subprocess.run(["openssl", "req", "-new", "-x509", "-sha256", "-days", "365",
                            *flags, "-subj", "/CN=" + (host if len(host) <= 64 else "ICCT NMS"),
                            "-addext", "subjectAltName=" + san, "-addext", "basicConstraints=critical,CA:FALSE",
                            "-addext", "extendedKeyUsage=serverAuth", "-out", public],
                           check=True, capture_output=True)
            if not key.exists():
                replace_file(key, private.read_bytes(), 0o600)
            replace_file(cert, public.read_bytes(), 0o644)
    ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER).load_cert_chain(cert, key)
    return cert, key


def render(host, port, cert, key):
    body = (f"Listen {port} https\n<VirtualHost _default_:{port}>\n"
            f"    ServerName {host}\n    SSLEngine on\n    SSLProtocol -all +TLSv1.2 +TLSv1.3\n"
            f"    SSLCertificateFile {cert}\n    SSLCertificateKeyFile {key}\n</VirtualHost>\n").encode()
    return b"# ICCT managed " + hashlib.sha256(body).hexdigest().encode() + b"\n" + body


def probe(host, port, cert=None):
    context = ssl.create_default_context(cafile=str(cert) if cert else None)
    with socket.create_connection(("127.0.0.1", port), timeout=3) as connection:
        with context.wrap_socket(connection, server_hostname=host) as secure:
            if cert and secure.getpeercert(binary_form=True) != ssl.PEM_cert_to_DER_cert(cert.read_text()):
                raise ValueError("Apache is serving a different certificate.")


def configure(origin):
    host, port, san = endpoint(origin)
    if CONFIG.is_symlink() or not CONFIG.is_file():
        raise ValueError("Missing or unsafe Apache ssl.conf. Existing Apache configuration retained.")
    original = CONFIG.read_bytes()
    first, _, body = original.partition(b"\n")
    managed = first == b"# ICCT managed " + hashlib.sha256(body).hexdigest().encode()
    factory = hashlib.sha256(original).hexdigest() == FACTORY
    if not managed:
        try:
            probe(host, port)
            return "Existing trusted HTTPS endpoint verified."
        except ConnectionRefusedError:
            pass
        except (OSError, ValueError) as error:
            raise ValueError("Existing TLS listener retained. Check its certificate: " + str(error)) from error
        if not factory:
            raise ValueError("Administrator-managed ssl.conf retained. Verify the requested HTTPS listener.")
    cert, key = certificate(host, san)
    desired = render(host, port, cert, key)
    if original != desired:
        if factory:
            backup = CONFIG.with_name("ssl.conf.icct-original")
            if not backup.exists():
                replace_file(backup, original, 0o600)
        replace_file(CONFIG, desired, 0o644)
    reloaded = False
    try:
        subprocess.run(["httpd", "-t"], check=True)
        subprocess.run(["systemctl", "reload", "httpd"], check=True)
        reloaded = True
        for attempt in range(12):
            try:
                probe(host, port, cert)
                break
            except (OSError, ValueError):
                if attempt == 11:
                    raise
                time.sleep(0.5)
    except Exception:
        if original != desired:
            replace_file(CONFIG, original, 0o644)
            if reloaded and managed:
                subprocess.run(["systemctl", "reload", "httpd"], check=True)
        raise
    fingerprint = hashlib.sha256(ssl.PEM_cert_to_DER_cert(cert.read_text())).hexdigest()
    message = f"Verified {origin} locally. Self-signed certificate {cert}, SHA256 {fingerprint}. Client trust is separate."
    print(message, flush=True)
    return message
